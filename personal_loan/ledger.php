<?php
// Personal Loan → Ledger: one person's loans and returns, oldest first, with the running balance
// (given + paid back − taken − received back: + to get back, − to give back). Also every person's
// balance at a glance.
require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/personal_loan_helper.php';

personal_loan_require_access($conn);
personal_loan_tables($conn);

$user_id = (int)$_SESSION['user_id'];
$h = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$persons = personal_loan_persons($conn, $user_id);
$totals = personal_loan_person_totals($conn, $user_id);
$person_id = (int)($_GET['person'] ?? 0);
$person = $persons[$person_id] ?? null;
$print = !empty($_GET['print']);

$entries = [];
if ($person) {
    $stmt = mysqli_prepare($conn, 'SELECT * FROM personal_loans WHERE user_id=? AND person_id=? ORDER BY loan_date ASC, id ASC');
    mysqli_stmt_bind_param($stmt, 'ii', $user_id, $person_id);
    mysqli_stmt_execute($stmt);
    $entries = mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC);
}
$balance_text = static function ($balance) {
    if (abs($balance) < 0.005) return 'Settled';
    return personal_loan_money(abs($balance)) . ($balance > 0 ? ' (to get back)' : ' (to give back)');
};

// The ledger table (the page and its print). Balance: amount + who is to give it back.
$balance_cell = static function ($balance) use ($h) {
    // Red: the person is to give it back; green: the owner is (the colour says which, no text).
    if (abs($balance) < 0.005) return '<span class="pl-bal pl-bal-zero">0.00</span>';
    return '<span class="pl-bal ' . ($balance > 0 ? 'pl-bal-get' : 'pl-bal-give') . '">' . $h(personal_loan_money(abs($balance))) . '</span>';
};
$ledger_table = static function () use ($entries, $h, $balance_cell) {
    ob_start(); ?>
    <table class="pl-ledger" id="pl-ledger-table" data-table-tools="">
        <colgroup><col style="width:56px"><col style="width:105px"><col style="width:105px"><col><col style="width:105px"><col style="width:150px"><col style="width:170px"><col style="width:130px"></colgroup>
        <thead><tr><th class="c">SL</th><th>Date</th><th>Voucher No</th><th>Details</th><th>Return Date</th><th class="r">Given / Paid Back</th><th class="r">Taken / Received Back</th><th class="r">Balance</th></tr></thead>
        <tbody>
        <?php $sl = 0; $balance = 0.0; $given = $taken = 0.0; $today = date('Y-m-d'); foreach ($entries as $e) { $sl++; $take = personal_loan_sign($e['loan_type']) < 0; $ret = personal_loan_is_return($e['loan_type']); $kind = ['give' => ['Given', 'Loan given'], 'take' => ['Taken', 'Loan taken'], 'return_in' => ['Received', 'Loan paid back to me'], 'return_out' => ['Paid', 'Loan paid back by me']][$e['loan_type']] ?? ['Given', 'Loan given']; if ($take) { $taken += (float)$e['amount']; $balance -= (float)$e['amount']; } else { $given += (float)$e['amount']; $balance += (float)$e['amount']; } ?>
            <tr>
                <td class="c muted"><?= $sl; ?></td>
                <td class="nw"><?= $h(app_date($e['loan_date'])); ?></td>
                <td class="nw"><span class="pl-vno"><?= $h($e['voucher_no']); ?></span></td>
                <td><span class="pl-type <?= $take ? 'pl-type-take' : 'pl-type-give'; ?><?= $ret ? ' pl-type-ret' : ''; ?>"><?= $kind[0]; ?></span> <?= $kind[1]; ?><?php if (trim((string)$e['note']) !== '') { ?><div class="pl-note"><?= $h($e['note']); ?></div><?php } ?></td>
                <td class="nw <?= !$ret && !empty($e['return_date']) && $e['return_date'] < $today ? 'pl-overdue' : ''; ?>"><?= $ret ? '<span class="muted">—</span>' : $h(app_date($e['return_date'])); ?></td>
                <td class="r nw pl-amt-give"><?= $take ? '<span class="muted">—</span>' : $h(personal_loan_money($e['amount'])); ?></td>
                <td class="r nw pl-amt-take"><?= $take ? $h(personal_loan_money($e['amount'])) : '<span class="muted">—</span>'; ?></td>
                <td class="r nw"><?= $balance_cell($balance); ?></td>
            </tr>
        <?php } if (!$entries) { ?><tr><td colspan="8" class="c muted" style="padding:22px">No entry for this person.</td></tr><?php } ?>
        </tbody>
        <?php if ($entries) { ?><tfoot><tr><td colspan="5" class="r">Total</td><td class="r nw"><?= $h(personal_loan_money($given)); ?></td><td class="r nw"><?= $h(personal_loan_money($taken)); ?></td><td class="r nw"><?= $balance_cell($given - $taken); ?></td></tr></tfoot><?php } ?>
    </table>
    <?php return ob_get_clean();
};
// Shared look of the ledger table (page and print).
$ledger_css = '.pl-ledger{width:100%;border-collapse:separate;border-spacing:0;font-size:13.5px;table-layout:fixed}'
    . '.pl-ledger th{background:#102e58;color:#fff;font-weight:600;font-size:12px;text-transform:uppercase;letter-spacing:.4px;padding:10px 10px;white-space:nowrap;-webkit-print-color-adjust:exact;print-color-adjust:exact}'
    . '.pl-ledger th:first-child{border-top-left-radius:6px}.pl-ledger th:last-child{border-top-right-radius:6px}'
    . '.pl-ledger td{padding:10px;border-bottom:1px solid #e6ebf2;vertical-align:middle;word-wrap:break-word}'
    . '.pl-ledger tbody tr:nth-child(even) td{background:#f8fafc}.pl-ledger tbody tr:hover td{background:#eef4ff}'
    . '.pl-ledger tfoot td{background:#eef2f7;font-weight:700;border-top:2px solid #102e58;border-bottom:0;padding:11px 10px;-webkit-print-color-adjust:exact;print-color-adjust:exact}'
    . '.pl-ledger .r{text-align:right}.pl-ledger .c{text-align:center}.pl-ledger .nw{white-space:nowrap}.pl-ledger .muted{color:#98a2b3}'
    . '.pl-vno{font-family:Consolas,Menlo,monospace;font-size:12.5px;color:#344054}'
    . '.pl-type{display:inline-block;font-size:10.5px;font-weight:700;text-transform:uppercase;letter-spacing:.3px;padding:2px 7px;border-radius:10px;margin-right:4px}'
    . '.pl-type-give{background:#fdecec;color:#c62828}.pl-type-take{background:#e7f6ec;color:#1e7e34}.pl-type-ret{border:1px dashed currentColor}'
    . '.pl-note{font-size:12px;color:#667085;margin-top:2px}.pl-overdue{color:#c62828;font-weight:600}'
    . '.pl-amt-give{color:#c62828;font-weight:600}.pl-amt-take{color:#1e7e34;font-weight:600}'
    . '.pl-bal{font-weight:700}.pl-bal-get{color:#c62828}.pl-bal-give{color:#1e7e34}.pl-bal-zero{color:#667085}'
    . '.pl-tag{display:inline-block;font-size:10px;font-weight:700;padding:1px 6px;border-radius:8px;margin-left:4px;vertical-align:1px}'
    . '.pl-tag-get{background:#fdecec;color:#c62828}.pl-tag-give{background:#e7f6ec;color:#1e7e34}.pl-tag-zero{background:#eef2f7;color:#667085}';

