<?php

require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/invoice_charge_helper.php';
require_once '../includes/sale_by_model_helper.php';
require_once '../includes/custom_doc_no_helper.php';
require_once '../includes/sale_any_branch_helper.php';

require_admin_module_access();
ensure_invoice_charge_columns($conn);

$user_id = (int)$_SESSION['user_id'];

$message = '';
$message_type = '';

// Sale by Model (Inventory & Sales): Create Invoice / Vendor Purchase get a Model box left of Product.
$sale_by_model_available = product_purchase_details_enabled();
if(empty($_SESSION['sale_by_model_csrf'])) $_SESSION['sale_by_model_csrf'] = bin2hex(random_bytes(32));
if($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'sale_by_model' && $sale_by_model_available){
    if(hash_equals($_SESSION['sale_by_model_csrf'], (string)($_POST['csrf'] ?? '')) && sale_by_model_save($conn, $user_id, ($_POST['sale_by_model'] ?? '') === '1')){
        $_SESSION['sale_by_model_message'] = 'Sale by Model saved.';
    }else{
        $_SESSION['sale_by_model_message'] = 'Sale by Model could not be saved.';
    }
    header('Location: invoice_charges.php');
    exit;
}
$sale_by_model_message = $_SESSION['sale_by_model_message'] ?? '';
unset($_SESSION['sale_by_model_message']);
$sale_by_model_is_on = $sale_by_model_available && sale_by_model_saved($conn, $user_id);

// Use customized Bill No. as auto Invoice No. (also Quotation No. / Challan No.).
if($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'custom_doc_no'){
    if(hash_equals($_SESSION['sale_by_model_csrf'], (string)($_POST['csrf'] ?? '')) && custom_doc_no_save($conn, $user_id, ($_POST['custom_doc_no'] ?? '') === '1')){
        $_SESSION['custom_doc_no_message'] = 'Customized Bill No. setting saved.';
    }else{
        $_SESSION['custom_doc_no_message'] = 'Customized Bill No. setting could not be saved.';
    }
    header('Location: invoice_charges.php');
    exit;
}
$custom_doc_no_message = $_SESSION['custom_doc_no_message'] ?? '';
unset($_SESSION['custom_doc_no_message']);
$custom_doc_no_is_on = custom_doc_no_enabled($conn, $user_id);

// Sale with Any Branch (admin only, Multi Branch): a line's stock can come from any branch.
$sale_any_branch_available = is_admin_user() && company_multi_branch_enabled($conn, $user_id);
if($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'sale_any_branch' && $sale_any_branch_available){
    if(hash_equals($_SESSION['sale_by_model_csrf'], (string)($_POST['csrf'] ?? '')) && sale_any_branch_save($conn, $user_id, ($_POST['sale_any_branch'] ?? '') === '1')){
        $_SESSION['sale_any_branch_message'] = 'Sale with Any Branch saved.';
    }else{
        $_SESSION['sale_any_branch_message'] = 'Sale with Any Branch could not be saved.';
    }
    header('Location: invoice_charges.php');
    exit;
}
$sale_any_branch_message = $_SESSION['sale_any_branch_message'] ?? '';
unset($_SESSION['sale_any_branch_message']);
$sale_any_branch_is_on = $sale_any_branch_available && sale_any_branch_saved($conn, $user_id);

