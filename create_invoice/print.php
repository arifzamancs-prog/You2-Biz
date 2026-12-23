<?php

require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/booking_invoice_helper.php';
require_once '../includes/wallet_split_helper.php';
require_once '../includes/printing_helper.php';
require_once '../includes/project_package_helper.php';
require_once '../includes/branch_context_helper.php';
require_once '../includes/multi_branch_helper.php';

ensure_booking_invoice_table($conn);

$user_id = (int)$_SESSION['user_id'];
$branch_scope = branch_scope_sql($conn, 'bi');
$id = (int)($_GET['id'] ?? 0);

ensure_booking_invoice_type_table($conn, $user_id);
$invoice_types = booking_invoice_types($conn, $user_id, false);
$project_package_labels = project_package_labels($conn, $user_id);
$is_housing_company = project_package_company_type($conn, $user_id) === 'Housing';

$stmt = mysqli_prepare(
    $conn,
    "SELECT bi.*,
            c.customer_name,
            c.phone,
            c.email,
            c.address,
            p.project_name,
            pk.package_name,
            w.wallet_name,
            creator.name AS created_by_name
     FROM booking_invoices bi
     LEFT JOIN customers c ON c.id = bi.customer_id AND c.user_id = bi.user_id
     LEFT JOIN projects p ON p.id = bi.project_id AND p.user_id = bi.user_id
     LEFT JOIN packages pk ON pk.id = bi.package_id AND pk.user_id = bi.user_id
     LEFT JOIN wallets w ON w.id = bi.wallet_id AND w.user_id = bi.user_id
     LEFT JOIN users creator ON creator.id = bi.created_by_user_id
     WHERE bi.id=?
     AND bi.user_id=?
     {$branch_scope}
     LIMIT 1"
);
mysqli_stmt_bind_param($stmt, 'ii', $id, $user_id);
mysqli_stmt_execute($stmt);
$result = mysqli_stmt_get_result($stmt);
$invoice = $result ? mysqli_fetch_assoc($result) : null;
// Multi-wallet: "Payment by" lists each wallet with its part.
if($invoice && ($wallet_split_label = wallet_splits_label($conn, $user_id, 'booking', (int)$invoice['id'])) !== ''){
    $invoice['wallet_name'] = $wallet_split_label;
}

if(!$invoice){
    header('Location: index.php?type=booking');
    exit;
}
$invoice_type_key = normalize_booking_invoice_type($invoice['invoice_type'] ?? '', $invoice_types);
$is_monthly_service_charge = $invoice_type_key === 'monthly_service_charge';
$is_service_charge = booking_invoice_is_service_charge_type($invoice_type_key);
$show_installment_ledger_total = in_array(project_package_company_type($conn, $user_id), ['Housing', 'Service type', 'Travel Agency'], true)
    && in_array($invoice_type_key, ['down_payment', 'installment'], true);
