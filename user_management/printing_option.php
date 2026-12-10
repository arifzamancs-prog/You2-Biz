<?php

require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/printing_helper.php';

require_admin_module_access();

$settings_branch_id = printing_branch_id($conn);
if($_SERVER['REQUEST_METHOD'] === 'POST' && (int)($_POST['settings_branch_id'] ?? -1) !== $settings_branch_id){
    http_response_code(409);
    exit('Branch changed. Reload Printing Option before saving settings.');
}

$message = $_SESSION['printing_option_flash_message'] ?? '';
$message_type = $_SESSION['printing_option_flash_type'] ?? '';
unset($_SESSION['printing_option_flash_message'], $_SESSION['printing_option_flash_type']);

if($_SERVER['REQUEST_METHOD'] === 'POST'){
    $printing_option = normalize_printing_option(
        $_POST['printing_option'] ?? 'general'
    );
    $custom_width = $_POST['custom_width'] ?? 8.27;
    $custom_height = $_POST['custom_height'] ?? 11.69;
    $custom_top_margin = $_POST['custom_top_margin'] ?? 0.50;
    $general_top_margin = $_POST['general_top_margin'] ?? 0.50;
    $print_invoice_notes = $_POST['print_invoice_notes'] ?? 'active';
    $print_invoice_created_by = $_POST['print_invoice_created_by'] ?? 'active';
    $print_company_seal = $_POST['print_company_seal'] ?? 'inactive';
    $print_paid_seal = $_POST['print_paid_seal'] ?? 'inactive';
    $print_company_logo = $_POST['print_company_logo'] ?? 'inactive';
    $print_company_profile = $_POST['print_company_profile'] ?? 'active';
    $print_general_top_margin = $_POST['print_general_top_margin'] ?? 'inactive';
    $print_invoice_barcode = $_POST['print_invoice_barcode'] ?? 'active';
    $current_company_seal_file = current_company_seal_file($conn);
    $current_paid_seal_file = current_paid_seal_file($conn);

    [$company_seal_ok, $company_seal_file, $company_seal_changed, $company_seal_error] = printing_upload_file(
        'company_seal_file',
        $current_company_seal_file,
        'company-seal'
    );
    [$paid_seal_ok, $paid_seal_file, $paid_seal_changed, $paid_seal_error] = printing_upload_file(
        'paid_seal_file',
        $current_paid_seal_file,
        'paid-seal'
    );

    // Invoice header image (company only): a new upload replaces it; "Remove" clears it.
    $header_ok = true;
    $header_error = '';
    $header_file = null;
    $header_changed = false;
    if(!is_super_admin_user()){
        [$header_ok, $header_file, $header_changed, $header_error] = printing_upload_file('invoice_header_file', print_invoice_header_file($conn), 'invoice-header');
        if($header_ok && !$header_changed && !empty($_POST['remove_invoice_header'])) $header_file = '';
    }

    if(!$header_ok){
        $message = $header_error;
        $message_type = 'danger';
    }elseif(!$company_seal_ok){
        $message = $company_seal_error;
        $message_type = 'danger';
    }elseif(!$paid_seal_ok){
        $message = $paid_seal_error;
        $message_type = 'danger';
    }else{
        if(save_printing_option(
            $conn,
            $printing_option,
            $custom_width,
            $custom_height,
            $custom_top_margin,
            $print_invoice_notes,
            $print_invoice_created_by,
            $company_seal_file,
            $paid_seal_file,
            $print_company_seal,
            $print_paid_seal,
            $print_company_logo,
            $print_company_profile,
            $general_top_margin,
            $print_general_top_margin,
            $print_invoice_barcode
        ) && save_pos_paper_settings($conn, $_POST['pos_paper_width'] ?? 80, $_POST['pos_paper_margin'] ?? 4)){
            $message = 'Printing option updated successfully.';

            // Super admin edits only the defaults for new companies; the message is one per company (all branches).
            if(!is_super_admin_user()){
                save_print_promo_settings($conn, $_POST['print_promo_status'] ?? 'inactive', $_POST['print_promo_message'] ?? '');
                save_print_vat_settings($conn, $_POST['print_vat_status'] ?? 'inactive', $_POST['print_vat_reg_no'] ?? '');
                save_print_thanks_text($conn, $_POST['print_thanks_text'] ?? '');
                if($header_file !== null && save_print_invoice_header_file($conn, $header_file)) $header_changed = false;
            }

            if($company_seal_changed || $paid_seal_changed){
                $message .= ' Seal stamp preview and print settings have been updated.';
            }

            $_SESSION['printing_option_flash_message'] = $message;
            $_SESSION['printing_option_flash_type'] = 'success';
            header('Location: printing_option.php');
            exit;
        }else{
            $message = 'Printing option could not be updated.';
            $message_type = 'danger';
        }
    }
}