if($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'ajax_action'){
    header('Content-Type: application/json');
    $charge_id = (int)($_POST['charge_id'] ?? 0);
    $ajax_action = $_POST['charge_action'] ?? '';

    $charge_stmt = mysqli_prepare($conn, "SELECT * FROM invoice_charge_types WHERE id=? AND user_id=? LIMIT 1");
    mysqli_stmt_bind_param($charge_stmt, 'ii', $charge_id, $user_id);
    mysqli_stmt_execute($charge_stmt);
    $charge = mysqli_fetch_assoc(mysqli_stmt_get_result($charge_stmt));

    if(!$charge){
        http_response_code(404);
        echo json_encode(['success' => false, 'message' => 'Charge not found.']);
        exit;
    }

    if($ajax_action === 'edit'){
        echo json_encode(['success' => true, 'charge' => $charge]);
        exit;
    }

    if($ajax_action === 'delete'){
        if(!can_delete_company_records()){
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'Only the company administrator can delete invoice charges.']);
            exit;
        }
        $used_stmt = mysqli_prepare($conn, "SELECT (SELECT COUNT(*) FROM invoice_charges WHERE charge_type_id=?) + (SELECT COUNT(*) FROM booking_invoice_charges WHERE charge_type_id=?) AS total");
        mysqli_stmt_bind_param($used_stmt, 'ii', $charge_id, $charge_id);
        mysqli_stmt_execute($used_stmt);
        $used = (int)(mysqli_fetch_assoc(mysqli_stmt_get_result($used_stmt))['total'] ?? 0);
        if($used > 0){
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'This charge is already used.']);
            exit;
        }
        $stmt = mysqli_prepare($conn, "DELETE FROM invoice_charge_types WHERE id=? AND user_id=?");
        mysqli_stmt_bind_param($stmt, 'ii', $charge_id, $user_id);
        mysqli_stmt_execute($stmt);
        echo json_encode(['success' => true, 'deleted' => true]);
        exit;
    }

    if(in_array($ajax_action, ['show', 'hide'], true)){
        $value = $ajax_action === 'show' ? 1 : 0;
        $stmt = mysqli_prepare($conn, "UPDATE invoice_charge_types SET show_on_invoice=? WHERE id=? AND user_id=?");
        mysqli_stmt_bind_param($stmt, 'iii', $value, $charge_id, $user_id);
        mysqli_stmt_execute($stmt);
    }elseif(in_array($ajax_action, ['active', 'inactive'], true)){
        $value = $ajax_action;
        $stmt = mysqli_prepare($conn, "UPDATE invoice_charge_types SET status=? WHERE id=? AND user_id=?");
        mysqli_stmt_bind_param($stmt, 'sii', $value, $charge_id, $user_id);
        mysqli_stmt_execute($stmt);
    }else{
        http_response_code(422);
        echo json_encode(['success' => false, 'message' => 'Invalid action.']);
        exit;
    }

    $updated_stmt = mysqli_prepare($conn, "SELECT * FROM invoice_charge_types WHERE id=? AND user_id=? LIMIT 1");
    mysqli_stmt_bind_param($updated_stmt, 'ii', $charge_id, $user_id);
    mysqli_stmt_execute($updated_stmt);
    $updated_charge = mysqli_fetch_assoc(mysqli_stmt_get_result($updated_stmt));

    echo json_encode(['success' => true, 'action' => $ajax_action, 'charge' => $updated_charge]);
    exit;
}

if($_SERVER['REQUEST_METHOD'] === 'POST'){
    $charge_id = (int)($_POST['charge_id'] ?? 0);
    $charge_name = trim($_POST['charge_name'] ?? '');
    $charge_type = normalize_charge_type($_POST['charge_type'] ?? 'add');
    $charge_value_type = normalize_charge_value_type($_POST['charge_value_type'] ?? 'fixed');
    $default_value = (float)($_POST['default_value'] ?? 0);
    $apply_on = normalize_charge_apply_on($_POST['apply_on'] ?? 'invoice');

    if($charge_name === ''){
        $message = 'Charge name is required.';
        $message_type = 'danger';
    }elseif($charge_value_type === 'percent' && ($default_value < 0 || $default_value > 100)){
        $message = 'Percentage value must be between 0 and 100.';
        $message_type = 'danger';
    }elseif(!is_finite($default_value) || $default_value < 0){
        $message = 'Default value cannot be negative.';
        $message_type = 'danger';
    }else{
        // A fixed invoice-total charge is typed on each invoice; a fixed product charge keeps a default per unit.
        if($charge_value_type !== 'percent' && $apply_on !== 'product'){
            $default_value = 0;
        }

        $check_sql = "SELECT id
                      FROM invoice_charge_types
                      WHERE user_id=?
                      AND charge_name=?
                      AND id<>?
                      LIMIT 1";

        $check_stmt = mysqli_prepare($conn, $check_sql);
        mysqli_stmt_bind_param($check_stmt, "isi", $user_id, $charge_name, $charge_id);
        mysqli_stmt_execute($check_stmt);
        $check_result = mysqli_stmt_get_result($check_stmt);

        if(mysqli_num_rows($check_result) > 0){
            $message = 'Charge name already exists.';
            $message_type = 'danger';
        }elseif($charge_id > 0){
            $update_sql = "UPDATE invoice_charge_types
                           SET charge_name=?,
                               charge_type=?,
                               charge_value_type=?,
                               default_value=?,
                               apply_on=?
                           WHERE id=?
                           AND user_id=?";

            $update_stmt = mysqli_prepare($conn, $update_sql);
            mysqli_stmt_bind_param(
                $update_stmt,
                "sssdsii",
                $charge_name,
                $charge_type,
                $charge_value_type,
                $default_value,
                $apply_on,
                $charge_id,
                $user_id
            );

            if(mysqli_stmt_execute($update_stmt)){
                $message = 'Invoice charge updated.';
                $message_type = 'success';
            }else{
                $message = 'Invoice charge could not be updated.';
                $message_type = 'danger';
            }
        }else{
            $insert_sql = "INSERT INTO invoice_charge_types
                           (
                               user_id,
                               charge_name,
                               charge_type,
                               charge_value_type,
                               default_value,
                               apply_on,
                               show_on_invoice,
                               status
                           )
                           VALUES
                           (
                               ?,
                               ?,
                               ?,
                               ?,
                               ?,
                               ?,
                               1,
                               'active'
                           )";

            $insert_stmt = mysqli_prepare($conn, $insert_sql);
            mysqli_stmt_bind_param(
                $insert_stmt,
                "isssds",
                $user_id,
                $charge_name,
                $charge_type,
                $charge_value_type,
                $default_value,
                $apply_on
            );

            if(mysqli_stmt_execute($insert_stmt)){
                $message = 'Invoice charge added.';
                $message_type = 'success';
            }else{
                $message = 'Invoice charge could not be added.';
                $message_type = 'danger';
            }
        }
    }
}