$package_total_price = (float)($invoice['total_price'] ?? 0);
if($package_total_price <= 0){ $package_total_price = (float)($invoice['amount'] ?? 0); }
$package_paid_amount = (float)($invoice['amount'] ?? 0);
$package_balance_stmt = mysqli_prepare($conn, "SELECT COALESCE(MAX(NULLIF(total_price,0)),0) AS package_total, COALESCE(SUM(amount),0) AS package_paid FROM booking_invoices WHERE user_id=? AND customer_id=? AND project_id=? AND package_id=? AND status='confirmed' AND invoice_type<>'fixed'");
mysqli_stmt_bind_param($package_balance_stmt, 'iiii', $user_id, $invoice['customer_id'], $invoice['project_id'], $invoice['package_id']);
mysqli_stmt_execute($package_balance_stmt);
$package_balance = mysqli_fetch_assoc(mysqli_stmt_get_result($package_balance_stmt));
if((float)($package_balance['package_total'] ?? 0) > 0) $package_total_price = (float)$package_balance['package_total'];
$package_paid_amount = (float)($package_balance['package_paid'] ?? $package_paid_amount);
if ($show_installment_ledger_total) {
    // Match the ledger allocation: Housing uses File No., services use package.
    $ledger_sql = "SELECT amount,invoice_type,total_price FROM booking_invoices WHERE user_id=? AND customer_id=? AND status='confirmed' AND invoice_type<>'fixed'";
    if ($is_housing_company && trim((string)($invoice['file_no'] ?? '')) !== '') {
        $ledger_stmt = mysqli_prepare($conn, $ledger_sql . ' AND file_no=?');
        mysqli_stmt_bind_param($ledger_stmt, 'iis', $user_id, $invoice['customer_id'], $invoice['file_no']);
    } else {
        $ledger_stmt = mysqli_prepare($conn, $ledger_sql . ' AND project_id=? AND package_id=?');
        mysqli_stmt_bind_param($ledger_stmt, 'iiii', $user_id, $invoice['customer_id'], $invoice['project_id'], $invoice['package_id']);
    }
    mysqli_stmt_execute($ledger_stmt);
    $ledger_result = mysqli_stmt_get_result($ledger_stmt);
    $package_paid_amount = 0;
    $ledger_total_price = 0;
    while ($payment = mysqli_fetch_assoc($ledger_result)) {
        $is_refund = booking_invoice_behavior($conn, $user_id, $payment['invoice_type']) === 'expense';
        $package_paid_amount += $is_refund ? -(float)$payment['amount'] : (float)$payment['amount'];
        if (!$is_refund) $ledger_total_price = max($ledger_total_price, (float)$payment['total_price']);
    }
    mysqli_stmt_close($ledger_stmt);
    if ($ledger_total_price > 0) $package_total_price = $ledger_total_price;
}
$package_due_amount = max(0, $package_total_price - $package_paid_amount);
$show_total_price = !$is_monthly_service_charge && !$is_service_charge;
$show_due_amount = !$is_monthly_service_charge && !$is_service_charge && $package_due_amount > 0.009;
$charge_stmt=mysqli_prepare($conn,'SELECT charge_name,charge_type,charge_amount FROM booking_invoice_charges WHERE booking_invoice_id=? ORDER BY id'); mysqli_stmt_bind_param($charge_stmt,'i',$id); mysqli_stmt_execute($charge_stmt); $charge_result=mysqli_stmt_get_result($charge_stmt); $booking_charges=[]; $base_amount=(float)$invoice['amount']; while($charge=mysqli_fetch_assoc($charge_result)){ $booking_charges[]=$charge; $base_amount += $charge['charge_type']==='less' ? (float)$charge['charge_amount'] : -(float)$charge['charge_amount']; }

$GLOBALS['printing_branch_context'] = (int)($invoice['branch_id'] ?? 0);
$printing_option = current_printing_option($conn);
$custom_size = current_printing_custom_size($conn);
$custom_top_margin = current_printing_custom_top_margin($conn);
$print_top_margin = $printing_option === 'custom'
    ? $custom_top_margin
    : (should_use_general_top_margin($conn) ? current_printing_general_top_margin($conn) : 0);
