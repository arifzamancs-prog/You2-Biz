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
