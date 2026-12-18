<?php
/*
 * Super Admin > Company Switch, in one place:
 *  - Super Admin's own switch list: these companies open from the top of the Super Admin's
 *    sidebar with one click (no password), and "Super Admin" in their menu comes back.
 *  - Mother & child companies: the mother company's admin opens its child companies the same way.
 * The rules (one level, one mother per child…) are in includes/company_group_helper.php.
 */
require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/company_settings_helper.php';
require_once '../includes/company_group_helper.php';

require_super_admin_user();
company_group_super_admin_ensure($conn);

if (empty($_SESSION['sa_company_switch_csrf'])) {
    $_SESSION['sa_company_switch_csrf'] = bin2hex(random_bytes(32));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $flash = function ($text, $ok) {
        $_SESSION['sa_company_switch_flash'] = ['ok' => $ok, 'text' => $text];
        header('Location: company_switch.php');
        exit;
    };
    if (!hash_equals($_SESSION['sa_company_switch_csrf'], (string)($_POST['csrf'] ?? ''))) {
        $flash('Please try again.', false);
    }
    $action = (string)($_POST['action'] ?? '');
    if ($action === 'sa_add' || $action === 'sa_remove') {
        $company = company_group_company($conn, (int)($_POST['company_id'] ?? 0));
        if (!$company) $flash('Choose a company.', false);
        company_group_super_admin_set($conn, (int)$company['id'], $action === 'sa_add')
            ? $flash($company['name'] . ($action === 'sa_add' ? ' added to your company switch (top of the sidebar).' : ' removed from your company switch.'), true)
            : $flash('Could not change your company switch.', false);
    }
    if ($action === 'group_add') {
        [$ok, $message] = company_group_add($conn, (int)($_POST['mother_id'] ?? 0), (int)($_POST['child_id'] ?? 0));
        $flash($message, $ok);
    }
    if ($action === 'group_remove') {
        $child = company_group_company($conn, (int)($_POST['child_id'] ?? 0));
        if (!$child || (int)($child['mother_company_id'] ?? 0) <= 0) $flash('That company is not a child company.', false);
        company_group_remove($conn, (int)$child['id'])
            ? $flash($child['name'] . ' removed from its mother company.', true)
            : $flash('Could not remove the child company.', false);
    }
    $flash('Unknown request.', false);
}

$flash = $_SESSION['sa_company_switch_flash'] ?? null;
unset($_SESSION['sa_company_switch_flash']);

$companies = [];
$company_result = mysqli_query($conn, "SELECT id, name, company_type, status, subscription_status, mother_company_id, super_admin_switch FROM users WHERE role='admin' ORDER BY name, id");
while ($company_result && ($company_row = mysqli_fetch_assoc($company_result))) {
    $companies[(int)$company_row['id']] = $company_row;
}
$group_map = company_group_map($conn);
$sa_list = array_filter($companies, fn($c) => (int)$c['super_admin_switch'] === 1);

$e = fn($value) => htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
$label = fn($c) => $c['name'] . ' #' . (int)$c['id'] . (($c['company_type'] ?? '') !== '' ? ' · ' . company_type_label($c['company_type']) : '');
$state = function ($c) {
    if (($c['status'] ?? '') !== 'active') return ['Inactive', 'secondary'];
    if (in_array($c['subscription_status'] ?? '', ['blocked', 'expired'], true)) return [ucfirst($c['subscription_status']), 'danger'];
    return ['Active', 'success'];
};
$csrf = $_SESSION['sa_company_switch_csrf'];

require_once '../includes/header.php';
require_once '../includes/navbar.php';
require_once '../includes/sidebar.php';
?>
<?php if ($flash) { ?>
<div class="alert alert-<?= $flash['ok'] ? 'success' : 'danger'; ?> alert-dismissible fade show">
    <?= $e($flash['text']); ?>
    <button type="button" class="close" data-dismiss="alert" aria-label="Close"><span aria-hidden="true">&times;</span></button>
</div>
<?php } ?>