// A header uploaded in a save that failed is not kept in the folder.
if(!empty($header_changed) && !empty($header_file) && is_file(printing_upload_dir_path() . '/' . $header_file)){
    @unlink(printing_upload_dir_path() . '/' . $header_file);
}

$current_option = current_printing_option($conn);
$custom_size = current_printing_custom_size($conn);
$custom_top_margin = current_printing_custom_top_margin($conn);
$general_top_margin = current_printing_general_top_margin($conn);
$print_invoice_notes = current_print_invoice_notes_option($conn);
$print_invoice_created_by = current_print_invoice_created_by_option($conn);
$print_company_seal = current_print_company_seal_option($conn);
$print_paid_seal = current_print_paid_seal_option($conn);
$print_company_logo = current_print_company_logo_option($conn);
$print_company_profile = current_print_company_profile_option($conn);
$print_general_top_margin = current_print_general_top_margin_option($conn);
$print_invoice_barcode = current_print_invoice_barcode_option($conn);
$pos_paper_width = current_pos_paper_width($conn);
$pos_paper_margin = current_pos_paper_margin($conn);
$company_seal_url = current_company_seal_url($conn);
$paid_seal_url = current_paid_seal_url($conn);
$company_logo_url = current_print_company_logo_url($conn);
$print_promo = print_promo_settings($conn);
$invoice_header_url = is_super_admin_user() ? '' : print_invoice_header_url($conn);
$print_vat = print_vat_settings($conn);

require_once '../includes/header.php';
require_once '../includes/navbar.php';
require_once '../includes/sidebar.php';

?>

