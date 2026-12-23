<?php
// Last 3 sales of a product (date, price, qty, invoice, customer): shown when the mouse rests on
// the Price box of a line on Create / Edit Invoice (includes/product_price_history_helper.php).
require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/date_helper.php';

header('Content-Type: application/json');
$user_id = (int)($_SESSION['user_id'] ?? 0);
$product_id = (int)($_GET['product_id'] ?? 0);
if ($user_id <= 0 || $product_id <= 0) {
    echo json_encode(['ok' => false, 'rows' => []]);
    exit;
}
$stmt = mysqli_prepare($conn, "SELECT i.invoice_date, i.invoice_no, COALESCE(NULLIF(TRIM(i.customer_name), ''), 'Instant Customer') AS customer_name, ii.unit_price, ii.quantity
    FROM invoice_items ii
    INNER JOIN invoices i ON i.id = ii.invoice_id
    WHERE i.user_id = ? AND ii.product_id = ? AND ii.quantity > 0 AND COALESCE(i.accounting_status, 'posted') = 'posted'
    ORDER BY i.invoice_date DESC, i.id DESC, ii.id DESC
    LIMIT 3");
mysqli_stmt_bind_param($stmt, 'ii', $user_id, $product_id);
mysqli_stmt_execute($stmt);
$result = mysqli_stmt_get_result($stmt);
$rows = [];
while ($row = mysqli_fetch_assoc($result)) {
    $rows[] = [
        'date' => app_date($row['invoice_date']),
        'price' => number_format((float)$row['unit_price'], 2),
        'qty' => rtrim(rtrim(number_format((float)$row['quantity'], 2, '.', ''), '0'), '.'),
        'invoice' => (string)$row['invoice_no'],
        'customer' => (string)$row['customer_name'],
    ];
}
echo json_encode(['ok' => true, 'rows' => $rows]);