if ($print && $person) {
    $company = personal_loan_company($conn, $user_id); ?>
<!doctype html><html><head><meta charset="utf-8"><title>Personal Loan Ledger - <?= $h($person['name']); ?></title>
<style>
*{box-sizing:border-box}body{margin:0;background:#eef2f7;color:#172033;font-family:Arial,Helvetica,sans-serif;font-size:12.5px}
.toolbar{max-width:1000px;margin:18px auto 0;text-align:right}.toolbar button{background:#1769e0;color:#fff;border:0;border-radius:5px;padding:8px 15px;font-weight:bold;cursor:pointer}
.page{max-width:1000px;margin:12px auto 30px;background:#fff;padding:30px 34px;box-shadow:0 10px 30px rgba(15,23,42,.12)}
.head{display:flex;justify-content:space-between;border-bottom:2px solid #102e58;padding-bottom:12px;margin-bottom:12px}.company{font-size:21px;font-weight:800;color:#102e58}.muted{color:#667085;font-size:12px;line-height:1.5}.title{font-size:18px;font-weight:800;text-align:right}
.who{border:1px solid #d9e1ec;border-radius:6px;padding:9px 12px;margin-bottom:12px}
<?= $ledger_css; ?>.pl-ledger{font-size:12px;table-layout:auto}.pl-ledger col{width:auto!important}.pl-ledger th,.pl-ledger td{padding:8px 7px}.pl-ledger th{text-align:left}.pl-ledger th.r{text-align:right}.pl-ledger th.c{text-align:center}
.sumrow{display:flex;gap:10px;margin-bottom:12px}.sumrow div{flex:1;border:1px solid #d9e1ec;border-radius:6px;padding:8px 10px;font-size:11px;color:#667085;text-transform:uppercase}.sumrow b{display:block;font-size:15px;color:#172033;text-transform:none;margin-top:2px}
@media print{body{background:#fff}.toolbar{display:none}.page{box-shadow:none;margin:0;max-width:none;padding:0}th{-webkit-print-color-adjust:exact;print-color-adjust:exact}}
</style></head><body>
<div class="toolbar"><button onclick="window.print()">Print</button></div>
<div class="page">
<div class="head"><div><div class="company"><?= $h($company['name'] ?? 'Company'); ?></div><div class="muted"><?= $h($company['address'] ?? ''); ?><?= !empty($company['phone']) ? ' · ' . $h($company['phone']) : ''; ?></div></div>
<div><div class="title">PERSONAL LOAN LEDGER</div><div class="muted" style="text-align:right">Printed: <?= date('d-m-Y h:i A'); ?></div></div></div>
<div class="who"><strong><?= $h($person['name']); ?></strong><?= trim((string)$person['relation']) !== '' ? ' (' . $h($person['relation']) . ')' : ''; ?><?= trim((string)$person['phone']) !== '' ? ' · Phone: ' . $h($person['phone']) : ''; ?><?= trim((string)$person['address']) !== '' ? '<br><span class="muted">' . $h($person['address']) . '</span>' : ''; ?></div>
<?php $pt = $totals[$person_id] ?? personal_loan_empty_totals(); ?><div class="sumrow"><div>Total Given<b style="color:#c62828"><?= $h(personal_loan_money($pt['given'])); ?></b></div><div>Total Taken<b style="color:#1e7e34"><?= $h(personal_loan_money($pt['taken'])); ?></b></div><div>Received Back<b style="color:#1e7e34"><?= $h(personal_loan_money($pt['received'])); ?></b></div><div>Paid Back<b style="color:#c62828"><?= $h(personal_loan_money($pt['paid'])); ?></b></div><div>Balance<b><?= $h($balance_text($pt['balance'])); ?></b></div></div>
<?= $ledger_table(); ?>
<div style="text-align:center;margin-top:18px;padding-top:8px;border-top:1px solid #e5eaf1;font-size:10.5px;color:#94a3b8">Powered by You2 Technologies</div>
</div></body></html>
<?php
    exit;
}

require_once '../includes/header.php';
require_once '../includes/navbar.php';
require_once '../includes/sidebar.php';
?>
<style><?= $ledger_css; ?>
.pl-profile{display:flex;gap:12px;flex-wrap:wrap;margin-bottom:16px}
.pl-who{flex:2 1 320px;display:flex;gap:14px;align-items:center;border:1px solid #e3e8ef;border-radius:10px;padding:14px 16px;background:linear-gradient(135deg,#f8fbff,#fff)}
.pl-avatar{flex:0 0 56px;height:56px;border-radius:50%;background:#102e58;color:#fff;font-size:24px;font-weight:700;display:flex;align-items:center;justify-content:center}
.pl-name{font-size:18px;font-weight:700;color:#102e58;line-height:1.25}.pl-rel{display:inline-block;font-size:11px;font-weight:600;background:#e8eefc;color:#2b4c9b;border-radius:10px;padding:2px 8px;vertical-align:3px}
.pl-meta{font-size:13px;color:#667085;margin-top:3px}.pl-meta i{width:16px;color:#98a2b3;margin-right:5px}
.pl-stat{flex:1 1 150px;border-radius:10px;padding:14px 16px;border:1px solid #e3e8ef;display:flex;flex-direction:column;justify-content:center}
.pl-stat span{font-size:11.5px;font-weight:700;text-transform:uppercase;letter-spacing:.5px;color:#667085}.pl-stat b{font-size:22px;line-height:1.3}.pl-stat small{font-size:12px;font-weight:600}
.pl-stat-give{border-left:4px solid #e53935}.pl-stat-give b{color:#c62828}.pl-stat-take{border-left:4px solid #43a047}.pl-stat-take b{color:#1e7e34}
.pl-stat-ret{border-left:4px solid #f59e0b}.pl-ret-line{font-size:13px;color:#667085;line-height:1.5}.pl-ret-line b{font-size:15px}
.pl-stat-bal{border-left:4px solid #102e58;background:#f8fafc}.pl-stat-bal.get b,.pl-stat-bal.get small{color:#c62828}.pl-stat-bal.give b,.pl-stat-bal.give small{color:#1e7e34}.pl-stat-bal.zero small{color:#667085}
</style>
<section class="content"><div class="container-fluid">
<div class="card card-outline card-primary">
    <div class="card-header"><h3 class="card-title"><i class="fas fa-book mr-2"></i>Personal Loan Ledger</h3>
        <div class="card-tools"><a href="index.php" class="btn btn-light btn-sm"><i class="fas fa-arrow-left mr-1"></i>Personal Loan</a>
        <?php if ($person) { ?><a href="ledger.php?person=<?= $person_id; ?>&amp;print=1" target="_blank" class="btn btn-secondary btn-sm"><i class="fas fa-print mr-1"></i>Print Ledger</a><?php } ?></div></div>
    <div class="card-body">
        <form method="get" class="form-row align-items-end mb-3">
            <div class="col-md-4 mb-2"><label class="small mb-0">Person</label>
                <select name="person" id="pl-ledger-person" class="form-control" onchange="this.form.submit()">
                    <option value="">Select person</option>
                    <?php foreach ($persons as $p) { ?><option value="<?= (int)$p['id']; ?>" <?= $person_id === (int)$p['id'] ? 'selected' : ''; ?>><?= $h(personal_loan_person_text($p)); ?></option><?php } ?>
                </select></div>
        </form>

        <?php if ($person) { $t = $totals[$person_id] ?? personal_loan_empty_totals(); $bal = $t['balance']; ?>
            <div class="pl-profile">
                <div class="pl-who">
                    <div class="pl-avatar"><?= $h(mb_strtoupper(mb_substr(trim((string)$person['name']), 0, 1))); ?></div>
                    <div style="min-width:0">
                        <div class="pl-name"><?= $h($person['name']); ?><?php if (trim((string)$person['relation']) !== '') { ?> <span class="pl-rel"><?= $h($person['relation']); ?></span><?php } ?></div>
                        <?php if (trim((string)$person['phone']) !== '') { ?><div class="pl-meta"><i class="fas fa-phone-alt"></i><?= $h($person['phone']); ?></div><?php } ?>
                        <?php if (trim((string)$person['address']) !== '') { ?><div class="pl-meta"><i class="fas fa-map-marker-alt"></i><?= $h($person['address']); ?></div><?php } ?>
                        <div class="pl-meta"><i class="fas fa-list-ol"></i><?= count($entries); ?> entr<?= count($entries) === 1 ? 'y' : 'ies'; ?></div>
                    </div>
                </div>
                <div class="pl-stat pl-stat-give"><span>Total Given</span><b><?= $h(personal_loan_money($t['given'])); ?></b></div>
                <div class="pl-stat pl-stat-take"><span>Total Taken</span><b><?= $h(personal_loan_money($t['taken'])); ?></b></div>
                <div class="pl-stat pl-stat-ret"><span>Returns</span><div class="pl-ret-line">Received: <b class="text-success"><?= $h(personal_loan_money($t['received'])); ?></b></div><div class="pl-ret-line">Paid: <b class="text-danger"><?= $h(personal_loan_money($t['paid'])); ?></b></div></div>
                <div class="pl-stat pl-stat-bal <?= abs($bal) < 0.005 ? 'zero' : ($bal > 0 ? 'get' : 'give'); ?>"><span>Balance</span><b><?= $h(personal_loan_money(abs($bal))); ?></b><small><?= abs($bal) < 0.005 ? 'Settled' : ($bal > 0 ? 'To get back' : 'To give back'); ?></small></div>
            </div>
            <div class="table-responsive"><?= $ledger_table(); ?></div>
        <?php } else { ?>
            <h6 class="font-weight-bold">All Persons</h6>
            <div class="table-responsive"><table class="table table-bordered table-striped table-sm" id="pl-persons-table" data-table-tools="">
                <thead class="thead-light"><tr><th style="width:50px">SL No.</th><th>Person</th><th>Phone</th><th class="text-right">Given</th><th class="text-right">Taken</th><th class="text-right">Received Back</th><th class="text-right">Paid Back</th><th class="text-right">Balance</th><th style="width:80px">Ledger</th></tr></thead>
                <tbody>
                <?php $sl = 0; foreach ($persons as $p) { $sl++; $t = $totals[(int)$p['id']] ?? personal_loan_empty_totals(); ?>
                    <tr><td><?= $sl; ?></td><td><strong><?= $h($p['name']); ?></strong><?= trim((string)$p['relation']) !== '' ? ' <span class="text-muted">(' . $h($p['relation']) . ')</span>' : ''; ?></td><td><?= $h($p['phone']); ?></td>
                        <td class="text-right"><?= $h(personal_loan_money($t['given'])); ?></td><td class="text-right"><?= $h(personal_loan_money($t['taken'])); ?></td><td class="text-right"><?= $h(personal_loan_money($t['received'])); ?></td><td class="text-right"><?= $h(personal_loan_money($t['paid'])); ?></td>
                        <td class="text-right font-weight-bold <?= $t['balance'] > 0.004 ? 'text-danger' : ($t['balance'] < -0.004 ? 'text-success' : ''); ?>"><?= $h($balance_text($t['balance'])); ?></td>
                        <td><a href="ledger.php?person=<?= (int)$p['id']; ?>" class="btn btn-success btn-sm">Ledger</a></td></tr>
                <?php } if (!$persons) { ?><tr><td colspan="9" class="text-center text-muted">No person added yet.</td></tr><?php } ?>
                </tbody></table></div>
        <?php } ?>
    </div>
</div>
</div></section>
<?php
$page_script = ($page_script ?? '') . '<script>if (window.jQuery && jQuery.fn.select2) jQuery("#pl-ledger-person").select2({theme: "bootstrap4", width: "100%"});</script>';
require_once '../includes/footer.php';
