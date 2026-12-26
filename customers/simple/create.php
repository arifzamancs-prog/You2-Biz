<?php

require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/contact_unique_helper.php';
require_once '../includes/input_validation_helper.php';
require_once '../includes/contact_code_helper.php';
require_once '../includes/customer_helper.php';

$user_id = $_SESSION['user_id'];
ensure_contact_code_columns($conn);
ensure_customer_note_column($conn);
ensure_customer_company_columns($conn);
$customer_code = contact_code_suggest($conn, 'customer', $user_id);

$message = '';
$form = ['customer_name' => '', 'company_name' => '', 'phone' => '', 'tnt_no' => '', 'email' => '', 'address' => '', 'status' => 'active', 'customer_note' => ''];

if($_SERVER['REQUEST_METHOD']=='POST'){

    $customer_name = trim($_POST['customer_name']);
    $phone         = trim($_POST['phone']);
    $email         = trim($_POST['email']);
    $address       = trim($_POST['address']);
    $status        = ($_POST['status'] ?? '') === 'inactive' ? 'inactive' : 'active';
    $customer_code = trim((string)($_POST['customer_code'] ?? ''));
    $customer_note = customer_note_from_post();
    [$company_name, $tnt_no] = customer_company_from_post();
    $duplicate_message = '';

    $customer_name = normalize_person_name($customer_name);
    $phone = normalize_phone_input($phone);
    $email = normalize_email_input($email);
    // A failed save keeps what was typed.
    $form = compact('customer_name', 'company_name', 'phone', 'tnt_no', 'email', 'address', 'status', 'customer_note');

    if(($message = contact_code_error($conn, 'customer', $user_id, $customer_code)) !== ''){
    }elseif(($message = validate_person_name($customer_name, 'Customer name')) !== ''){
    }elseif(($message = validate_phone_input($phone, 'Phone')) !== ''){
    }elseif(($message = validate_email_input($email, 'Email')) !== ''){
    }elseif(
        contact_has_company_user_conflict($conn, 'phone', $phone, $user_id, $duplicate_message) ||
        contact_has_company_user_conflict($conn, 'email', $email, $user_id, $duplicate_message) ||
        contact_has_duplicate_in_table($conn, 'customers', 'Customer', 'phone', $phone, 0, $duplicate_message, $user_id) ||
        contact_has_duplicate_in_table($conn, 'customers', 'Customer', 'email', $email, 0, $duplicate_message, $user_id)
    ){
        $message = $duplicate_message;
    }else{

    $sql = "INSERT INTO customers
            (
                user_id,
                customer_code,
                customer_name,
                phone,
                email,
                address,
                customer_note,
                status,
                company_name,
                tnt_no
            )
            VALUES
            (
                ?,?,?,?,?,?,?,?,?,?
            )";

    $stmt = mysqli_prepare($conn,$sql);

    $customer_note_value = $customer_note !== '' ? $customer_note : null;
    // No phone is saved as NULL: the phone must be unique per company, and many customers have none.
    $phone_value = $phone !== '' ? $phone : null;
    $company_name_value = $company_name !== '' ? $company_name : null;
    $tnt_no_value = $tnt_no !== '' ? $tnt_no : null;

    mysqli_stmt_bind_param(
        $stmt,
        "isssssssss",
        $user_id,
        $customer_code,
        $customer_name,
        $phone_value,
        $email,
        $address,
        $customer_note_value,
        $status,
        $company_name_value,
        $tnt_no_value
    );

    if(mysqli_stmt_execute($stmt)){

        // "+ Add New Customer" on Create Invoice: the new customer goes straight into its list.
        if(($_POST['modal_return'] ?? '') === 'json'){
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => true, 'contact' => ['id' => (int)mysqli_insert_id($conn), 'name' => $customer_name, 'phone' => $phone, 'code' => $customer_code]]);
            exit;
        }

        header("Location: index.php");
        exit;

    }else{

        $message = "Failed To Save Customer";
    }
    }
}

// ?modal=1: only the form, opened in the Add popup on the list page (assets/js/modal_create.js).
$modal_form = isset($_GET['modal']);
if (!$modal_form) {
    require_once '../includes/header.php';
    require_once '../includes/navbar.php';
    require_once '../includes/sidebar.php';
}

?>

<style>
    /* Compact form: fits on one screen without scrolling. */
    .customer-form .form-group{margin-bottom:.6rem}
    .customer-form label{margin-bottom:.2rem}
</style>

<div class="card">

    <div class="card-header py-2">

        <h3 class="card-title">

            Add Customer

        </h3>

    </div>

    <div class="card-body py-3">

        <?php if($message){ ?>

            <div class="alert alert-danger py-2">

                <?= htmlspecialchars($message); ?>

            </div>

        <?php } ?>

        <form method="post" class="customer-form">

            <div class="row">

                <div class="col-md-2">
                    <?= contact_code_field_html('customer', $customer_code, contact_code_list($conn, 'customer', $user_id)); ?>
                </div>

                <div class="col-md-4">
                    <div class="form-group">
                        <label>Customer Name</label>
                        <input type="text" name="customer_name" class="form-control" minlength="2" pattern=".*[A-Za-z].*" value="<?= htmlspecialchars($form['customer_name']); ?>" required>
                    </div>
                </div>

                <div class="col-md-4">
                    <div class="form-group">
                        <label>Company Name <small class="text-muted">(Optional)</small></label>
                        <input type="text" name="company_name" class="form-control" maxlength="150" value="<?= htmlspecialchars((string)$form['company_name']); ?>">
                    </div>
                </div>

                <div class="col-md-2">
                    <div class="form-group">
                        <label>Status</label>
                        <select name="status" class="form-control">
                            <option value="active" <?= $form['status'] === 'active' ? 'selected' : ''; ?>>Active</option>
                            <option value="inactive" <?= $form['status'] === 'inactive' ? 'selected' : ''; ?>>Inactive</option>
                        </select>
                    </div>
                </div>

                <div class="col-md-3">
                    <div class="form-group">
                        <label>Phone</label>
                        <input type="text" name="phone" class="form-control" inputmode="numeric" value="<?= htmlspecialchars($form['phone']); ?>">
                    </div>
                </div>

                <div class="col-md-3">
                    <div class="form-group">
                        <label>T&amp;T No. <small class="text-muted">(Optional)</small></label>
                        <input type="text" name="tnt_no" class="form-control" maxlength="40" value="<?= htmlspecialchars((string)$form['tnt_no']); ?>">
                    </div>
                </div>

                <div class="col-md-6">
                    <div class="form-group">
                        <label>Email</label>
                        <input type="email" name="email" class="form-control" value="<?= htmlspecialchars($form['email']); ?>">
                    </div>
                </div>

                <div class="col-12">
                    <div class="form-group">
                        <label>Address</label>
                        <textarea name="address" class="form-control" rows="2"><?= htmlspecialchars($form['address']); ?></textarea>
                    </div>
                </div>

                <div class="col-12">
                    <?= customer_note_field_html($form['customer_note']); ?>
                </div>

            </div>

            <button
                type="submit"
                class="btn btn-primary">

                <i class="fas fa-save"></i>

                Save Customer

            </button>

            <a
                href="index.php"
                class="btn btn-secondary">

                Back

            </a>

        </form>

    </div>

</div>

<?php
if (!$modal_form) require_once '../includes/footer.php';
?>