$company_profile = printing_company_profile_data($conn);
// Multi-branch: address and phone of the invoice's branch.
if($print_branch_contact = printing_branch_contact($conn, (int)($invoice['branch_id'] ?? 0))){
    $company_profile['address'] = $print_branch_contact['address'];
    $company_profile['phone'] = $print_branch_contact['phone'];
}
// My Profile switches: Email / Website can be kept off invoices.
$invoice_contact_visibility = company_invoice_contact_visibility($conn, (int)($_SESSION['user_id'] ?? 0));
if(!$invoice_contact_visibility['email']) $company_profile['email'] = 'None';
if(!$invoice_contact_visibility['website']) $company_profile['website'] = '';
$show_company_profile = should_print_company_profile($conn);
$company_logo_url = should_print_company_logo($conn) ? current_print_company_logo_url($conn) : '';
$has_print_logo = $company_logo_url !== '';
$company_seal_url = should_print_company_seal($conn) ? current_company_seal_url($conn) : '';
$invoice_is_confirmed = strtolower(trim((string) ($invoice['status'] ?? 'pending'))) === 'confirmed';
$paid_seal_url = should_print_paid_seal($conn) && $invoice_is_confirmed ? current_paid_seal_url($conn) : '';
$show_notes = should_print_invoice_notes($conn);
$show_created_by = should_print_invoice_created_by($conn);
$show_invoice_barcode = should_print_invoice_barcode($conn);
$created_by_name = trim((string)($invoice['created_by_name'] ?? '')) ?: trim((string)($company_profile['name'] ?? 'System'));
$page_size = $printing_option === 'pos' ? printing_pos_page_size_css($conn) : ($printing_option === 'custom' ? number_format((float)$custom_size['width'], 2, '.', '') . 'in ' . number_format((float)$custom_size['height'], 2, '.', '') . 'in' : 'A4');
$invoice_width = $printing_option === 'pos' ? printing_pos_width_css($conn) : ($printing_option === 'custom' ? number_format((float)$custom_size['width'], 2, '.', '') . 'in' : '900px');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title><?= htmlspecialchars($invoice['invoice_no']); ?></title>
    <style>
        * { box-sizing: border-box; }
        @page { size: <?= $page_size ?>; margin: 0; }
        body { margin: 0; padding: 36px 18px; background: #eef2f7; color: #172033; font: 14px/1.5 Arial, sans-serif; }
        .invoice-box { width: <?= $invoice_width ?>; max-width: calc(100% - 36px); min-height: 680px; margin: 0 auto; background: #fff; box-shadow: 0 8px 28px rgba(20, 35, 60, .13); }
        .top-bar { height: 8px; background: #1479e8; }
        .invoice-content { padding: 42px 46px; padding-top: calc(42px + <?= number_format((float)$print_top_margin, 2, '.', '') ?>in); }
        .header { display: flex; justify-content: space-between; gap: 20px; align-items: flex-start; padding-bottom: 26px; border-bottom: 2px solid #e9eef5; }
        .company-head { display:block; max-width:55%; } .brand-row { display:flex; align-items:center; gap:14px; } .company-logo { display:block; flex:0 0 auto; width:48px; height:48px; margin:0; object-fit:contain; }
        .brand { color: #1479e8; font-size: 27px; font-weight: 800; letter-spacing: .2px; }
        .company-contact { margin-top:4px; color:#52627a; font-size:15px; font-weight:500; } .company-contact .address-phone { white-space:normal; } .phone-separator { display:none; } .company-phone { display:block; }
        .title { color: #172033; font-size: 29px; font-weight: 800; margin: 0 0 6px; text-align: right; }
        .meta { color: #52627a; font-size: 13px; text-align: right; }
        .badge { display: inline-block; padding: 4px 10px; border-radius: 20px; font-size: 11px; font-weight: 700; text-transform: uppercase; }
        .badge-confirmed { background: #ddf6e6; color: #177a37; } .badge-pending { background: #fff2d5; color: #9a6200; }
        .customer-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 22px; margin: 30px 0; }
        .label { color: #7b8799; font-size: 11px; font-weight: 700; letter-spacing: .7px; text-transform: uppercase; }
        .customer-name { margin-top: 5px; font-size: 18px; font-weight: 700; }
        .contact { color: #52627a; margin-top: 3px; }
        table { width: 100%; border-collapse: collapse; }
        th { padding: 11px 14px; background: #1479e8; color: #fff; font-size: 12px; letter-spacing: .3px; text-align: left; text-transform: uppercase; }
        td { padding: 13px 14px; border-bottom: 1px solid #e5eaf1; }
        .total-row { position:relative; min-height:74px; margin-top:24px; } .summary { width:330px; margin:0 0 0 auto; } .paid-total-seal { position:absolute; left:50%; top:50%; transform:translate(-50%, -50%); } .paid-total-seal img { display:block; max-width:115px; max-height:76px; object-fit:contain; }
        .summary th { background: #f2f6fb; color: #172033; text-align: left; } .summary td { color: #1479e8; font-size: 18px; font-weight: 800; text-align: right; }
        .note { margin-top: 28px; padding: 15px 18px; border-left: 4px solid #1479e8; background: #f4f8fd; color: #45546a; }
        .approval-row { position:relative; display:block; margin-top:44px; min-height:96px; } .seal-block { position:absolute; text-align:center; min-width:130px; } .seal-block img { display:block; margin:0 auto; max-width:115px; max-height:76px; object-fit:contain; } .company-seal-block { right:0; bottom:0; }
        .created-by { margin-top:18px; color:#65748a; font-size:12px; }
        .print-end { break-inside: avoid; page-break-inside: avoid; } .footer { margin-top: 20px; padding-top: 16px; border-top: 1px solid #e5eaf1; color: #7b8799; font-size: 12px; text-align: center; }
        .invoice-barcode-wrap { margin:6px 0 8px; } .invoice-barcode-wrap svg { margin-left:auto; }
        .print-button { border: 0; border-radius: 4px; padding: 10px 16px; background: #1479e8; color: #fff; cursor: pointer; font-weight: 700; }
        <?php if($printing_option === 'pos'){ ?>
        body { font-size:11px; } .invoice-content { padding:18px 14px; padding-top:calc(18px + <?= number_format((float)$print_top_margin, 2, '.', '') ?>in); } .header { gap:8px; padding-bottom:14px; } .company-head { max-width:52%; } .brand-row { gap:7px; } .company-logo { width:34px; height:34px; } .brand { font-size:14px; } .company-contact { margin-top:6px; font-size:8px; } .title { font-size:17px; } .meta { font-size:9px; } .customer-grid { grid-template-columns:1fr; gap:12px; margin:16px 0; } th,td { padding:7px 6px; font-size:9px; } .total-row { min-height:56px; margin-top:14px; } .summary { width:100%; } .paid-total-seal img { max-width:78px; max-height:48px; } .approval-row { margin-top:22px; min-height:72px; } .seal-block { min-width:90px; } .seal-block img { max-width:78px; max-height:48px; } .footer { margin-top:20px; font-size:9px; } .invoice-barcode-wrap { margin:14px 0 0; } .invoice-barcode-wrap svg { margin:0 auto; }
        <?php } ?>
        @media print { body { padding: 0; background: #fff; } .invoice-box { box-shadow: none; max-width: none; } .no-print { display:none; } }
    </style>
<?php if($printing_option !== 'pos'){ echo printing_fit_one_page_html('.invoice-box', printing_fit_area_mm($conn, false), false); } ?>
<?= $printing_option === 'pos' ? printing_pos_fit_script($conn, '.invoice-box', '0') : ''; // POS: one page as tall as the receipt ?>
</head>
<body>
    <div class="invoice-box"><div class="top-bar"></div><div class="invoice-content">
        <div class="header">
            <div class="company-head<?= $has_print_logo ? ' has-logo' : ''; ?>">
                <div class="brand-row">
                    <?php if($company_logo_url !== ''){ ?><img class="company-logo" src="<?= htmlspecialchars($company_logo_url); ?>" alt="Company logo"><?php } ?>
                    <?php if($show_company_profile){ ?><div class="brand"><?= htmlspecialchars($company_profile['name'] ?: 'Company'); ?></div><?php } ?>
                </div>
                <?php if($show_company_profile){ ?><div class="company-contact"><div class="address-phone"><?= !empty($company_profile['address']) && $company_profile['address'] !== 'None' ? htmlspecialchars($company_profile['address']) : ''; ?><?= !empty($company_profile['address']) && $company_profile['address'] !== 'None' && !empty($company_profile['phone']) && $company_profile['phone'] !== 'None' ? '<span class="phone-separator"> · </span>' : ''; ?><?= !empty($company_profile['phone']) && $company_profile['phone'] !== 'None' ? '<span class="company-phone">Phone: ' . htmlspecialchars($company_profile['phone']) . '</span>' : ''; ?></div><?= !empty($company_profile['email']) && $company_profile['email'] !== 'None' ? '<div>Email: ' . htmlspecialchars($company_profile['email']) . '</div>' : ''; ?><?= !empty($company_profile['website']) ? '<div>Website: ' . htmlspecialchars($company_profile['website']) . '</div>' : ''; ?><?= ($company_vat_text = print_vat_text($conn)) !== '' ? '<div style="display:inline-block;margin-top:4px;padding:1px 8px;border:1px solid #1f2933;border-radius:4px"><strong>VAT Reg. No:</strong> ' . htmlspecialchars(substr($company_vat_text, strlen('VAT Reg. No: '))) . '</div>' : ''; ?></div><?php } ?>
            </div>
            <div>
                <p class="title"><?= htmlspecialchars(booking_invoice_page_title($invoice['invoice_type'], $invoice_types)); ?></p>
                <div class="meta">Invoice No: <strong><?= htmlspecialchars($invoice['invoice_no']); ?></strong></div>
                <?php if($show_invoice_barcode && $printing_option !== 'pos'){ ?><div class="invoice-barcode-wrap"><?= printing_invoice_barcode_html($invoice['invoice_no'], 1, 40); ?></div><?php } ?>
                <div class="meta">Date: <strong><?= htmlspecialchars(date('d-m-Y', strtotime($invoice['invoice_date'])) . ($printing_option === 'pos' && !empty($invoice['created_at']) ? ' ' . date('h:i A', strtotime($invoice['created_at'])) : '')); ?></strong></div>
                <div class="meta"><span class="badge badge-<?= ($invoice['status'] ?? 'pending') === 'confirmed' ? 'confirmed' : 'pending'; ?>"><?= htmlspecialchars($invoice['status'] ?? 'pending'); ?></span></div>
                <p><button class="no-print print-button" onclick="window.print()">Print Invoice</button></p>
            </div>
        </div>

<div class="customer-grid"><div><div class="label">Bill To</div><div class="customer-name"><?= htmlspecialchars($invoice['customer_name'] ?: ('Missing Customer #' . (int)$invoice['customer_id'])); ?></div><div class="contact"><strong>Phone:</strong> <?= htmlspecialchars($invoice['phone'] ?: '-'); ?><br><strong>Address:</strong> <?= nl2br(htmlspecialchars($invoice['address'] ?: '-')); ?></div></div><div><div class="label">Invoice Details</div><div class="contact"><strong><?= htmlspecialchars($project_package_labels['project']); ?>:</strong> <?= htmlspecialchars($invoice['project_name'] ?: ('Missing ' . $project_package_labels['project'] . ' #' . (int)$invoice['project_id'])); ?><br><strong><?= htmlspecialchars($project_package_labels['package']); ?>:</strong> <?= htmlspecialchars($invoice['package_name'] ?: ('Missing ' . $project_package_labels['package'] . ' #' . (int)$invoice['package_id'])); ?><?php if($is_housing_company){ ?><br><strong>File No:</strong> <?= htmlspecialchars($invoice['file_no'] ?: '-'); ?><br><strong>Block:</strong> <?= htmlspecialchars($invoice['block_name'] ?: '-'); ?>, <strong>Road No:</strong> <?= htmlspecialchars($invoice['road_no'] ?: '-'); ?>, <strong>Plot No:</strong> <?= htmlspecialchars($invoice['plot_no'] ?: '-'); ?><?php } ?><?php if($show_total_price){ ?><br><strong>Total Price:</strong> BDT <?= number_format($package_total_price, 2); ?><?php } ?></div></div></div>
        <table><thead><tr><th>Description</th><th style="width: 160px;">Payment Type</th><th style="width: 150px;">Payment by</th><th style="width: 160px; text-align:right;">Amount</th></tr></thead><tbody><tr><td><?= htmlspecialchars($invoice['package_name'] ?: ('Missing ' . $project_package_labels['package'] . ' #' . (int)$invoice['package_id'])); ?></td><td><?= htmlspecialchars(booking_invoice_type_label($invoice['invoice_type'], $invoice_types)); ?></td><td><?= htmlspecialchars($invoice['wallet_name'] ?: ('Missing Wallet #' . (int)$invoice['wallet_id'])); ?></td><td style="text-align:right;">BDT <?=number_format($base_amount,2)?></td></tr><?php foreach($booking_charges as $charge){ ?><tr><td><?=htmlspecialchars($charge['charge_name'])?> (<?= $charge['charge_type']==='less'?'Less':'Add' ?>)</td><td></td><td></td><td style="text-align:right;"><?= $charge['charge_type']==='less'?'- ':'+ ' ?>BDT <?=number_format((float)$charge['charge_amount'],2)?></td></tr><?php } ?></tbody></table>

        <div class="total-row">
            <?php if($paid_seal_url !== ''){ ?><div class="paid-total-seal"><img src="<?= htmlspecialchars($paid_seal_url); ?>" alt="Paid seal"></div><?php } ?>
            <table class="summary">
                <tr>
                    <th><?= ($show_installment_ledger_total || $is_monthly_service_charge) ? 'Total Paid' : 'Paid Amount' ?></th>
                    <?php // A pending invoice's money has not been received yet, so it counts as unpaid (Due already excludes it). ?>
                    <td>BDT <?= htmlspecialchars(number_format($show_installment_ledger_total ? $package_paid_amount : ($invoice_is_confirmed ? (float)$invoice['amount'] : 0), 2)); ?></td>
                </tr>
                <?php if($show_due_amount){ ?><tr><th>Due Amount</th><td>BDT <?= htmlspecialchars(number_format($package_due_amount, 2)); ?></td></tr><?php } ?>
            </table>
        </div>

        <?php if(($show_notes || $is_service_charge) && !empty($invoice['notes'])){ ?>
            <div class="note">
                <strong>Note:</strong><br>
                <?= nl2br(htmlspecialchars($invoice['notes'])); ?>
            </div>
        <?php } ?>
        <?php if($company_seal_url !== ''){ ?><div class="approval-row">
            <?php if($company_seal_url !== ''){ ?><div class="seal-block company-seal-block"><img src="<?= htmlspecialchars($company_seal_url); ?>" alt="Company seal"></div><?php } ?>
        </div><?php } ?>
        <?php if($show_created_by){ ?><div class="created-by">Created by: <strong><?= htmlspecialchars($created_by_name); ?></strong></div><?php } ?>
        <div class="print-end"><?= print_promo_html($conn); ?><?php if($show_invoice_barcode && $printing_option === 'pos'){ ?><div class="invoice-barcode-wrap"><?= printing_invoice_barcode_html($invoice['invoice_no'], 0.9, 36); ?></div><?php } ?><div class="footer"><?= htmlspecialchars(print_thanks_text($conn)); ?></div><?= printing_powered_by_html(); ?></div>
    </div></div>
</body>
</html>