if(isset($_GET['id'], $_GET['action'])){
    $charge_id = (int)$_GET['id'];
    $action = $_GET['action'];

    if($action === 'show' || $action === 'hide'){
        $show_on_invoice = $action === 'show' ? 1 : 0;

        $stmt = mysqli_prepare(
            $conn,
            "UPDATE invoice_charge_types
             SET show_on_invoice=?
             WHERE id=?
             AND user_id=?"
        );

        mysqli_stmt_bind_param($stmt, "iii", $show_on_invoice, $charge_id, $user_id);
        mysqli_stmt_execute($stmt);
    }

    if($action === 'active' || $action === 'inactive'){
        $status = $action === 'active' ? 'active' : 'inactive';

        $stmt = mysqli_prepare(
            $conn,
            "UPDATE invoice_charge_types
             SET status=?
             WHERE id=?
             AND user_id=?"
        );

        mysqli_stmt_bind_param($stmt, "sii", $status, $charge_id, $user_id);
        mysqli_stmt_execute($stmt);
    }

    if($action === 'delete'){
        if(!can_delete_company_records()){
            $message = 'Only the company administrator can delete invoice charges.';
            $message_type = 'danger';
        } else {
        $used_stmt = mysqli_prepare(
            $conn,
            "SELECT (SELECT COUNT(*) FROM invoice_charges WHERE charge_type_id=?) + (SELECT COUNT(*) FROM booking_invoice_charges WHERE charge_type_id=?) AS total"
        );
        mysqli_stmt_bind_param($used_stmt, 'ii', $charge_id, $charge_id);
        mysqli_stmt_execute($used_stmt);
        $used_row = mysqli_fetch_assoc(mysqli_stmt_get_result($used_stmt));

        if((int)($used_row['total'] ?? 0) === 0){
            $delete_stmt = mysqli_prepare(
                $conn,
                "DELETE FROM invoice_charge_types
                 WHERE id=?
                 AND user_id=?"
            );
            mysqli_stmt_bind_param($delete_stmt, 'ii', $charge_id, $user_id);
            mysqli_stmt_execute($delete_stmt);
        }
        }
    }

    if (strtolower($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'xmlhttprequest') {
        header('Content-Type: application/json');
        $success = $message_type !== 'danger';
        echo json_encode([
            'success' => $success,
            'message' => $message !== '' ? $message : ($success ? 'Action completed successfully.' : 'Action could not be completed.')
        ]);
        exit;
    }

    header("Location: invoice_charges.php");
    exit;
}

$edit_charge = null;

if(isset($_GET['edit'])){
    $edit_id = (int)$_GET['edit'];

    $edit_stmt = mysqli_prepare(
        $conn,
        "SELECT *
         FROM invoice_charge_types
         WHERE id=?
         AND user_id=?
         LIMIT 1"
    );

    mysqli_stmt_bind_param($edit_stmt, "ii", $edit_id, $user_id);
    mysqli_stmt_execute($edit_stmt);
    $edit_result = mysqli_stmt_get_result($edit_stmt);
    $edit_charge = $edit_result ? mysqli_fetch_assoc($edit_result) : null;
}

$charges_sql = "SELECT
                    ict.*,
                    (
                        SELECT COUNT(*) FROM invoice_charges ic WHERE ic.charge_type_id=ict.id
                    ) + (
                        SELECT COUNT(*) FROM booking_invoice_charges bic WHERE bic.charge_type_id=ict.id
                    ) AS used_count
                FROM invoice_charge_types ict
                WHERE ict.user_id=?
                ORDER BY ict.show_on_invoice DESC, ict.status ASC, ict.id DESC";

$charges_stmt = mysqli_prepare($conn, $charges_sql);
mysqli_stmt_bind_param($charges_stmt, "i", $user_id);
mysqli_stmt_execute($charges_stmt);
$charges = mysqli_stmt_get_result($charges_stmt);

$form_charge_type = normalize_charge_type($_POST['charge_type'] ?? ($edit_charge['charge_type'] ?? 'add'));
$form_charge_value_type = normalize_charge_value_type($_POST['charge_value_type'] ?? ($edit_charge['charge_value_type'] ?? 'fixed'));
$form_apply_on = normalize_charge_apply_on($_POST['apply_on'] ?? ($edit_charge['apply_on'] ?? 'invoice'));
$form_show_default = $form_charge_value_type === 'percent' || $form_apply_on === 'product';

require_once '../includes/header.php';
require_once '../includes/navbar.php';
require_once '../includes/sidebar.php';

?>

<div class="row">
    <?php if($sale_by_model_available){ ?>
    <div class="col-12">
        <div class="card">
            <div class="card-body py-2">
                <?php if($sale_by_model_message !== ''){ ?><div class="alert alert-<?= strpos($sale_by_model_message, 'not') === false ? 'success' : 'danger'; ?> py-2"><?= htmlspecialchars($sale_by_model_message); ?></div><?php } ?>
                <form method="post" class="d-flex flex-wrap align-items-center" style="gap:14px">
                    <input type="hidden" name="action" value="sale_by_model">
                    <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['sale_by_model_csrf']); ?>">
                    <strong>Sale by Model</strong>
                    <div class="custom-control custom-radio custom-control-inline mr-0">
                        <input type="radio" class="custom-control-input" id="sbm_on" name="sale_by_model" value="1" <?= $sale_by_model_is_on ? 'checked' : ''; ?>>
                        <label class="custom-control-label" for="sbm_on">Active</label>
                    </div>
                    <div class="custom-control custom-radio custom-control-inline">
                        <input type="radio" class="custom-control-input" id="sbm_off" name="sale_by_model" value="0" <?= $sale_by_model_is_on ? '' : 'checked'; ?>>
                        <label class="custom-control-label" for="sbm_off">Inactive</label>
                    </div>
                    <button type="submit" class="btn btn-primary btn-sm"><i class="fas fa-save mr-1"></i>Save</button>
                    <small class="text-muted">Active: Create Invoice and Vendor Purchase get a Model box left of Product; pick a model and only its products are listed (Model is written in the product's Purchase Details).</small>
                </form>
            </div>
        </div>
    </div>
    <?php } ?>
    <div class="col-12">
        <div class="card">
            <div class="card-body py-2">
                <?php if($custom_doc_no_message !== ''){ ?><div class="alert alert-<?= strpos($custom_doc_no_message, 'not') === false ? 'success' : 'danger'; ?> py-2"><?= htmlspecialchars($custom_doc_no_message); ?></div><?php } ?>
                <form method="post" class="d-flex flex-wrap align-items-center" style="gap:14px">
                    <input type="hidden" name="action" value="custom_doc_no">
                    <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['sale_by_model_csrf']); ?>">
                    <strong>Use customized Bill No. as auto Invoice No.</strong>
                    <div class="custom-control custom-radio custom-control-inline mr-0">
                        <input type="radio" class="custom-control-input" id="cdn_on" name="custom_doc_no" value="1" <?= $custom_doc_no_is_on ? 'checked' : ''; ?>>
                        <label class="custom-control-label" for="cdn_on">Active</label>
                    </div>
                    <div class="custom-control custom-radio custom-control-inline">
                        <input type="radio" class="custom-control-input" id="cdn_off" name="custom_doc_no" value="0" <?= $custom_doc_no_is_on ? '' : 'checked'; ?>>
                        <label class="custom-control-label" for="cdn_off">Inactive</label>
                    </div>
                    <button type="submit" class="btn btn-primary btn-sm"><i class="fas fa-save mr-1"></i>Save</button>
                    <small class="text-muted">Active: Create Invoice gets a Bill No. box (Quotation / Challan get Quotation No. / Challan No.); a number written there is used instead of the auto number, and its barcode is printed. Empty: auto number.</small>
                </form>
            </div>
        </div>
    </div>
    <?php if($sale_any_branch_available){ ?>
    <div class="col-12">
        <div class="card">
            <div class="card-body py-2">
                <?php if($sale_any_branch_message !== ''){ ?><div class="alert alert-<?= strpos($sale_any_branch_message, 'not') === false ? 'success' : 'danger'; ?> py-2"><?= htmlspecialchars($sale_any_branch_message); ?></div><?php } ?>
                <form method="post" class="d-flex flex-wrap align-items-center" style="gap:14px">
                    <input type="hidden" name="action" value="sale_any_branch">
                    <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['sale_by_model_csrf']); ?>">
                    <strong>Sale with Any Branch</strong>
                    <div class="custom-control custom-radio custom-control-inline mr-0">
                        <input type="radio" class="custom-control-input" id="sab_on" name="sale_any_branch" value="1" <?= $sale_any_branch_is_on ? 'checked' : ''; ?>>
                        <label class="custom-control-label" for="sab_on">Active</label>
                    </div>
                    <div class="custom-control custom-radio custom-control-inline">
                        <input type="radio" class="custom-control-input" id="sab_off" name="sale_any_branch" value="0" <?= $sale_any_branch_is_on ? '' : 'checked'; ?>>
                        <label class="custom-control-label" for="sab_off">Inactive</label>
                    </div>
                    <button type="submit" class="btn btn-primary btn-sm"><i class="fas fa-save mr-1"></i>Save</button>
                    <small class="text-muted">Admin only. Active: after picking a product on Create / Edit Invoice, the branches that have it are shown with their stock; each line can be sold from any branch. Stock from another branch is moved to the invoice's branch with a Product Send record (sent back with a new record when the invoice is edited or deleted).</small>
                </form>
            </div>
        </div>
    </div>
    <?php } ?>
    <?php // The list, with the Add / Edit Invoice Charge boxes (small) between "Show entries" and Search. ?>
    <div class="col-12">
        <div class="card">
            <div class="card-header">
                <h3 class="card-title">Invoice Charges</h3>
            </div>

            <div class="card-body">
                <?php if($message){ ?>
                    <div class="alert alert-<?= htmlspecialchars($message_type); ?>">
                        <?= htmlspecialchars($message); ?>
                    </div>
                <?php } ?>

                <style>
                    #invoice-charge-form{display:flex;flex-wrap:wrap;align-items:center;justify-content:center;gap:6px}
                    #invoice-charge-form .form-control,#invoice-charge-form .input-group{width:auto}
                    #invoice-charge-form #charge_name{width:170px}
                    #invoice-charge-form select.form-control{width:118px}
                    #invoice-charge-form #charge-default-value-group .form-control{width:90px}
                    #example1_wrapper .ic-form-col{flex:1 1 0;min-width:0;padding-bottom:.5rem}
                    #example1_wrapper .ic-side-col{flex:0 0 auto;max-width:none;width:auto}
                </style>
                <form method="post" action="invoice_charges.php" id="invoice-charge-form" class="mb-2">
                    <input
                        id="charge_id"
                        type="hidden"
                        name="charge_id"
                        value="<?= (int)($edit_charge['id'] ?? 0); ?>">
                    <span class="sr-only" id="invoice-charge-form-title"><?= $edit_charge ? 'Edit Invoice Charge' : 'Add Invoice Charge'; ?></span>
                    <label for="charge_name" class="sr-only">Charge Name</label>
                    <input
                        id="charge_name"
                        type="text"
                        name="charge_name"
                        class="form-control form-control-sm"
                        value="<?= htmlspecialchars($edit_charge['charge_name'] ?? ''); ?>"
                        placeholder="Charge Name (Discount / VAT)"
                        title="Charge Name"
                        required>
                    <label for="charge_type" class="sr-only">Effect</label>
                    <select id="charge_type" name="charge_type" class="form-control form-control-sm" title="Effect">
                        <option value="add" <?= ($form_charge_type === 'add') ? 'selected' : ''; ?>>Add (+)</option>
                        <option value="less" <?= ($form_charge_type === 'less') ? 'selected' : ''; ?>>Less (-)</option>
                    </select>
                    <label for="charge_value_type" class="sr-only">Value Type</label>
                    <select id="charge_value_type" name="charge_value_type" class="form-control form-control-sm" title="Value Type">
                        <option value="fixed" <?= ($form_charge_value_type === 'fixed') ? 'selected' : ''; ?>>Fixed Amount</option>
                        <option value="percent" <?= ($form_charge_value_type === 'percent') ? 'selected' : ''; ?>>Percentage (%)</option>
                    </select>
                    <label for="charge_apply_on" class="sr-only">Apply On</label>
                    <select id="charge_apply_on" name="apply_on" class="form-control form-control-sm" title="Apply On. Each Product: a column between Price and Qty, added to / less from every product's unit price.">
                        <option value="invoice" <?= $form_apply_on === 'invoice' ? 'selected' : ''; ?>>Invoice Total</option>
                        <option value="product" <?= $form_apply_on === 'product' ? 'selected' : ''; ?>>Each Product</option>
                    </select>
                    <div class="<?= $form_show_default ? '' : 'd-none'; ?>" id="charge-default-value-group">
                        <label for="charge_default_value" class="sr-only" id="charge-default-value-label"><?= $form_charge_value_type === 'percent' ? 'Percentage Value' : 'Default Amount (per unit)'; ?></label>
                        <div class="input-group input-group-sm">
                            <input
                                id="charge_default_value"
                                type="number"
                                name="default_value"
                                class="form-control"
                                min="0"
                                <?= $form_charge_value_type === 'percent' ? 'max="100"' : ''; ?>
                                step="0.01"
                                value="<?= htmlspecialchars((string)($_POST['default_value'] ?? ($edit_charge['default_value'] ?? ''))); ?>"
                                placeholder="Value"
                                title="<?= $form_charge_value_type === 'percent' ? 'Percentage Value' : 'Default Amount (per unit)'; ?>">
                            <div class="input-group-append <?= $form_charge_value_type === 'percent' ? '' : 'd-none'; ?>" id="charge-default-value-suffix">
                                <span class="input-group-text">%</span>
                            </div>
                        </div>
                    </div>
                    <button type="submit" class="btn btn-primary btn-sm" id="invoice-charge-submit">
                        <i class="fas fa-save"></i>
                        <?= $edit_charge ? 'Update Charge' : 'Add Charge'; ?>
                    </button>
                    <a href="invoice_charges.php" class="btn btn-secondary btn-sm <?= $edit_charge ? '' : 'd-none'; ?>" id="invoice-charge-cancel">
                        Cancel
                    </a>
                </form>
                <table id="example1" class="table table-bordered table-striped">
                    <thead>
                    <tr>
                        <th>Name</th>
                        <th>Effect</th>
                        <th>Value</th>
                        <th>Invoice</th>
                        <th>Status</th>
                        <th>Used</th>
                        <th>Action</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php while($charge = mysqli_fetch_assoc($charges)){ ?>
                        <tr data-charge-id="<?= (int)$charge['id']; ?>">
                            <td><?= htmlspecialchars($charge['charge_name']); ?></td>
                            <td>
                                <?= $charge['charge_type'] === 'less' ? 'Less (-)' : 'Add (+)'; ?>
                            </td>
                            <td>
                                <?php if(($charge['charge_value_type'] ?? 'fixed') === 'percent'){ ?>
                                    Percentage (<?= number_format((float)($charge['default_value'] ?? 0), 2); ?>%)
                                <?php }elseif(($charge['apply_on'] ?? 'invoice') === 'product'){ ?>
                                    Fixed Amount (<?= number_format((float)($charge['default_value'] ?? 0), 2); ?>)
                                <?php }else{ ?>
                                    Fixed Amount
                                <?php } ?>
                                <br>
                                <span class="badge <?= ($charge['apply_on'] ?? 'invoice') === 'product' ? 'badge-primary' : 'badge-light'; ?>">
                                    <?= ($charge['apply_on'] ?? 'invoice') === 'product' ? 'Each Product' : 'Invoice Total'; ?>
                                </span>
                            </td>
                            <td>
                                <?php if((int)($charge['show_on_invoice'] ?? 0) === 1){ ?>
                                    <span class="badge badge-success invoice-visibility-badge">Shown</span>
                                <?php }else{ ?>
                                    <span class="badge badge-secondary invoice-visibility-badge">Hidden</span>
                                <?php } ?>
                            </td>
                            <td>
                                <?php if($charge['status'] === 'active'){ ?>
                                    <span class="badge badge-success invoice-status-badge">Active</span>
                                <?php }else{ ?>
                                    <span class="badge badge-danger invoice-status-badge">Inactive</span>
                                <?php } ?>
                            </td>
                            <td>
                                <?= (int)($charge['used_count'] ?? 0); ?>
                            </td>
                            <td>
                                <button type="button" class="btn btn-sm btn-info invoice-charge-action" data-charge-id="<?= (int)$charge['id']; ?>" data-charge-action="edit" title="Edit">
                                    <i class="fas fa-edit"></i>
                                </button>

                                <?php if((int)($charge['show_on_invoice'] ?? 0) === 1){ ?>
                                    <button type="button" class="btn btn-sm btn-warning invoice-charge-action invoice-visibility-action" data-charge-id="<?= (int)$charge['id']; ?>" data-charge-action="hide" title="Hide"><i class="fas fa-eye-slash"></i></button>
                                <?php }else{ ?>
                                    <button type="button" class="btn btn-sm btn-success invoice-charge-action invoice-visibility-action" data-charge-id="<?= (int)$charge['id']; ?>" data-charge-action="show" title="Show"><i class="fas fa-eye"></i></button>
                                <?php } ?>

                                <?php if($charge['status'] === 'active'){ ?>
                                    <button type="button" class="btn btn-sm btn-danger invoice-charge-action invoice-status-action" data-charge-id="<?= (int)$charge['id']; ?>" data-charge-action="inactive" title="Make Inactive"><i class="fas fa-toggle-off"></i></button>
                                <?php }else{ ?>
                                    <button type="button" class="btn btn-sm btn-info invoice-charge-action invoice-status-action" data-charge-id="<?= (int)$charge['id']; ?>" data-charge-action="active" title="Make Active"><i class="fas fa-toggle-on"></i></button>
                                <?php } ?>

                                <?php if(can_delete_company_records() && (int)($charge['used_count'] ?? 0) === 0){ ?>
                                    <button type="button" class="btn btn-sm btn-danger invoice-charge-action" data-charge-id="<?= (int)$charge['id']; ?>" data-charge-action="delete" title="Delete"><i class="fas fa-trash"></i></button>
                                <?php }else{ ?>
                                    <button class="btn btn-sm btn-secondary" disabled title="This charge is already used"><i class="fas fa-trash"></i></button>
                                <?php } ?>

                            </td>
                        </tr>
                    <?php } ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<script>