<div class="row">
    <div class="col-lg-7">
        <div class="card">
            <div class="card-header">
                <h3 class="card-title">Printing Option</h3>
            </div>

            <div class="card-body">
                <?php if($message){ ?>
                    <div class="alert alert-<?= htmlspecialchars($message_type); ?>">
                        <?= htmlspecialchars($message); ?>
                    </div>
                <?php } ?>

                <form method="post" enctype="multipart/form-data">
                    <input type="hidden" name="settings_branch_id" value="<?= $settings_branch_id; ?>">
                    <?php if(!is_super_admin_user() && company_multi_branch_enabled($conn, (int)$_SESSION['user_id'])){ ?>
                    <div class="alert alert-info">
                        Printing settings for: <strong><?= htmlspecialchars($settings_branch_id > 0 ? current_branch_label($conn) : 'Company Default'); ?></strong>.
                    </div>
                    <?php } ?>
                    <div class="form-group">
                        <label>Print Style</label>

                        <div class="custom-control custom-radio mb-2">
                            <input
                                type="radio"
                                id="printing_general"
                                name="printing_option"
                                value="general"
                                class="custom-control-input"
                                <?= $current_option === 'general' ? 'checked' : ''; ?>>
                            <label class="custom-control-label" for="printing_general">
                                General Print
                            </label>
                        </div>

                        <div class="custom-control custom-radio mb-2">
                            <input
                                type="radio"
                                id="printing_pos"
                                name="printing_option"
                                value="pos"
                                class="custom-control-input"
                                <?= $current_option === 'pos' ? 'checked' : ''; ?>>
                            <label class="custom-control-label" for="printing_pos">
                                POS Print
                            </label>
                        </div>

                        <div class="custom-control custom-radio">
                            <input
                                type="radio"
                                id="printing_custom"
                                name="printing_option"
                                value="custom"
                                class="custom-control-input"
                                <?= $current_option === 'custom' ? 'checked' : ''; ?>>
                            <label class="custom-control-label" for="printing_custom">
                                Custom Size
                            </label>
                        </div>
                    </div>

                    <div
                        id="pos_size_fields"
                        class="border rounded p-3 mb-3"
                        style="<?= $current_option === 'pos' ? '' : 'display:none;'; ?>">

                        <div class="row">
                            <div class="col-md-6">
                                <div class="form-group mb-md-0">
                                    <label>POS Paper Width</label>
                                    <select name="pos_paper_width" class="form-control">
                                        <option value="80" <?= $pos_paper_width === 80 ? 'selected' : ''; ?>>80mm (3 inch)</option>
                                        <option value="58" <?= $pos_paper_width === 58 ? 'selected' : ''; ?>>58mm (2 inch)</option>
                                    </select>
                                </div>
                            </div>

                            <div class="col-md-6">
                                <div class="form-group mb-0">
                                    <label>POS Margin (mm)</label>
                                    <input
                                        type="number"
                                        step="0.5"
                                        min="0"
                                        max="10"
                                        name="pos_paper_margin"
                                        class="form-control"
                                        value="<?= htmlspecialchars(rtrim(rtrim(number_format($pos_paper_margin, 1, '.', ''), '0'), '.')); ?>">
                                </div>
                            </div>
                        </div>
                        <div class="text-muted small mt-2">
                            Pick the paper roll your POS printer uses. A smaller margin fills more of the paper (0 to 10 mm, default 4).
                        </div>
                    </div>

                    <div
                        id="custom_size_fields"
                        class="border rounded p-3 mb-3"
                        style="<?= $current_option === 'custom' ? '' : 'display:none;'; ?>">

                        <div class="row">
                            <div class="col-md-4">
                                <div class="form-group mb-md-0">
                                    <label>Width (Inch)</label>
                                    <input
                                        type="number"
                                        step="0.01"
                                        min="1"
                                        name="custom_width"
                                        class="form-control"
                                        value="<?= htmlspecialchars($custom_size['width']); ?>">
                                </div>
                            </div>

                            <div class="col-md-4">
                                <div class="form-group mb-md-0">
                                    <label>Height (Inch)</label>
                                    <input
                                        type="number"
                                        step="0.01"
                                        min="1"
                                        name="custom_height"
                                        class="form-control"
                                        value="<?= htmlspecialchars($custom_size['height']); ?>">
                                </div>
                            </div>

                            <div class="col-md-4">
                                <div class="form-group mb-0">
                                    <label>Top Margin (Inch)</label>
                                    <input
                                        type="number"
                                        step="0.01"
                                        min="0"
                                        name="custom_top_margin"
                                        class="form-control"
                                        value="<?= htmlspecialchars($custom_top_margin); ?>">
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="border rounded p-3 mb-3 print-general-only" style="<?= $current_option === 'general' ? '' : 'display:none;'; ?>">
                        <label>General Print Top Margin</label>
                        <div class="text-muted small mb-3">
                            When enabled, General Print will begin from the specified top margin value in inches.
                        </div>

                        <div class="row">
                            <div class="col-md-6">
                                <div class="form-group mb-0">
                                    <label>Top Margin (Inch)</label>
                                    <input
                                        type="number"
                                        step="0.01"
                                        min="0"
                                        name="general_top_margin"
                                        class="form-control"
                                        value="<?= htmlspecialchars($general_top_margin); ?>">
                                </div>
                            </div>

                            <div class="col-md-6 mt-3 mt-md-0">
                                <div class="custom-control custom-radio mb-2">
                                    <input
                                        type="radio"
                                        id="print_general_top_margin_active"
                                        name="print_general_top_margin"
                                        value="active"
                                        class="custom-control-input"
                                        <?= $print_general_top_margin === 'active' ? 'checked' : ''; ?>>
                                    <label class="custom-control-label" for="print_general_top_margin_active">
                                        Active
                                    </label>
                                </div>

                                <div class="custom-control custom-radio">
                                    <input
                                        type="radio"
                                        id="print_general_top_margin_inactive"
                                        name="print_general_top_margin"
                                        value="inactive"
                                        class="custom-control-input"
                                        <?= $print_general_top_margin === 'inactive' ? 'checked' : ''; ?>>
                                    <label class="custom-control-label" for="print_general_top_margin_inactive">
                                        Inactive
                                    </label>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="border rounded p-3 mb-3">
                        <div class="form-group">
                            <label>Invoice Note Print</label>

                            <div class="custom-control custom-radio mb-2">
                                <input
                                    type="radio"
                                    id="invoice_notes_active"
                                    name="print_invoice_notes"
                                    value="active"
                                    class="custom-control-input"
                                    <?= $print_invoice_notes === 'active' ? 'checked' : ''; ?>>
                                <label class="custom-control-label" for="invoice_notes_active">
                                    Active
                                </label>
                            </div>

                            <div class="custom-control custom-radio">
                                <input
                                    type="radio"
                                    id="invoice_notes_inactive"
                                    name="print_invoice_notes"
                                    value="inactive"
                                    class="custom-control-input"
                                    <?= $print_invoice_notes === 'inactive' ? 'checked' : ''; ?>>
                                <label class="custom-control-label" for="invoice_notes_inactive">
                                    Inactive
                                </label>
                            </div>
                        </div>

                        <div class="form-group mb-0">
                            <label>Print Invoice Created By</label>

                            <div class="custom-control custom-radio mb-2">
                                <input
                                    type="radio"
                                    id="invoice_created_by_active"
                                    name="print_invoice_created_by"
                                    value="active"
                                    class="custom-control-input"
                                    <?= $print_invoice_created_by === 'active' ? 'checked' : ''; ?>>
                                <label class="custom-control-label" for="invoice_created_by_active">
                                    Active
                                </label>
                            </div>

                            <div class="custom-control custom-radio">
                                <input
                                    type="radio"
                                    id="invoice_created_by_inactive"
                                    name="print_invoice_created_by"
                                    value="inactive"
                                    class="custom-control-input"
                                    <?= $print_invoice_created_by === 'inactive' ? 'checked' : ''; ?>>
                                <label class="custom-control-label" for="invoice_created_by_inactive">
                                    Inactive
                                </label>
                            </div>
                        </div>
                    </div>

                    <div class="border rounded p-3 mb-3 print-general-only" style="<?= $current_option === 'general' ? '' : 'display:none;'; ?>">
                        <div class="d-flex justify-content-between align-items-center flex-wrap mb-3">
                            <div>
                                <label class="mb-1">General Print Seal / Stamp</label>
                                <div class="text-muted small">
                                    Company seal and paid seal will be used on General Print only.
                                </div>
                            </div>
                        </div>

                        <div class="row">
                            <div class="col-md-6">
                                <div class="form-group">
                                    <label>Company Seal Stamp</label>
                                    <input
                                        type="file"
                                        name="company_seal_file"
                                        id="company_seal_file"
                                        class="form-control-file"
                                        accept=".png,.jpg,.jpeg,.webp">
                                    <small class="form-text text-muted">
                                        Recommended transparent PNG for better print.
                                    </small>
                                </div>

                                <div class="border rounded p-3 bg-light text-center mb-3">
                                    <img
                                        id="company_seal_preview"
                src="<?= htmlspecialchars($company_seal_url !== '' ? $company_seal_url : '/assets/you2biz-logo.png'); ?>"
                                        alt="Company Seal Preview"
                                        style="max-width: 110px; max-height: 90px; width: auto; <?= $company_seal_url !== '' ? '' : 'opacity:.18;'; ?>">
                                </div>

                                <div class="form-group mb-0">
                                    <label>Print Company Seal</label>

                                    <div class="custom-control custom-radio mb-2">
                                        <input
                                            type="radio"
                                            id="print_company_seal_active"
                                            name="print_company_seal"
                                            value="active"
                                            class="custom-control-input"
                                            <?= $print_company_seal === 'active' ? 'checked' : ''; ?>>
                                        <label class="custom-control-label" for="print_company_seal_active">
                                            Active
                                        </label>
                                    </div>

                                    <div class="custom-control custom-radio">
                                        <input
                                            type="radio"
                                            id="print_company_seal_inactive"
                                            name="print_company_seal"
                                            value="inactive"
                                            class="custom-control-input"
                                            <?= $print_company_seal === 'inactive' ? 'checked' : ''; ?>>
                                        <label class="custom-control-label" for="print_company_seal_inactive">
                                            Inactive
                                        </label>
                                    </div>
                                </div>
                            </div>

                            <div class="col-md-6 mt-4 mt-md-0">
                                <div class="form-group">
                                    <label>Paid Seal Stamp</label>
                                    <input
                                        type="file"
                                        name="paid_seal_file"
                                        id="paid_seal_file"
                                        class="form-control-file"
                                        accept=".png,.jpg,.jpeg,.webp">
                                    <small class="form-text text-muted">
                                        This will appear on paid invoices in General Print.
                                    </small>
                                </div>

                                <div class="border rounded p-3 bg-light text-center mb-3">
                                    <img
                                        id="paid_seal_preview"
                src="<?= htmlspecialchars($paid_seal_url !== '' ? $paid_seal_url : '/assets/you2biz-logo.png'); ?>"
                                        alt="Paid Seal Preview"
                                        style="max-width: 110px; max-height: 90px; width: auto; <?= $paid_seal_url !== '' ? '' : 'opacity:.18;'; ?>">
                                </div>

                                <div class="form-group mb-0">
                                    <label>Print Paid Seal</label>

                                    <div class="custom-control custom-radio mb-2">
                                        <input
                                            type="radio"
                                            id="print_paid_seal_active"
                                            name="print_paid_seal"
                                            value="active"
                                            class="custom-control-input"
                                            <?= $print_paid_seal === 'active' ? 'checked' : ''; ?>>
                                        <label class="custom-control-label" for="print_paid_seal_active">
                                            Active
                                        </label>
                                    </div>

                                    <div class="custom-control custom-radio">
                                        <input
                                            type="radio"
                                            id="print_paid_seal_inactive"
                                            name="print_paid_seal"
                                            value="inactive"
                                            class="custom-control-input"
                                            <?= $print_paid_seal === 'inactive' ? 'checked' : ''; ?>>
                                        <label class="custom-control-label" for="print_paid_seal_inactive">
                                            Inactive
                                        </label>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="border rounded p-3 mb-3">
                        <label class="mb-1">Company Profile on Invoice Header</label>
                        <div class="text-muted small mb-3">
                            Show or hide company name, address, phone and email on sales invoice print.
                        </div>

                        <div class="custom-control custom-radio mb-2">
                            <input
                                type="radio"
                                id="print_company_profile_active"
                                name="print_company_profile"
                                value="active"
                                class="custom-control-input"
                                <?= $print_company_profile === 'active' ? 'checked' : ''; ?>>
                            <label class="custom-control-label" for="print_company_profile_active">
                                Active
                            </label>
                        </div>

                        <div class="custom-control custom-radio">
                            <input
                                type="radio"
                                id="print_company_profile_inactive"
                                name="print_company_profile"
                                value="inactive"
                                class="custom-control-input"
                                <?= $print_company_profile === 'inactive' ? 'checked' : ''; ?>>
                            <label class="custom-control-label" for="print_company_profile_inactive">
                                Inactive
                            </label>
                        </div>

                        <?php if(!is_super_admin_user()){ ?>
                        <div class="print-pos-hide" style="<?= $current_option === 'pos' ? 'display:none;' : ''; ?>">
                        <div id="invoice_header_fields" class="border-top pt-3 mt-3" style="<?= $print_company_profile === 'inactive' ? '' : 'display:none'; ?>">
                            <label class="mb-1" for="invoice_header_file">Invoice Header <small class="text-muted">(your own pad / banner)</small></label>
                            <div class="text-muted small mb-2">
                                Printed on the left, in the same row as the title, Invoice No and barcode on the right. Any size fits the space left there without stretching;
                                wide images such as <strong>1200 &times; 400 px</strong> come out largest. PNG or JPG; you can crop it after choosing.
                            </div>
                            <input type="file" name="invoice_header_file" id="invoice_header_file" class="form-control-file mb-2" accept=".png,.jpg,.jpeg,.webp">
                            <div class="border rounded bg-light p-2 d-flex align-items-center" style="height:120px">
                                <img id="invoice_header_preview" src="<?= htmlspecialchars($invoice_header_url); ?>" alt="Invoice Header" style="max-width:100%;max-height:100%;object-fit:contain;<?= $invoice_header_url === '' ? 'display:none' : ''; ?>">
                                <span id="invoice_header_empty" class="text-muted small" style="<?= $invoice_header_url !== '' ? 'display:none' : ''; ?>">No header uploaded yet.</span>
                            </div>
                            <div class="mt-2 d-flex align-items-center flex-wrap">
                                <button type="button" id="invoice_header_recrop" class="btn btn-outline-secondary btn-sm mr-3" style="display:none"><i class="fas fa-crop-alt mr-1"></i>Crop again</button>
                                <?php if($invoice_header_url !== ''){ ?>
                                <div class="custom-control custom-checkbox">
                                    <input type="checkbox" class="custom-control-input" id="remove_invoice_header" name="remove_invoice_header" value="1">
                                    <label class="custom-control-label" for="remove_invoice_header">Remove header</label>
                                </div>
                                <?php } ?>
                            </div>
                        </div>
                        </div>
                        <?php } ?>
                    </div>

                    <div class="border rounded p-3 mb-3">
                        <label class="mb-1">Invoice Barcode Print</label>
                        <div class="text-muted small mb-3">
                            Print the Invoice No as a barcode on invoices, in General, POS and Custom Size print.
                        </div>

                        <div class="custom-control custom-radio mb-2">
                            <input
                                type="radio"
                                id="print_invoice_barcode_active"
                                name="print_invoice_barcode"
                                value="active"
                                class="custom-control-input"
                                <?= $print_invoice_barcode === 'active' ? 'checked' : ''; ?>>
                            <label class="custom-control-label" for="print_invoice_barcode_active">
                                Active
                            </label>
                        </div>

                        <div class="custom-control custom-radio">
                            <input
                                type="radio"
                                id="print_invoice_barcode_inactive"
                                name="print_invoice_barcode"
                                value="inactive"
                                class="custom-control-input"
                                <?= $print_invoice_barcode === 'inactive' ? 'checked' : ''; ?>>
                            <label class="custom-control-label" for="print_invoice_barcode_inactive">
                                Inactive
                            </label>
                        </div>
                    </div>

                    <div class="border rounded p-3 mb-3">
                        <label class="mb-1">Company Logo Print</label>
                        <div class="text-muted small mb-3">
                            This You2 Biz logo is used by default. After the company updates its profile photo, that photo will be used as the print logo instead.
                        </div>

                        <div class="row align-items-center">
                            <div class="col-md-4 mb-3 mb-md-0">
                                <div class="border rounded p-2 bg-light text-center" style="height: 120px; overflow: hidden;">
                                    <img
                src="<?= htmlspecialchars($company_logo_url !== '' ? $company_logo_url : '/assets/you2biz-logo.png'); ?>"
                                        alt="Company Logo Preview"
                                        style="display: block; width: 100%; max-width: 150px; height: 100px; max-height: 100%; margin: 0 auto; object-fit: contain; opacity: <?= $company_logo_url !== '' ? '1' : '.12'; ?>;">
                                </div>
                            </div>

                            <div class="col-md-8">
                                <div class="custom-control custom-radio mb-2">
                                    <input
                                        type="radio"
                                        id="print_company_logo_active"
                                        name="print_company_logo"
                                        value="active"
                                        class="custom-control-input"
                                        <?= $print_company_logo === 'active' ? 'checked' : ''; ?>>
                                    <label class="custom-control-label" for="print_company_logo_active">
                                        Active
                                    </label>
                                </div>

                                <div class="custom-control custom-radio">
                                    <input
                                        type="radio"
                                        id="print_company_logo_inactive"
                                        name="print_company_logo"
                                        value="inactive"
                                        class="custom-control-input"
                                        <?= $print_company_logo === 'inactive' ? 'checked' : ''; ?>>
                                    <label class="custom-control-label" for="print_company_logo_inactive">
                                        Inactive
                                    </label>
                                </div>
                            </div>
                        </div>
                    </div>

                    <?php if(!is_super_admin_user()){ ?>
                    <div class="border rounded p-3 mb-3">
                        <label class="mb-1">Promotional / Special Message</label>
                        <div class="text-muted small mb-3">
                            A message such as an offer or greeting, printed in a box at the bottom of the sales invoice, just above "Thank you".
                            <?php if(company_multi_branch_enabled($conn, (int)$_SESSION['user_id'])){ ?>The same message is used by every branch.<?php } ?>
                        </div>

                        <div class="custom-control custom-radio mb-2">
                            <input
                                type="radio"
                                id="print_promo_status_active"
                                name="print_promo_status"
                                value="active"
                                class="custom-control-input"
                                <?= $print_promo['status'] === 'active' ? 'checked' : ''; ?>>
                            <label class="custom-control-label" for="print_promo_status_active">
                                Active
                            </label>
                        </div>

                        <div class="custom-control custom-radio mb-3">
                            <input
                                type="radio"
                                id="print_promo_status_inactive"
                                name="print_promo_status"
                                value="inactive"
                                class="custom-control-input"
                                <?= $print_promo['status'] !== 'active' ? 'checked' : ''; ?>>
                            <label class="custom-control-label" for="print_promo_status_inactive">
                                Inactive
                            </label>
                        </div>

                        <textarea
                            name="print_promo_message"
                            class="form-control"
                            rows="3"
                            maxlength="<?= PRINT_PROMO_MAX_LENGTH; ?>"
                            placeholder="e.g. Eid offer: 10% off on your next purchase!"><?= htmlspecialchars($print_promo['message']); ?></textarea>
                        <small class="text-muted">Up to <?= PRINT_PROMO_MAX_LENGTH; ?> characters. Printed only while Active.</small>
                    </div>

                    <div class="border rounded p-3 mb-3">
                        <label class="mb-1">VAT Reg. No</label>
                        <div class="text-muted small mb-3">
                            Your VAT registration (BIN) number, printed under the company contact on sales invoices and POS receipts.
                        </div>

                        <div class="custom-control custom-radio mb-2">
                            <input
                                type="radio"
                                id="print_vat_status_active"
                                name="print_vat_status"
                                value="active"
                                class="custom-control-input"
                                <?= $print_vat['status'] === 'active' ? 'checked' : ''; ?>>
                            <label class="custom-control-label" for="print_vat_status_active">
                                Active
                            </label>
                        </div>

                        <div class="custom-control custom-radio mb-3">
                            <input
                                type="radio"
                                id="print_vat_status_inactive"
                                name="print_vat_status"
                                value="inactive"
                                class="custom-control-input"
                                <?= $print_vat['status'] !== 'active' ? 'checked' : ''; ?>>
                            <label class="custom-control-label" for="print_vat_status_inactive">
                                Inactive
                            </label>
                        </div>

                        <input
                            type="text"
                            name="print_vat_reg_no"
                            class="form-control"
                            maxlength="<?= PRINT_VAT_MAX_LENGTH; ?>"
                            value="<?= htmlspecialchars($print_vat['reg_no']); ?>"
                            placeholder="e.g. 000123456-0101">
                        <small class="text-muted">Printed as "VAT Reg. No: …" only while Active.</small>
                    </div>

                    <div class="border rounded p-3 mb-3">
                        <label class="mb-1" for="print_thanks_text">Invoice Closing Text</label>
                        <div class="text-muted small mb-2">
                            The line printed at the bottom of sales invoices and POS receipts.
                        </div>
                        <input
                            type="text"
                            id="print_thanks_text"
                            name="print_thanks_text"
                            class="form-control"
                            maxlength="<?= PRINT_THANKS_MAX_LENGTH; ?>"
                            value="<?= htmlspecialchars(print_thanks_text($conn)); ?>"
                            placeholder="<?= htmlspecialchars(PRINT_THANKS_DEFAULT); ?>">
                        <small class="text-muted">Leave it empty to use the default: "<?= htmlspecialchars(PRINT_THANKS_DEFAULT); ?>"</small>
                    </div>
                    <?php } ?>

                    <button type="submit" class="btn btn-primary">
                        <i class="fas fa-save"></i>
                        Save Settings
                    </button>
                </form>
            </div>
        </div>
    </div>