<div class="row">
    <div class="col-lg-6">
        <div class="card">
            <div class="card-header">
                <h3 class="card-title"><i class="fas fa-user-shield mr-2"></i>Super Admin's Child Settings</h3>
                <div class="card-tools"><span class="badge badge-info"><?= count($sa_list); ?> compan<?= count($sa_list) === 1 ? 'y' : 'ies'; ?></span></div>
            </div>
            <div class="card-body">
                <p class="text-muted small mb-3">These companies open from your name at the top of the sidebar with one click (no password). Inside a company, choose <strong>Super Admin</strong> in the same menu to come back.</p>
                <form method="post" class="mb-3">
                    <input type="hidden" name="csrf" value="<?= $e($csrf); ?>">
                    <input type="hidden" name="action" value="sa_add">
                    <div class="input-group input-group-sm cs-pick">
                        <select name="company_id" class="form-control cs-select" data-placeholder="Search a company to add" required>
                            <option value=""></option>
                            <?php foreach ($companies as $id => $c) { ?>
                                <option value="<?= (int)$id; ?>"<?= (int)$c['super_admin_switch'] === 1 ? ' disabled' : ''; ?>><?= $e($label($c) . ((int)$c['super_admin_switch'] === 1 ? ' (added)' : '')); ?></option>
                            <?php } ?>
                        </select>
                        <div class="input-group-append">
                            <button type="submit" class="btn btn-primary"><i class="fas fa-plus mr-1"></i>Add</button>
                        </div>
                    </div>
                </form>
                <table class="table table-sm table-bordered mb-0">
                    <thead><tr><th>Company</th><th style="width:90px">Status</th><th style="width:60px"></th></tr></thead>
                    <tbody>
                    <?php if (!$sa_list) { ?>
                        <tr><td colspan="3" class="text-center text-muted">No company added yet.</td></tr>
                    <?php } ?>
                    <?php foreach ($sa_list as $id => $c) { [$state_text, $state_class] = $state($c); ?>
                        <tr>
                            <td><?= $e($c['name']); ?> <small class="text-muted">#<?= (int)$id; ?><?= ($c['company_type'] ?? '') !== '' ? ' · ' . $e(company_type_label($c['company_type'])) : ''; ?></small></td>
                            <td><span class="badge badge-<?= $state_class; ?>"><?= $e($state_text); ?></span></td>
                            <td class="text-center">
                                <form method="post" class="m-0" onsubmit="return confirm('Remove this company from your company switch?');">
                                    <input type="hidden" name="csrf" value="<?= $e($csrf); ?>">
                                    <input type="hidden" name="action" value="sa_remove">
                                    <input type="hidden" name="company_id" value="<?= (int)$id; ?>">
                                    <button type="submit" class="btn btn-link btn-sm text-danger p-0" title="Remove"><i class="fas fa-times"></i></button>
                                </form>
                            </td>
                        </tr>
                    <?php } ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <div class="col-lg-6">
        <div class="card">
            <div class="card-header">
                <h3 class="card-title"><i class="fas fa-sitemap mr-2"></i>Company's Child Settings</h3>
                <div class="card-tools"><span class="badge badge-info"><?= count($group_map['children']); ?> mother compan<?= count($group_map['children']) === 1 ? 'y' : 'ies'; ?></span></div>
            </div>
            <div class="card-body">
                <p class="text-muted small mb-3">The mother company's admin opens its child companies from the company name at the top of the sidebar. One level only: a child company has one mother and no children of its own.</p>
                <form method="post" class="mb-3">
                    <input type="hidden" name="csrf" value="<?= $e($csrf); ?>">
                    <input type="hidden" name="action" value="group_add">
                    <div class="form-row">
                        <div class="col-md-5 mb-2">
                            <select name="mother_id" class="form-control form-control-sm cs-select" data-placeholder="Mother company" required>
                                <option value=""></option>
                                <?php foreach ($companies as $id => $c) {
                                    $is_child = (int)($group_map['mother'][$id] ?? 0) > 0; ?>
                                    <option value="<?= (int)$id; ?>"<?= $is_child ? ' disabled' : ''; ?>><?= $e($label($c) . ($is_child ? ' (child company)' : '')); ?></option>
                                <?php } ?>
                            </select>
                        </div>
                        <div class="col-md-5 mb-2">
                            <select name="child_id" class="form-control form-control-sm cs-select" data-placeholder="Child company" required>
                                <option value=""></option>
                                <?php foreach ($companies as $id => $c) {
                                    $in_mother = (int)($group_map['mother'][$id] ?? 0);
                                    $reason = $in_mother > 0 ? 'in ' . ($companies[$in_mother]['name'] ?? ('#' . $in_mother)) : (!empty($group_map['children'][$id]) ? 'mother company' : ''); ?>
                                    <option value="<?= (int)$id; ?>"<?= $reason !== '' ? ' disabled' : ''; ?>><?= $e($label($c) . ($reason !== '' ? ' (' . $reason . ')' : '')); ?></option>
                                <?php } ?>
                            </select>
                        </div>
                        <div class="col-md-2 mb-2">
                            <button type="submit" class="btn btn-primary btn-sm btn-block"><i class="fas fa-plus mr-1"></i>Add</button>
                        </div>
                    </div>
                </form>
                <table class="table table-sm table-bordered mb-0">
                    <thead><tr><th style="width:40%">Mother company</th><th>Child companies</th></tr></thead>
                    <tbody>
                    <?php if (!$group_map['children']) { ?>
                        <tr><td colspan="2" class="text-center text-muted">No mother company yet.</td></tr>
                    <?php } ?>
                    <?php foreach ($group_map['children'] as $mother_id => $children) { ?>
                        <tr>
                            <td><i class="fas fa-home text-primary mr-1"></i><?= $e($companies[$mother_id]['name'] ?? ('#' . $mother_id)); ?> <small class="text-muted">#<?= (int)$mother_id; ?></small></td>
                            <td>
                                <?php foreach ($children as $child) { ?>
                                    <form method="post" class="d-inline-block m-0 mr-1 mb-1" onsubmit="return confirm('Remove this child company?');">
                                        <input type="hidden" name="csrf" value="<?= $e($csrf); ?>">
                                        <input type="hidden" name="action" value="group_remove">
                                        <input type="hidden" name="child_id" value="<?= (int)$child['id']; ?>">
                                        <span class="badge badge-light border px-2 py-1" style="font-size:.85rem;font-weight:500"><?= $e($child['name']); ?> <small class="text-muted">#<?= (int)$child['id']; ?></small>
                                            <button type="submit" class="btn btn-link btn-sm text-danger p-0 ml-1 align-baseline" title="Remove child company"><i class="fas fa-times"></i></button>
                                        </span>
                                    </form>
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
<?php
// Searchable company lists (every registered company; the ones that cannot be chosen are greyed).
$page_script = ($page_script ?? '')
    . '<style>.cs-pick{flex-wrap:nowrap}.cs-pick .select2-container{flex:1 1 auto;width:1% !important}.cs-pick .select2-container--bootstrap4 .select2-selection{border-top-right-radius:0;border-bottom-right-radius:0}</style>'
    . '<script>$(function () { if (!$.fn.select2) return; $(".cs-select").each(function () { $(this).select2({ theme: "bootstrap4", width: $(this).closest(".cs-pick").length ? "style" : "100%", placeholder: $(this).data("placeholder") }); }); });</script>';
require_once '../includes/footer.php';