function resetInvoiceChargeForm() {
    document.getElementById('charge_id').value = '0';
    document.getElementById('charge_name').value = '';
    document.getElementById('charge_type').value = 'add';
    document.getElementById('charge_value_type').value = 'fixed';
    document.getElementById('charge_apply_on').value = 'invoice';
    document.getElementById('charge_default_value').value = '';
    toggleChargeDefaultValue();
    document.getElementById('invoice-charge-form-title').textContent = 'Add Invoice Charge';
    document.getElementById('invoice-charge-submit').innerHTML = '<i class="fas fa-save"></i> Add Charge';
    document.getElementById('invoice-charge-cancel').classList.add('d-none');
    window.history.replaceState(null, '', 'invoice_charges.php');
}

function toggleChargeDefaultValue() {
    const isPercentage = document.getElementById('charge_value_type').value === 'percent';
    const isProduct = document.getElementById('charge_apply_on').value === 'product';
    const input = document.getElementById('charge_default_value');
    document.getElementById('charge-default-value-group').classList.toggle('d-none', !isPercentage && !isProduct);
    document.getElementById('charge-default-value-label').textContent = isPercentage ? 'Percentage Value' : 'Default Amount (per unit)';
    input.title = isPercentage ? 'Percentage Value' : 'Default Amount (per unit)';
    document.getElementById('charge-default-value-suffix').classList.toggle('d-none', !isPercentage);
    if (isPercentage) input.setAttribute('max', '100'); else input.removeAttribute('max');
}

