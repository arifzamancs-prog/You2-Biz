<?php
/*
 * Stock on a past date (Product Sales Report: Opening / Stock In / Sold / Closing, and the day-by-day
 * table of one product). There is no stock ledger, so a past figure is worked back from the stock
 * now (the FIFO batches) by taking out what happened after that day:
 *   in   : stock batches made on the day — purchase, opening stock, branch transfer in
 *          (a transfer counts only for one branch; for All Branches it only moves stock)
 *   sold : posted sales invoices of the day
 *   out  : purchase returns of the day, and transfers out of the branch
 * Stock now − Σ (in − sold − out) after day D = stock at the end of day D.
 * Shortage batches (sold at zero stock) are not "in": their sale is already in "sold". A sales return
 * is its invoice's minus line (part of "sold", as the report's net Sold Qty), so its stock batch is not "in".
 * $branch_id: 0 = all branches, otherwise that branch only. Product keys: [product_id][variant].
 */

function stock_history_ids(array $product_ids)
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $product_ids))));
    return $ids ? implode(',', $ids) : '';
}

// Stock now: [product_id][variant] => qty
function stock_history_now($conn, $user_id, $branch_id, array $product_ids)
{
    $ids = stock_history_ids($product_ids);
    $now = [];
    if ($ids === '') return $now;
    $branch_sql = $branch_id > 0 ? ' AND branch_id=' . (int)$branch_id : '';
    $res = mysqli_query($conn, 'SELECT product_id, variant_name, SUM(remaining_quantity) qty FROM stock_batches WHERE user_id=' . (int)$user_id . " AND product_id IN ({$ids}){$branch_sql} GROUP BY product_id, variant_name");
    while ($res && ($r = mysqli_fetch_assoc($res))) $now[(int)$r['product_id']][(string)$r['variant_name']] = (float)$r['qty'];
    return $now;
}

