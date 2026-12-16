<?php
// Invoice List → Download: the invoice as an A4 PDF, sent as a file download so the
// browser saves it straight to the Downloads folder in one click.

require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/branch_context_helper.php';
require_once '../includes/invoice_posting_helper.php';
require_once '../includes/printing_helper.php';
require_once '../includes/branch_helper.php';
require_once '../includes/paid_wallet_helper.php';
require_once '../includes/print_promo_helper.php';
require_once '../libraries/fpdf/fpdf.php';

$user_id = (int)$_SESSION['user_id'];
ensure_invoice_posting_columns($conn);

$invoice_id = (int)($_GET['id'] ?? 0);
require_branch_record_access($conn, 'invoices', $invoice_id, 'invoice_list.php?error=' . urlencode('Invoice not found.'));

$stmt = mysqli_prepare($conn, "SELECT i.*, c.phone, c.address
    FROM invoices i
    LEFT JOIN customers c ON c.id=i.customer_id AND c.user_id=i.user_id
    WHERE i.id=? AND i.user_id=? LIMIT 1");
mysqli_stmt_bind_param($stmt, 'ii', $invoice_id, $user_id);
mysqli_stmt_execute($stmt);
$invoice = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
mysqli_stmt_close($stmt);
if (!$invoice) {
    header('Location: invoice_list.php?error=' . urlencode('Invoice not found.'));
    exit;
}

$stmt = mysqli_prepare($conn, "SELECT ii.*, p.product_name, p.sku
    FROM invoice_items ii
    LEFT JOIN products p ON p.id=ii.product_id AND p.user_id=?
    WHERE ii.invoice_id=? ORDER BY ii.id");
mysqli_stmt_bind_param($stmt, 'ii', $user_id, $invoice_id);
mysqli_stmt_execute($stmt);
$items = mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC);
mysqli_stmt_close($stmt);

$charges = [];
$charge_table = mysqli_query($conn, "SHOW TABLES LIKE 'invoice_charges'");
if ($charge_table && mysqli_num_rows($charge_table) > 0) {
    $stmt = mysqli_prepare($conn, "SELECT ic.amount, ict.charge_name, ict.charge_type
        FROM invoice_charges ic
        LEFT JOIN invoice_charge_types ict ON ict.id=ic.charge_type_id
        WHERE ic.invoice_id=?");
    mysqli_stmt_bind_param($stmt, 'i', $invoice_id);
    mysqli_stmt_execute($stmt);
    $charges = mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC);
    mysqli_stmt_close($stmt);
}

// Company header: as on the printed invoice (branch address/phone under Multi Branch).
$profile = printing_company_profile_data($conn);
$clean = static function ($value) {
    $value = trim((string)$value);
    return strcasecmp($value, 'none') === 0 ? '' : $value;
};
$company_name = $clean($profile['name'] ?? '') ?: 'Company';
$company_address = $clean($profile['address'] ?? '');
$company_phone = $clean($profile['phone'] ?? '');
$company_email = $clean($profile['email'] ?? '');
$company_logo_file = '';
// Brands (turned on by Super Admin): the branch's brand name replaces the company's.
if ($print_brand = branch_brand_print_identity($conn, $user_id, (int)($invoice['branch_id'] ?? 0))) {
    $company_name = $clean($print_brand['name']);
    $company_logo_file = $print_brand['logo_file'];
}
if ($branch_contact = printing_branch_contact($conn, (int)($invoice['branch_id'] ?? 0))) {
    $company_address = $branch_contact['address'];
    $company_phone = $branch_contact['phone'];
}
if (!company_invoice_contact_visibility($conn, $user_id)['email']) {
    $company_email = '';
}

$paid = (float)$invoice['paid_amount'];
$due = (float)$invoice['due_amount'];
$is_pending = invoice_is_pending($invoice);
$status = $is_pending ? 'PENDING' : strtoupper((string)($invoice['payment_status'] ?: 'due'));
$paid_wallets = $paid > 0.009 ? array_keys(paid_wallets_for_sales_invoices($conn, $user_id, [$invoice_id])[$invoice_id] ?? []) : [];

// FPDF core fonts are Latin-1: other scripts (e.g. Bangla) cannot be drawn.
$txt = static function ($value) {
    $converted = @iconv('UTF-8', 'windows-1252//TRANSLIT//IGNORE', (string)$value);
    return $converted === false ? '' : $converted;
};
$money = static function ($amount) {
    return number_format((float)$amount, 2);
};

class InvoicePdf extends FPDF
{
    // Splits text into lines that fit $width (mm) in the current font.
    public function wrapLines($text, $width)
    {
        $lines = [];
        foreach (preg_split('/\r?\n/', (string)$text) as $paragraph) {
            $line = '';
            foreach (preg_split('/\s+/', trim($paragraph)) as $word) {
                $try = $line === '' ? $word : $line . ' ' . $word;
                if ($this->GetStringWidth($try) <= $width - 2 || $line === '') {
                    $line = $try;
                } else {
                    $lines[] = $line;
                    $line = $word;
                }
            }
            $lines[] = $line;
        }
        return $lines ?: [''];
    }
}

$pdf = new InvoicePdf('P', 'mm', 'A4');
$pdf->SetTitle($txt($invoice['invoice_no']));
$pdf->SetAutoPageBreak(true, 20);
$pdf->AddPage();

// Header
$pdf->SetFillColor(20, 121, 232);
$pdf->Rect(10, 10, 190, 3, 'F');
$pdf->SetY(18);
// A brand logo (JPG, PNG or GIF) sits left of the brand name.
$name_x = 10;
if ($company_logo_file !== '' && in_array(strtolower(pathinfo($company_logo_file, PATHINFO_EXTENSION)), ['jpg', 'jpeg', 'png', 'gif'], true)) {
    try { $pdf->Image($company_logo_file, 10, 16, 0, 12); $name_x = 25; } catch (Throwable $e) {}
}
$pdf->SetX($name_x);
$pdf->SetFont('Arial', 'B', 18);
$pdf->SetTextColor(33, 37, 41);
$pdf->Cell(130 - $name_x, 9, $txt($company_name), 0, 0);
$pdf->SetTextColor(20, 121, 232);
$pdf->Cell(70, 9, 'INVOICE', 0, 1, 'R');

$pdf->SetFont('Arial', '', 9);
$pdf->SetTextColor(80, 80, 80);
$left_lines = array_values(array_filter([
    $company_address,
    $company_phone !== '' ? 'Phone: ' . $company_phone : '',
    $company_email !== '' ? 'Email: ' . $company_email : '',
]));
$right_lines = [
    'Invoice No: ' . $invoice['invoice_no'],
    'Date: ' . app_date($invoice['invoice_date']),
    'Status: ' . $status,
];
for ($i = 0; $i < max(count($left_lines), count($right_lines)); $i++) {
    $pdf->Cell(120, 5, $txt($left_lines[$i] ?? ''), 0, 0);
    $pdf->Cell(70, 5, $txt($right_lines[$i] ?? ''), 0, 1, 'R');
}

// Bill To
$pdf->Ln(4);
$pdf->SetDrawColor(220, 224, 230);
$pdf->Line(10, $pdf->GetY(), 200, $pdf->GetY());
$pdf->Ln(3);
$pdf->SetFont('Arial', 'B', 9);
$pdf->SetTextColor(20, 121, 232);
$pdf->Cell(0, 5, 'BILL TO', 0, 1);
$pdf->SetTextColor(33, 37, 41);
$pdf->SetFont('Arial', 'B', 11);
$pdf->Cell(0, 6, $txt(trim((string)$invoice['customer_name']) ?: 'Walk-in Customer'), 0, 1);
$pdf->SetFont('Arial', '', 9);
if (trim((string)($invoice['phone'] ?? '')) !== '') {
    $pdf->Cell(0, 5, $txt('Phone: ' . $invoice['phone']), 0, 1);
}
if (trim((string)($invoice['address'] ?? '')) !== '') {
    foreach ($pdf->wrapLines('Address: ' . $txt($invoice['address']), 190) as $line) {
        $pdf->Cell(0, 5, $line, 0, 1);
    }
}

// Items
$pdf->Ln(4);
$widths = [10, 100, 20, 30, 30];
$pdf->SetFillColor(20, 121, 232);
$pdf->SetTextColor(255, 255, 255);
$pdf->SetFont('Arial', 'B', 9);
foreach (['#', 'PRODUCT', 'QTY', 'UNIT PRICE', 'TOTAL'] as $index => $heading) {
    $pdf->Cell($widths[$index], 8, $heading, 0, 0, $index >= 2 ? 'R' : 'L', true);
}
$pdf->Ln();
$pdf->SetTextColor(33, 37, 41);
$pdf->SetFont('Arial', '', 9);
$sl = 1;
foreach ($items as $item) {
    $name = trim((string)($item['product_name'] ?? '')) !== '' ? (string)$item['product_name'] : 'Deleted product';
    $quantity = (float)$item['quantity'];
    if ((float)$item['unit_price'] == 0.0) {
        // Same as the invoice page: a free line is "Given" (or "Return" when negative).
        $name .= $quantity < 0 ? ' (Return)' : ' (Given)';
        $quantity = abs($quantity);
    }
    $detail = [];
    if (trim((string)($item['variant_name'] ?? '')) !== '') $detail[] = 'Variant: ' . $item['variant_name'];
    if (trim((string)($item['serial_no'] ?? '')) !== '') $detail[] = 'Serial: ' . $item['serial_no'];
    $lines = $pdf->wrapLines($txt($name), $widths[1]);
    foreach ($detail as $extra) {
        $lines = array_merge($lines, $pdf->wrapLines($txt($extra), $widths[1]));
    }
    $row_height = max(7, count($lines) * 5 + 2);
    if ($pdf->GetY() + $row_height > 277) {
        $pdf->AddPage();
    }
    $y = $pdf->GetY();
    $pdf->Cell($widths[0], $row_height, (string)$sl++, 'B', 0, 'L');
    $x = $pdf->GetX();
    $pdf->Cell($widths[1], $row_height, '', 'B', 0);
    $pdf->Cell($widths[2], $row_height, rtrim(rtrim(number_format($quantity, 2, '.', ''), '0'), '.'), 'B', 0, 'R');
    $pdf->Cell($widths[3], $row_height, $money($item['unit_price']), 'B', 0, 'R');
    $pdf->Cell($widths[4], $row_height, $money($item['total_price']), 'B', 1, 'R');
    $after = $pdf->GetY();
    // Product name and its details, written over the empty product cell.
    $line_y = $y + 1;
    foreach ($lines as $index => $line) {
        $pdf->SetXY($x, $line_y);
        $pdf->SetFont('Arial', $index === 0 ? '' : 'I', $index === 0 ? 9 : 8);
        $pdf->SetTextColor($index === 0 ? 33 : 110, $index === 0 ? 37 : 110, $index === 0 ? 41 : 110);
        $pdf->Cell($widths[1], 5, $line, 0, 0);
        $line_y += 5;
    }
    $pdf->SetFont('Arial', '', 9);
    $pdf->SetTextColor(33, 37, 41);
    $pdf->SetXY(10, $after);
}

// Charges (delivery, discount ...)
foreach ($charges as $charge) {
    $label = trim((string)($charge['charge_name'] ?? '')) ?: 'Charge';
    if (trim((string)($charge['charge_type'] ?? '')) !== '') $label .= ' (' . $charge['charge_type'] . ')';
    $pdf->Cell(160, 7, $txt($label), 'B', 0, 'R');
    $pdf->Cell(30, 7, $money($charge['amount']), 'B', 1, 'R');
}

// Totals
$pdf->Ln(3);
if ($pdf->GetY() > 245) $pdf->AddPage();
$totals_y = $pdf->GetY();
$pdf->SetFont('Arial', 'B', 10);
$pdf->SetFillColor(240, 244, 250);
$pdf->SetX(120);
$pdf->Cell(45, 8, 'Grand Total', 0, 0, 'L', true);
$pdf->Cell(35, 8, 'BDT ' . $money($invoice['total_amount']), 0, 1, 'R', true);
$pdf->SetFont('Arial', '', 10);
$pdf->SetX(120);
$pdf->Cell(45, 7, 'Paid', 0, 0, 'L');
$pdf->Cell(35, 7, 'BDT ' . $money($paid), 0, 1, 'R');
if ($paid_wallets) {
    $pdf->SetFont('Arial', 'I', 8);
    $pdf->SetTextColor(110, 110, 110);
    $pdf->SetX(120);
    foreach ($pdf->wrapLines($txt(implode(', ', $paid_wallets)), 80) as $line) {
        $pdf->SetX(120);
        $pdf->Cell(80, 4, $line, 0, 1, 'L');
    }
    $pdf->SetTextColor(33, 37, 41);
    $pdf->SetFont('Arial', '', 10);
}
if (abs($due) > 0.01) {
    $pdf->SetX(120);
    $pdf->SetFont('Arial', 'B', 10);
    $pdf->SetTextColor(200, 35, 51);
    $pdf->Cell(45, 7, $due < 0 ? 'Outstanding Amount' : 'Due', 0, 0, 'L');
    $pdf->Cell(35, 7, 'BDT ' . $money(abs($due)), 0, 1, 'R');
    $pdf->SetTextColor(33, 37, 41);
}
$totals_bottom = $pdf->GetY();

// Paid seal beside the totals, as on the printed invoice.
$paid_seal = should_print_paid_seal($conn) && !$is_pending && ($invoice['payment_status'] ?? '') === 'paid'
    ? printing_upload_dir_path() . '/' . current_paid_seal_file($conn) : '';
if ($paid_seal !== '' && is_file($paid_seal)) {
    try { $pdf->Image($paid_seal, 70, $totals_y - 2, 26); } catch (Throwable $e) {}
}
$pdf->SetY(max($totals_bottom, $totals_y + 26));

// Notes
if (trim((string)($invoice['notes'] ?? '')) !== '' && should_print_invoice_notes($conn)) {
    $pdf->Ln(3);
    $pdf->SetFont('Arial', 'B', 9);
    $pdf->Cell(0, 5, 'Notes', 0, 1);
    $pdf->SetFont('Arial', '', 9);
    foreach ($pdf->wrapLines($txt($invoice['notes']), 190) as $line) {
        $pdf->Cell(0, 5, $line, 0, 1);
    }
}

// Company seal, thanks and footer.
$company_seal = should_print_company_seal($conn) ? printing_upload_dir_path() . '/' . current_company_seal_file($conn) : '';
if ($company_seal !== '' && is_file($company_seal)) {
    if ($pdf->GetY() > 240) $pdf->AddPage();
    try { $pdf->Image($company_seal, 170, $pdf->GetY() + 4, 26); } catch (Throwable $e) {}
    $pdf->Ln(32);
} else {
    $pdf->Ln(10);
}
$thanks = function_exists('print_thanks_text') ? print_thanks_text($conn) : '';
$thanks = $txt($thanks);
if (trim($thanks) === '' && defined('PRINT_THANKS_DEFAULT')) $thanks = PRINT_THANKS_DEFAULT;
$pdf->SetFont('Arial', 'I', 9);
$pdf->SetTextColor(80, 80, 80);
if (trim($thanks) !== '') $pdf->Cell(0, 6, $thanks, 0, 1, 'C');
$pdf->SetFont('Arial', '', 8);
$pdf->Cell(0, 5, 'Powered by You2technologies.com', 0, 1, 'C');

// "D" = attachment: the browser saves the file instead of opening it. The customer's WhatsApp
// link (share_invoice.php) opens it instead ("I"), so a phone shows it at once.
$filename = preg_replace('/[^A-Za-z0-9_-]+/', '_', (string)$invoice['invoice_no']) . '.pdf';
$pdf->Output(defined('INVOICE_PDF_INLINE') ? 'I' : 'D', $filename);
exit;