// The Add / Edit boxes sit in the list's top row, between "Show entries" and Search.
function placeInvoiceChargeForm() {
    const form = document.getElementById('invoice-charge-form');
    const wrapper = document.getElementById('example1_wrapper');
    const length = wrapper && wrapper.querySelector('.dataTables_length');
    const filter = wrapper && wrapper.querySelector('.dataTables_filter');
    if (!form || !length || !filter || form.closest('#example1_wrapper')) return;
    const lengthCol = length.parentElement;
    const filterCol = filter.parentElement;
    const formCol = document.createElement('div');
    formCol.className = 'col-12 col-md ic-form-col';
    form.classList.remove('mb-2');
    formCol.appendChild(form);
    lengthCol.className = 'col-sm-12 col-md ic-side-col';
    filterCol.className = 'col-sm-12 col-md ic-side-col';
    lengthCol.after(formCol);
}
// jQuery loads in the footer, after this script: hook the list's start once the page is read.
document.addEventListener('DOMContentLoaded', function() {
    if (window.jQuery) jQuery(document).on('init.dt', function(event, settings) { if (settings.nTable && settings.nTable.id === 'example1') placeInvoiceChargeForm(); });
    placeInvoiceChargeForm();
});
window.addEventListener('load', placeInvoiceChargeForm);