// Movements from $from_date on: [product_id][variant][Y-m-d] => ['in' => , 'sold' => , 'out' => ]
function stock_history_moves($conn, $user_id, $branch_id, $from_date, array $product_ids)
{
    $ids = stock_history_ids($product_ids);
    $moves = [];
    if ($ids === '') return $moves;
    $user_id = (int)$user_id;
    $branch_id = (int)$branch_id;
    $from = mysqli_real_escape_string($conn, (string)$from_date);
    $add = static function ($pid, $variant, $date, $kind, $qty) use (&$moves) {
        $date = substr((string)$date, 0, 10);
        if (!isset($moves[(int)$pid][(string)$variant][$date])) $moves[(int)$pid][(string)$variant][$date] = ['in' => 0.0, 'sold' => 0.0, 'out' => 0.0];
        $moves[(int)$pid][(string)$variant][$date][$kind] += (float)$qty;
    };

    // in: stock batches made on the day
    $batch_branch = $branch_id > 0 ? " AND branch_id={$branch_id}" : " AND source_type<>'distribution'";
    $res = mysqli_query($conn, "SELECT product_id, variant_name, batch_date d, SUM(quantity) qty FROM stock_batches
        WHERE user_id={$user_id} AND product_id IN ({$ids}) AND batch_date >= '{$from}' AND source_type NOT IN ('stock_shortage','sales_refund'){$batch_branch}
        GROUP BY product_id, variant_name, d");
    while ($res && ($r = mysqli_fetch_assoc($res))) $add($r['product_id'], $r['variant_name'], $r['d'], 'in', $r['qty']);

    // sold: posted invoices
    // "Sale with Any Branch": the stock left the branch the line was sold from (source_branch_id).
    $invoice_branch = $branch_id > 0 ? " AND COALESCE(NULLIF(ii.source_branch_id,0), i.branch_id)={$branch_id}" : '';
    $res = mysqli_query($conn, "SELECT ii.product_id, COALESCE(ii.variant_name,'') variant_name, i.invoice_date d, SUM(ii.quantity) qty
        FROM invoice_items ii JOIN invoices i ON i.id=ii.invoice_id
        WHERE i.user_id={$user_id} AND ii.product_id IN ({$ids}) AND COALESCE(i.accounting_status,'posted')='posted' AND i.invoice_date >= '{$from}'{$invoice_branch}
        GROUP BY ii.product_id, variant_name, d");
    while ($res && ($r = mysqli_fetch_assoc($res))) $add($r['product_id'], $r['variant_name'], $r['d'], 'sold', $r['qty']);

    // out: purchase returns
    try {
        $return_branch = $branch_id > 0 ? " AND r.branch_id={$branch_id}" : '';
        $res = mysqli_query($conn, "SELECT ri.product_id, COALESCE(ri.variant_name,'') variant_name, r.return_date d, SUM(ri.quantity) qty
            FROM purchase_return_items ri JOIN purchase_returns r ON r.id=ri.return_id
            WHERE r.user_id={$user_id} AND ri.product_id IN ({$ids}) AND r.return_date >= '{$from}'{$return_branch}
            GROUP BY ri.product_id, variant_name, d");
        while ($res && ($r = mysqli_fetch_assoc($res))) $add($r['product_id'], $r['variant_name'], $r['d'], 'out', $r['qty']);
    } catch (Throwable $e) {
        // no purchase returns yet
    }

    // out: My Stock → branch stock adjustment. A positive quantity ADDS stock: that comes in as its
    // own batch (counted with the batches above), so only a negative quantity (stock taken out) is
    // counted here. (Counting the added ones too showed them twice: in and out.)
    try {
        $adjust_branch = $branch_id > 0 ? " AND a.branch_id={$branch_id}" : '';
        $res = mysqli_query($conn, "SELECT ai.product_id, COALESCE(ai.variant_name,'') variant_name, DATE(a.created_at) d, SUM(-ai.quantity) qty
            FROM branch_stock_adjustment_items ai JOIN branch_stock_adjustments a ON a.id=ai.adjustment_id
            WHERE a.user_id={$user_id} AND ai.product_id IN ({$ids}) AND ai.quantity < 0 AND a.created_at >= '{$from} 00:00:00'{$adjust_branch}
            GROUP BY ai.product_id, variant_name, d");
        while ($res && ($r = mysqli_fetch_assoc($res))) $add($r['product_id'], $r['variant_name'], $r['d'], 'out', $r['qty']);
    } catch (Throwable $e) {
        // no adjustments yet
    }

    // out: Products → Re-brand (the product turned into another one; the other one's stock came in
    // as a batch, counted above)
    try {
        $rebrand_branch = $branch_id > 0 ? " AND branch_id={$branch_id}" : '';
        $res = mysqli_query($conn, "SELECT from_product_id product_id, from_variant variant_name, rebrand_date d, SUM(quantity) qty FROM product_rebrands
            WHERE user_id={$user_id} AND from_product_id IN ({$ids}) AND rebrand_date >= '{$from}'{$rebrand_branch}
            GROUP BY from_product_id, from_variant, d");
        while ($res && ($r = mysqli_fetch_assoc($res))) $add($r['product_id'], $r['variant_name'], $r['d'], 'out', $r['qty']);
    } catch (Throwable $e) {
        // no re-brands yet
    }

    // out: transfers out of the branch (one branch only)
    if ($branch_id > 0) {
        try {
            $res = mysqli_query($conn, "SELECT product_id, COALESCE(variant_name,'') variant_name, DATE(created_at) d, SUM(quantity) qty FROM stock_distributions
                WHERE user_id={$user_id} AND from_branch_id={$branch_id} AND product_id IN ({$ids}) AND created_at >= '{$from} 00:00:00'
                GROUP BY product_id, variant_name, d");
            while ($res && ($r = mysqli_fetch_assoc($res))) $add($r['product_id'], $r['variant_name'], $r['d'], 'out', $r['qty']);
        } catch (Throwable $e) {
            // no transfers yet
        }
    }
    return $moves;
}

// One product line over a date range: ['opening', 'in', 'sold', 'closing', 'days' => [date => same]]
// $variant null = all variants of the product together. Days: only those with a movement.
function stock_history_line(array $now, array $moves, $product_id, $variant, $from_date, $to_date)
{
    $now_qty = 0.0;
    $by_date = [];
    foreach (($now[(int)$product_id] ?? []) as $name => $qty) if ($variant === null || (string)$name === (string)$variant) $now_qty += $qty;
    foreach (($moves[(int)$product_id] ?? []) as $name => $days) {
        if ($variant !== null && (string)$name !== (string)$variant) continue;
        foreach ($days as $date => $m) {
            if (!isset($by_date[$date])) $by_date[$date] = ['in' => 0.0, 'sold' => 0.0, 'out' => 0.0];
            foreach ($m as $k => $v) $by_date[$date][$k] += $v;
        }
    }
    krsort($by_date);
    // Walk back from now: closing of each day.
    $running = $now_qty;
    $closing_of = [];
    foreach ($by_date as $date => $m) {
        if ($date <= $to_date && !isset($closing_to)) $closing_to = $running;
        $closing_of[$date] = $running;
        $running -= $m['in'] - $m['sold'] - $m['out'];
    }
    $closing = $closing_to ?? $running; // no movement on/before the end date after it: stock was as at the start
    $days = [];
    $in = $sold = 0.0;
    ksort($by_date);
    foreach ($by_date as $date => $m) {
        if ($date < $from_date || $date > $to_date) continue;
        $net_in = $m['in'] - $m['out'];
        $days[$date] = ['opening' => $closing_of[$date] - $net_in + $m['sold'], 'in' => $net_in, 'sold' => $m['sold'], 'closing' => $closing_of[$date]];
        $in += $net_in;
        $sold += $m['sold'];
    }
    return ['opening' => $closing - $in + $sold, 'in' => $in, 'sold' => $sold, 'closing' => $closing, 'days' => $days];
}

/*
 * One product's stock movements, line by line, in a date range (Product Sales Report → one product:
 * "Stock movement"): the same sources as stock_history_moves(), so the lines add up to the
 * day-by-day table. Each row: date, type, ref, details, in, out, sort (oldest first).
 * $variant null = all variants together. $branch_id 0 = all branches (transfers only move stock).
 */
function stock_history_entries($conn, $user_id, $branch_id, $product_id, $variant, $from_date, $to_date)
{
    $user_id = (int)$user_id;
    $branch_id = (int)$branch_id;
    $product_id = (int)$product_id;
    $from = mysqli_real_escape_string($conn, (string)$from_date);
    $to = mysqli_real_escape_string($conn, (string)$to_date);
    $variant_sql = static fn($column) => $variant === null ? '' : " AND COALESCE({$column},'')='" . mysqli_real_escape_string($conn, (string)$variant) . "'";
    $rows = [];
    $add = static function ($date, $time, $type, $ref, $details, $in, $out, $variant_name) use (&$rows) {
        $rows[] = ['date' => substr((string)$date, 0, 10), 'time' => (string)$time, 'type' => $type, 'ref' => (string)$ref, 'details' => trim((string)$details), 'in' => (float)$in, 'out' => (float)$out, 'variant' => (string)$variant_name];
    };
    $branch_names = [];
    $res = mysqli_query($conn, "SELECT id, branch_name FROM branches WHERE user_id={$user_id}");
    while ($res && ($r = mysqli_fetch_row($res))) $branch_names[(int)$r[0]] = (string)$r[1];

    // In: stock batches (purchase, opening stock, transfer in, re-brand in, adjustment …)
    $batch_branch = $branch_id > 0 ? " AND sb.branch_id={$branch_id}" : " AND sb.source_type<>'distribution'";
    $res = mysqli_query($conn, "SELECT sb.batch_date, sb.created_at, sb.source_type, sb.source_id, sb.source_no, sb.quantity, sb.variant_name,
            p.purchase_no, s.supplier_name, d.from_branch_id
        FROM stock_batches sb
        LEFT JOIN purchases p ON sb.source_type='purchase' AND p.id=sb.source_id AND p.user_id=sb.user_id
        LEFT JOIN suppliers s ON s.id=p.supplier_id AND s.user_id=p.user_id
        LEFT JOIN stock_distributions d ON sb.source_type='distribution' AND d.id=sb.source_id AND d.user_id=sb.user_id
        WHERE sb.user_id={$user_id} AND sb.product_id={$product_id} AND sb.batch_date BETWEEN '{$from}' AND '{$to}'
          AND sb.source_type NOT IN ('stock_shortage','sales_refund'){$batch_branch}" . $variant_sql('sb.variant_name'));
    $labels = ['purchase' => 'Purchase', 'product_opening' => 'Opening Stock', 'opening' => 'Opening Stock', 'migration_opening' => 'Opening Stock', 'distribution' => 'Transfer In', 'rebrand' => 'Re-brand In', 'branch_adjustment' => 'Stock Adjustment'];
    while ($res && ($r = mysqli_fetch_assoc($res))) {
        $type = $labels[$r['source_type']] ?? ucwords(str_replace('_', ' ', (string)$r['source_type']));
        $details = $r['source_type'] === 'purchase' ? (string)($r['supplier_name'] ?? '') : ($r['source_type'] === 'distribution' ? 'From ' . ($branch_names[(int)$r['from_branch_id']] ?? 'another branch') : '');
        $add($r['batch_date'], $r['created_at'], $type, $r['purchase_no'] ?: $r['source_no'], $details, $r['quantity'], 0, $r['variant_name']);
    }

    // Out: posted sales invoices (a sales return is its credit note's minus line: back in)
    $invoice_branch = $branch_id > 0 ? " AND COALESCE(NULLIF(ii.source_branch_id,0), i.branch_id)={$branch_id}" : '';
    $res = mysqli_query($conn, "SELECT i.invoice_date, i.created_at, i.invoice_no, i.customer_name, i.created_by_type, ii.quantity, ii.variant_name
        FROM invoice_items ii JOIN invoices i ON i.id=ii.invoice_id
        WHERE i.user_id={$user_id} AND ii.product_id={$product_id} AND COALESCE(i.accounting_status,'posted')='posted'
          AND i.invoice_date BETWEEN '{$from}' AND '{$to}'{$invoice_branch}" . $variant_sql('ii.variant_name'));
    while ($res && ($r = mysqli_fetch_assoc($res))) {
        $qty = (float)$r['quantity'];
        if ($qty >= 0) $add($r['invoice_date'], $r['created_at'], 'Sale', $r['invoice_no'], $r['customer_name'], 0, $qty, $r['variant_name']);
        else $add($r['invoice_date'], $r['created_at'], 'Sales Return', $r['invoice_no'], $r['customer_name'], -$qty, 0, $r['variant_name']);
    }

    // Out: purchase returns
    try {
        $return_branch = $branch_id > 0 ? " AND r.branch_id={$branch_id}" : '';
        $res = mysqli_query($conn, "SELECT r.return_date, r.return_no, ri.quantity, ri.variant_name, s.supplier_name
            FROM purchase_return_items ri JOIN purchase_returns r ON r.id=ri.return_id LEFT JOIN suppliers s ON s.id=r.supplier_id AND s.user_id=r.user_id
            WHERE r.user_id={$user_id} AND ri.product_id={$product_id} AND r.return_date BETWEEN '{$from}' AND '{$to}'{$return_branch}" . $variant_sql('ri.variant_name'));
        while ($res && ($r = mysqli_fetch_assoc($res))) $add($r['return_date'], '', 'Purchase Return', $r['return_no'], $r['supplier_name'], 0, $r['quantity'], $r['variant_name']);
    } catch (Throwable $e) {
    }

    // Out: My Stock → stock adjustment that took stock out (a negative quantity). One that added stock
    // (positive) is its own batch, already listed above as "Stock Adjustment" in.
    try {
        $adjust_branch = $branch_id > 0 ? " AND a.branch_id={$branch_id}" : '';
        $res = mysqli_query($conn, "SELECT a.created_at, a.id, a.reference_no, ai.quantity, ai.variant_name, a.note
            FROM branch_stock_adjustment_items ai JOIN branch_stock_adjustments a ON a.id=ai.adjustment_id
            WHERE a.user_id={$user_id} AND ai.product_id={$product_id} AND a.created_at BETWEEN '{$from} 00:00:00' AND '{$to} 23:59:59'{$adjust_branch}" . $variant_sql('ai.variant_name'));
        while ($res && ($r = mysqli_fetch_assoc($res))) {
            $qty = (float)$r['quantity'];
            if ($qty >= 0) continue;
            $add($r['created_at'], $r['created_at'], 'Stock Adjustment', $r['reference_no'] ?: 'ADJ-' . $r['id'], $r['note'] ?? '', 0, -$qty, $r['variant_name']);
        }
    } catch (Throwable $e) {
    }

    // Out: Re-brand (turned into another product)
    try {
        $rebrand_branch = $branch_id > 0 ? " AND branch_id={$branch_id}" : '';
        $res = mysqli_query($conn, "SELECT rebrand_date, quantity, from_variant FROM product_rebrands
            WHERE user_id={$user_id} AND from_product_id={$product_id} AND rebrand_date BETWEEN '{$from}' AND '{$to}'{$rebrand_branch}" . $variant_sql('from_variant'));
        while ($res && ($r = mysqli_fetch_assoc($res))) $add($r['rebrand_date'], '', 'Re-brand Out', '', '', 0, $r['quantity'], $r['from_variant']);
    } catch (Throwable $e) {
    }

    // Out: transfers out of the branch (one branch only)
    if ($branch_id > 0) {
        try {
            $res = mysqli_query($conn, "SELECT created_at, reference_no, quantity, variant_name, to_branch_id, note FROM stock_distributions
                WHERE user_id={$user_id} AND from_branch_id={$branch_id} AND product_id={$product_id} AND created_at BETWEEN '{$from} 00:00:00' AND '{$to} 23:59:59'" . $variant_sql('variant_name'));
            while ($res && ($r = mysqli_fetch_assoc($res))) $add($r['created_at'], $r['created_at'], 'Transfer Out', $r['reference_no'], 'To ' . ($branch_names[(int)$r['to_branch_id']] ?? 'another branch'), 0, $r['quantity'], $r['variant_name']);
        } catch (Throwable $e) {
        }
    }

    // Oldest first; on one day stock coming in comes before stock going out.
    usort($rows, static fn($a, $b) => [$a['date'], $a['in'] > 0 ? 0 : 1, $a['time']] <=> [$b['date'], $b['in'] > 0 ? 0 : 1, $b['time']]);
    return $rows;
}
