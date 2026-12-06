<?php
/*
 * What the company owed a vendor at one moment, for prints (purchase, payment voucher).
 * A purchase adds its total less what was paid with it; each vendor payment (supplier_payments)
 * takes its amount off. Only records made before the moment count.
 *
 * $before_time         purchases / payments created at or before this time count
 * $exclude_purchase_id the purchase being printed (left out: it is shown on its own line)
 * $before_payment_id   payments with this id or later are left out (the voucher's own)
 */
function vendor_due_before($conn, $user_id, $supplier_id, $before_time, $exclude_purchase_id = 0, $before_payment_id = 0)
{
    $user_id = (int)$user_id;
    $supplier_id = (int)$supplier_id;
    $exclude_purchase_id = (int)$exclude_purchase_id;
    $before_payment_id = (int)$before_payment_id;
    if($user_id <= 0 || $supplier_id <= 0) return 0.0;
    $time = mysqli_real_escape_string($conn, (string)$before_time);

    // Purchases: total less what was paid with the purchase itself (paid_amount less later vendor payments).
    $purchases = mysqli_fetch_row(mysqli_query($conn, "SELECT COALESCE(SUM(p.total_amount - GREATEST(p.paid_amount - COALESCE(sp.paid, 0), 0)), 0)
        FROM purchases p
        LEFT JOIN (SELECT purchase_id, SUM(amount) AS paid FROM supplier_payments WHERE user_id={$user_id} AND supplier_id={$supplier_id} GROUP BY purchase_id) sp ON sp.purchase_id=p.id
        WHERE p.user_id={$user_id} AND p.supplier_id={$supplier_id} AND p.id<>{$exclude_purchase_id} AND p.created_at<='{$time}'"));

    $payments = mysqli_fetch_row(mysqli_query($conn, "SELECT COALESCE(SUM(amount), 0) FROM supplier_payments
        WHERE user_id={$user_id} AND supplier_id={$supplier_id} AND created_at<='{$time}'"
        . ($exclude_purchase_id > 0 ? " AND purchase_id<>{$exclude_purchase_id}" : '')
        . ($before_payment_id > 0 ? " AND id<{$before_payment_id}" : '')));

    return round(max((float)($purchases[0] ?? 0) - (float)($payments[0] ?? 0), 0), 2);
}

/*
 * Partner Shop: a vendor that is also a customer. Returns the partner row (id, customer_id) for
 * a supplier or a customer, or null when it is not a partner (or there are no partners).
 */
function partner_for_party($conn, $user_id, $supplier_id = 0, $customer_id = 0)
{
    $user_id = (int)$user_id;
    $supplier_id = (int)$supplier_id;
    $customer_id = (int)$customer_id;
    if($user_id <= 0 || ($supplier_id <= 0 && $customer_id <= 0)) return null;
    $table = mysqli_query($conn, "SHOW TABLES LIKE 'partner_shops'");
    if(!$table || mysqli_num_rows($table) === 0) return null;
    $where = $supplier_id > 0 ? "supplier_id={$supplier_id}" : "customer_id={$customer_id}";
    $result = mysqli_query($conn, "SELECT id, supplier_id, customer_id FROM partner_shops WHERE user_id={$user_id} AND {$where} AND status='active' LIMIT 1");
    return $result ? (mysqli_fetch_assoc($result) ?: null) : null;
}

/*
 * A partner's net balance at one moment: what they owe the company (posted invoices + opening
 * dues - payments received) less what the company owes them (vendor_due_before).
 * Positive: they owe you. Negative: you owe them.
 * $before_receipt_id   received payments with this id or later are left out (the receipt's own)
 */
function partner_net_before($conn, $user_id, array $partner, $before_time, $exclude_purchase_id = 0, $before_payment_id = 0, $before_receipt_id = 0)
{
    $user_id = (int)$user_id;
    $customer_id = (int)$partner['customer_id'];
    $time = mysqli_real_escape_string($conn, (string)$before_time);
    $before_receipt_id = (int)$before_receipt_id;
    $row = mysqli_fetch_row(mysqli_query($conn, "SELECT
        COALESCE((SELECT SUM(total_amount) FROM invoices WHERE user_id={$user_id} AND customer_id={$customer_id} AND accounting_status='posted' AND created_at<='{$time}'),0)
        + COALESCE((SELECT SUM(amount) FROM customer_opening_dues WHERE user_id={$user_id} AND customer_id={$customer_id} AND created_at<='{$time}'),0)
        - COALESCE((SELECT SUM(amount) FROM customer_payments WHERE user_id={$user_id} AND customer_id={$customer_id} AND created_at<='{$time}'" . ($before_receipt_id > 0 ? " AND id<{$before_receipt_id}" : '') . "),0)"));
    $they_owe = (float)($row[0] ?? 0);
    $we_owe = vendor_due_before($conn, $user_id, (int)$partner['supplier_id'], $before_time, $exclude_purchase_id, $before_payment_id);
    return round($they_owe - $we_owe, 2);
}

// "They owe you 1,000.00" / "You owe them 1,000.00" / "Settled".
function partner_net_text($net)
{
    if(abs((float)$net) < 0.005) return 'Settled';
    return ($net > 0 ? 'They owe you ' : 'You owe them ') . 'BDT ' . number_format(abs((float)$net), 2);
}