document.getElementById('charge_value_type').addEventListener('change', toggleChargeDefaultValue);
document.getElementById('charge_apply_on').addEventListener('change', toggleChargeDefaultValue);

document.addEventListener('ajax-page-action-complete', function(event) {
    const detail = event.detail;
    if (!detail || detail.source.id !== 'invoice-charge-form') return;
    const source = new DOMParser().parseFromString(detail.result.html || '', 'text/html');
    const updated = source.querySelector('#example1 tbody');
    if (!updated) {
        window.showAjaxActionMessage('Charge saved, but the list could not be refreshed. Please reload the page.', false);
        return;
    }
    const rows = Array.from(updated.children, row => row.cloneNode(true));
    if (window.jQuery && jQuery.fn.DataTable && jQuery.fn.DataTable.isDataTable('#example1')) {
        const table = jQuery('#example1').DataTable();
        table.clear();
        rows.forEach(row => table.row.add(row));
        table.draw(false);
    } else {
        document.querySelector('#example1 tbody').replaceChildren(...rows);
    }
    resetInvoiceChargeForm();
});

document.getElementById('invoice-charge-cancel').addEventListener('click', function(event) {
    event.preventDefault();
    resetInvoiceChargeForm();
});

document.addEventListener('click', async function(event) {
    const button = event.target.closest('.invoice-charge-action');
    if (!button || button.disabled) {
        return;
    }

    const action = button.dataset.chargeAction;
    const chargeId = button.dataset.chargeId;

    if (action === 'delete' && !window.confirm('Delete this invoice charge?')) {
        return;
    }

    button.disabled = true;

    try {
        const response = await fetch('invoice_charges.php', {
            method: 'POST',
            headers: {'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8'},
            body: new URLSearchParams({
                action: 'ajax_action',
                charge_id: chargeId,
                charge_action: action
            })
        });
        const data = await response.json();

        if (!response.ok || !data.success) {
            throw new Error(data.message || 'Action could not be completed.');
        }

        const row = button.closest('tr');

        if (action === 'edit') {
            const charge = data.charge;
            document.getElementById('charge_id').value = charge.id;
            document.getElementById('charge_name').value = charge.charge_name;
            document.getElementById('charge_type').value = charge.charge_type;
            document.getElementById('charge_value_type').value = charge.charge_value_type || 'fixed';
            document.getElementById('charge_apply_on').value = charge.apply_on === 'product' ? 'product' : 'invoice';
            document.getElementById('charge_default_value').value = charge.default_value || '';
            toggleChargeDefaultValue();
            document.getElementById('invoice-charge-form-title').textContent = 'Edit Invoice Charge';
            document.getElementById('invoice-charge-submit').innerHTML = '<i class="fas fa-save"></i> Update Charge';
            document.getElementById('invoice-charge-cancel').classList.remove('d-none');
            document.getElementById('charge_name').focus();
            return;
        }

        if (action === 'delete') {
            if (String(document.getElementById('charge_id').value) === String(chargeId)) resetInvoiceChargeForm();
            if (window.jQuery && jQuery.fn.DataTable && jQuery.fn.DataTable.isDataTable('#example1')) {
                jQuery('#example1').DataTable().row(row).remove().draw(false);
            } else {
                row.remove();
            }
            if (window.showAjaxActionMessage) window.showAjaxActionMessage(data.message || 'Invoice charge deleted successfully.', true);
            return;
        }

        const charge = data.charge;
        if (action === 'show' || action === 'hide') {
            const shown = Number(charge.show_on_invoice) === 1;
            const badge = row.querySelector('.invoice-visibility-badge');
            badge.textContent = shown ? 'Shown' : 'Hidden';
            badge.className = 'badge invoice-visibility-badge ' + (shown ? 'badge-success' : 'badge-secondary');
            button.dataset.chargeAction = shown ? 'hide' : 'show';
            button.title = shown ? 'Hide' : 'Show';
            button.className = 'btn btn-sm invoice-charge-action invoice-visibility-action ' + (shown ? 'btn-warning' : 'btn-success');
            button.innerHTML = shown ? '<i class="fas fa-eye-slash"></i>' : '<i class="fas fa-eye"></i>';
            if (window.showAjaxActionMessage) window.showAjaxActionMessage(data.message || (shown ? 'Invoice charge is now shown on invoices.' : 'Invoice charge is now hidden from invoices.'), true);
        }

        if (action === 'active' || action === 'inactive') {
            const active = charge.status === 'active';
            const badge = row.querySelector('.invoice-status-badge');
            badge.textContent = active ? 'Active' : 'Inactive';
            badge.className = 'badge invoice-status-badge ' + (active ? 'badge-success' : 'badge-danger');
            button.dataset.chargeAction = active ? 'inactive' : 'active';
            button.title = active ? 'Make Inactive' : 'Make Active';
            button.className = 'btn btn-sm invoice-charge-action invoice-status-action ' + (active ? 'btn-danger' : 'btn-info');
            button.innerHTML = active ? '<i class="fas fa-toggle-off"></i>' : '<i class="fas fa-toggle-on"></i>';
            if (window.showAjaxActionMessage) window.showAjaxActionMessage(data.message || (active ? 'Invoice charge activated.' : 'Invoice charge deactivated.'), true);
        }
        if (window.jQuery && jQuery.fn.DataTable && jQuery.fn.DataTable.isDataTable('#example1')) {
            jQuery('#example1').DataTable().row(row).invalidate('dom').draw(false);
        }
    } catch (error) {
        if (window.showAjaxActionMessage) {
            window.showAjaxActionMessage(error.message || 'Action could not be completed.', false);
        } else {
            window.alert(error.message || 'Action could not be completed.');
        }
    } finally {
        button.disabled = false;
    }
});
</script>

<?php
$page_script = '<script src="../assets/js/ajax_page_actions.js?v=' . filemtime(__DIR__ . '/../assets/js/ajax_page_actions.js') . '"></script>';
require_once '../includes/footer.php';
?>
