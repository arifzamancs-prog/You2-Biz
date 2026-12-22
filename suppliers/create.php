<?php

require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/product_category_helper.php';
require_once '../includes/supplier_helper.php';
require_once '../includes/project_package_helper.php';
require_once '../includes/contact_note_helper.php';

// Every company type, Restaurant & Cafe included, uses this form with a required, suggested ID.
ensure_supplier_code_column($conn);
ensure_contact_note_column($conn, 'suppliers', 'supplier_note');
$next_supplier_code = supplier_code_suggest($conn, (int)$_SESSION['user_id']);

// ?modal=1: only the form, loaded into the Add popup on the vendor list (suppliers/index.php).
$vendor_modal = isset($_GET['modal']);

if (!$vendor_modal) {
    require_once '../includes/header.php';
    require_once '../includes/navbar.php';
    require_once '../includes/sidebar.php';
}

?>

<style>
    /* Compact form: fits on one screen without scrolling. */
    .vendor-form .form-group{margin-bottom:.6rem}
    .vendor-form label{margin-bottom:.2rem}
</style>

<?php if (!$vendor_modal) { ?>
<div class="card">

    <div class="card-header py-2">

        <h3 class="card-title">

            Add <?= supplier_display_text('Supplier'); ?>

        </h3>

    </div>

<div class="card-body py-3">
<?php } ?>

        <?php if(isset($_SESSION['error'])){ ?>

            <div class="alert alert-danger py-2">
                <?= htmlspecialchars($_SESSION['error']); ?>
            </div>

            <?php unset($_SESSION['error']); ?>

        <?php } ?>

        <div id="vendor-save-message" aria-live="polite"></div>

        <form
            method="post"
            action="<?= $vendor_modal ? htmlspecialchars(app_path('suppliers/save.php')) : 'save.php'; ?>"
            id="vendor-create-form"
            class="vendor-form">

            <?php // The popup's form arrives after the page loaded, so it carries its own form token. ?>
            <?php if ($vendor_modal && function_exists('stock_csrf_token')) { ?><input type="hidden" name="stock_csrf" value="<?= htmlspecialchars(stock_csrf_token()); ?>"><?php } ?>

            <div class="row">

                <div class="col-md-3">
                    <?= supplier_code_field_html($next_supplier_code, supplier_code_list($conn, (int)$_SESSION['user_id'])); ?>
                </div>

                <div class="col-md-9">
                    <div class="form-group">
                        <label><?= supplier_display_text('Supplier'); ?> Name</label>
                        <input type="text" name="supplier_name" class="form-control" minlength="2" pattern=".*[A-Za-z].*" required>
                    </div>
                </div>

                <div class="col-md-6">
                    <div class="form-group">
                        <label>Phone</label>
                        <input type="text" name="phone" class="form-control" inputmode="numeric">
                    </div>
                </div>

                <div class="col-md-6">
                    <div class="form-group">
                        <label>Email</label>
                        <input type="email" name="email" class="form-control">
                    </div>
                </div>

                <div class="col-12">
                    <div class="form-group">
                        <label>Address</label>
                        <textarea name="address" class="form-control" rows="2"></textarea>
                    </div>
                </div>

                <div class="col-12">
                    <?= contact_note_field_html('supplier_note', '', supplier_display_text('Write a note about this supplier')); ?>
                </div>

            </div>

            <button
                type="submit"
                class="btn btn-primary">

                Save <?= supplier_display_text('Supplier'); ?>

            </button>

            <?php if ($vendor_modal) { ?>
            <button type="button" class="btn btn-secondary" data-dismiss="modal">Cancel</button>
            <?php } else { ?>
            <a href="index.php" class="btn btn-secondary">Back</a>
            <?php } ?>

        </form>

<?php if (!$vendor_modal) { ?>
    </div>

</div>

<?php
require_once '../includes/footer.php';
}
?>
<script>
(function(){
    const form = document.getElementById('vendor-create-form');
    const message = document.getElementById('vendor-save-message');
    if (!form || !message || !window.fetch || !window.FormData) return;

    form.addEventListener('submit', async function(event){
        event.preventDefault();
        const submit = form.querySelector('[type="submit"]');
        const original = submit.innerHTML;
        submit.disabled = true;
        submit.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Saving...';
        message.innerHTML = '';

        try {
            const response = await fetch(form.action, {
                method: 'POST',
                headers: {'X-Requested-With': 'XMLHttpRequest'},
                body: new FormData(form),
                credentials: 'same-origin'
            });
            const result = await response.json();
            message.innerHTML = '<div class="alert alert-' + (result.success ? 'success' : 'danger') + '"></div>';
            message.firstChild.textContent = result.message || 'Unable to save vendor.';
            if (result.success) {
                // In the popup on the vendor list: the list reloads with the new vendor. From Purchase
                // ("+ Add New Vendor"): the vendor is chosen there, nothing reloads.
                if (form.closest('.modal')) {
                    if (typeof window.onModalVendorCreated === 'function') {
                        const vendor = result.supplier || {};
                        window.setTimeout(function(){ if (window.jQuery) jQuery(form.closest('.modal')).modal('hide'); window.onModalVendorCreated(vendor); }, 500);
                        return;
                    }
                    window.setTimeout(function(){ window.location.reload(); }, 700);
                    return;
                }
                form.reset();
                // The Note switch goes back to off and hides its box.
                form.querySelectorAll('.contact-note-toggle').forEach(function(toggle){ toggle.dispatchEvent(new Event('change')); });
                // Offer the next free ID and block the one just used.
                const codeInput = document.getElementById('supplier_code');
                if (codeInput && result.next_supplier_code) {
                    if (window.supplierCodeExisting && result.supplier_code) window.supplierCodeExisting.push(result.supplier_code.toLowerCase());
                    codeInput.value = result.next_supplier_code;
                    const codeStatus = document.getElementById('supplier_code_status');
                    if (codeStatus) { codeStatus.className = 'form-text text-muted'; codeStatus.textContent = ''; }
                }
                form.querySelector('[name="supplier_code"], [name="supplier_name"]').focus();
            }
        } catch (error) {
            message.innerHTML = '<div class="alert alert-danger">Unable to save vendor. Please try again.</div>';
        } finally {
            submit.disabled = false;
            submit.innerHTML = original;
        }
    });
})();
</script>