</div>

<?php
$page_script = '
<script src="' . htmlspecialchars(app_path('assets/js/image_cropper.js')) . '"></script>
<script>
$(function(){
    // Invoice Header: shown while Company Profile is Inactive; crop before upload.
    function toggleInvoiceHeader(){ $("#invoice_header_fields").toggle($("#print_company_profile_inactive").is(":checked")); }
    $("input[name=\"print_company_profile\"]").on("change", toggleInvoiceHeader);
    var headerInput = document.getElementById("invoice_header_file");
    if(headerInput && window.ImageCropper){
        ImageCropper.attach(headerInput, {preview: document.getElementById("invoice_header_preview"), recropButton: document.getElementById("invoice_header_recrop")});
        headerInput.addEventListener("change", function(){ if(this.files && this.files.length){ $("#invoice_header_preview").show(); $("#invoice_header_empty").hide(); $("#invoice_header_recrop").show(); } });
    }

    function toggleCustomSizeFields(){
        if($("#printing_custom").is(":checked")){
            $("#custom_size_fields").slideDown(120);
        }else{
            $("#custom_size_fields").slideUp(120);
        }
        if($("#printing_pos").is(":checked")){
            $("#pos_size_fields").slideDown(120);
        }else{
            $("#pos_size_fields").slideUp(120);
        }
        if($("#printing_general").is(":checked")){
            $(".print-general-only").slideDown(120);
        }else{
            $(".print-general-only").slideUp(120);
        }
        if($("#printing_pos").is(":checked")){
            $(".print-pos-hide").slideUp(120);
        }else{
            $(".print-pos-hide").slideDown(120);
        }
    }

    function bindImagePreview(inputId, previewId){
        $("#" + inputId).on("change", function(){
            const file = this.files && this.files[0] ? this.files[0] : null;
            const preview = $("#" + previewId);

            if(!file || !preview.length){
                return;
            }

            const reader = new FileReader();

            reader.onload = function(event){
                preview.attr("src", event.target.result);
                preview.css("opacity", "1");
            };

            reader.readAsDataURL(file);
        });
    }

    $("input[name=\"printing_option\"]").on("change", toggleCustomSizeFields);
    toggleCustomSizeFields();
    bindImagePreview("company_seal_file", "company_seal_preview");
    bindImagePreview("paid_seal_file", "paid_seal_preview");
});
</script>
';

require_once '../includes/footer.php';
?>
