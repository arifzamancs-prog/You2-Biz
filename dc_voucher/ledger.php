<?php
// Debit/Credit Voucher → Ledger: one customer's or vendor's vouchers, oldest first, with the running
// balance (debit + pay − credit − receive: + to receive, − to pay). Also every party's voucher
// balance at a glance. The main ledger (with the posted vouchers in it) is a link away.
require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/dc_voucher_helper.php';

dc_voucher_require_access($conn);
dc_voucher_tables($conn);

$user_id = (int)$_SESSION['user_id'];
$h = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$vendor_word = dc_voucher_vendor_word();
$parties = dc_voucher_parties($conn, $user_id);
$totals = dc_voucher_party_totals($conn, $user_id);
[$party_type, $party_id] = dc_voucher_parse_party($_GET['party'] ?? '');
$party = $party_type !== '' ? ($parties[$party_type][$party_id] ?? null) : null;
$party_key = $party ? $party_type . '-' . $party_id : '';
$side = $party_type === 'vendor' ? $vendor_word : 'Customer';
$print = !empty($_GET['print']);

$entries = [];
if ($party) {
    $entries = array_reverse(dc_voucher_rows($conn, $user_id, dc_voucher_filters(['party' => $party_key])));
}
$balance_text = static function ($balance) {
    if (abs($balance) < 0.005) return 'Settled';
    return dc_voucher_money(abs($balance)) . ($balance > 0 ? ' (to receive)' : ' (to pay)');
};
$balance_cell = static function ($balance) use ($h) {
    // Red: the party is to pay us; green: we are to pay the party.
    if (abs($balance) < 0.005) return '<span class="dc-bal dc-bal-zero">0.00</span>';
    return '<span class="dc-bal ' . ($balance > 0 ? 'dc-bal-get' : 'dc-bal-give') . '">' . $h(dc_voucher_money(abs($balance))) . '</span>';
};
$ledger_table = static function () use ($entries, $h, $balance_cell) {
    ob_start(); ?>
    <table class="dc-ledger" id="dc-ledger-table" data-table-tools="">
        <colgroup><col style="width:56px"><col style="width:105px"><col style="width:105px"><col><col style="width:95px"><col style="width:150px"><col style="width:150px"><col style="width:130px"></colgroup>
        <thead><tr><th class="c">SL</th><th>Date</th><th>Voucher No</th><th>Details</th><th>Ledger</th><th class="r">Debit / Pay</th><th class="r">Credit / Receive</th><th class="r">Balance</th></tr></thead>
        <tbody>
        <?php $sl = 0; $balance = 0.0; $out = $in = 0.0; foreach ($entries as $e) { $sl++; $credit_side = dc_voucher_sign($e['entry_type']) < 0; $ret = dc_voucher_is_return($e['entry_type']); $kind = ['debit' => ['Debit', 'Debit voucher'], 'credit' => ['Credit', 'Credit voucher'], 'receive' => ['Receive', 'Received back'], 'pay' => ['Pay', 'Paid back']][$e['entry_type']] ?? ['Debit', 'Debit voucher']; if ($credit_side) { $in += (float)$e['amount']; $balance -= (float)$e['amount']; } else { $out += (float)$e['amount']; $balance += (float)$e['amount']; } ?>
            <tr>
                <td class="c muted"><?= $sl; ?></td>
                <td class="nw"><?= $h(app_date($e['entry_date'])); ?></td>
                <td class="nw"><span class="dc-vno"><?= $h($e['voucher_no']); ?></span></td>
                <td><span class="dc-type <?= $credit_side ? 'dc-type-in' : 'dc-type-out'; ?><?= $ret ? ' dc-type-ret' : ''; ?>"><?= $kind[0]; ?></span> <?= $kind[1]; ?><?php if (trim((string)$e['note']) !== '') { ?><div class="dc-note"><?= $h($e['note']); ?></div><?php } ?></td>
                <td class="nw"><?= !empty($e['posted_live']) ? '<span class="dc-posted">Posted</span>' : '<span class="muted">—</span>'; ?></td>
                <td class="r nw dc-amt-out"><?= $credit_side ? '<span class="muted">—</span>' : $h(dc_voucher_money($e['amount'])); ?></td>
                <td class="r nw dc-amt-in"><?= $credit_side ? $h(dc_voucher_money($e['amount'])) : '<span class="muted">—</span>'; ?></td>
                <td class="r nw"><?= $balance_cell($balance); ?></td>
            </tr>
        <?php } if (!$entries) { ?><tr><td colspan="8" class="c muted" style="padding:22px">No voucher for this party.</td></tr><?php } ?>
        </tbody>
        <?php if ($entries) { ?><tfoot><tr><td colspan="5" class="r">Total</td><td class="r nw"><?= $h(dc_voucher_money($out)); ?></td><td class="r nw"><?= $h(dc_voucher_money($in)); ?></td><td class="r nw"><?= $balance_cell($out - $in); ?></td></tr></tfoot><?php } ?>
    </table>
    <?php return ob_get_clean();
};
$ledger_css = '.dc-ledger{width:100%;border-collapse:separate;border-spacing:0;font-size:13.5px;table-layout:fixed}'
    . '.dc-ledger th{background:#102e58;color:#fff;font-weight:600;font-size:12px;text-transform:uppercase;letter-spacing:.4px;padding:10px 10px;white-space:nowrap;-webkit-print-color-adjust:exact;print-color-adjust:exact}'
    . '.dc-ledger th:first-child{border-top-left-radius:6px}.dc-ledger th:last-child{border-top-right-radius:6px}'
    . '.dc-ledger td{padding:10px;border-bottom:1px solid #e6ebf2;vertical-align:middle;word-wrap:break-word}'
    . '.dc-ledger tbody tr:nth-child(even) td{background:#f8fafc}.dc-ledger tbody tr:hover td{background:#eef4ff}'
    . '.dc-ledger tfoot td{background:#eef2f7;font-weight:700;border-top:2px solid #102e58;border-bottom:0;padding:11px 10px;-webkit-print-color-adjust:exact;print-color-adjust:exact}'
    . '.dc-ledger .r{text-align:right}.dc-ledger .c{text-align:center}.dc-ledger .nw{white-space:nowrap}.dc-ledger .muted{color:#98a2b3}'
    . '.dc-vno{font-family:Consolas,Menlo,monospace;font-size:12.5px;color:#344054}'
    . '.dc-type{display:inline-block;font-size:10.5px;font-weight:700;text-transform:uppercase;letter-spacing:.3px;padding:2px 7px;border-radius:10px;margin-right:4px}'
    . '.dc-type-out{background:#fdecec;color:#c62828}.dc-type-in{background:#e7f6ec;color:#1e7e34}.dc-type-ret{border:1px dashed currentColor}'
    . '.dc-note{font-size:12px;color:#667085;margin-top:2px}.dc-posted{display:inline-block;font-size:10.5px;font-weight:700;padding:1px 7px;border-radius:9px;background:#e7f6ec;color:#1e7e34}'
    . '.dc-amt-out{color:#c62828;font-weight:600}.dc-amt-in{color:#1e7e34;font-weight:600}'
    . '.dc-bal{font-weight:700}.dc-bal-get{color:#c62828}.dc-bal-give{color:#1e7e34}.dc-bal-zero{color:#667085}';

if ($print && $party) {
    $company = dc_voucher_company($conn, $user_id);
    $pt = $totals[$party_key] ?? dc_voucher_empty_totals(); ?>
<!doctype html><html><head><meta charset="utf-8"><title>Debit/Credit Voucher Ledger - <?= $h($party['name']); ?></title>
<style>
*{box-sizing:border-box}body{margin:0;background:#eef2f7;color:#172033;font-family:Arial,Helvetica,sans-serif;font-size:12.5px}
.toolbar{max-width:1000px;margin:18px auto 0;text-align:right}.toolbar button{background:#1769e0;color:#fff;border:0;border-radius:5px;padding:8px 15px;font-weight:bold;cursor:pointer}
.page{max-width:1000px;margin:12px auto 30px;background:#fff;padding:30px 34px;box-shadow:0 10px 30px rgba(15,23,42,.12)}
.head{display:flex;justify-content:space-between;border-bottom:2px solid #102e58;padding-bottom:12px;margin-bottom:12px}.company{font-size:21px;font-weight:800;color:#102e58}.muted{color:#667085;font-size:12px;line-height:1.5}.title{font-size:18px;font-weight:800;text-align:right}
.who{border:1px solid #d9e1ec;border-radius:6px;padding:9px 12px;margin-bottom:12px}
<?= $ledger_css; ?>.dc-ledger{font-size:12px;table-layout:auto}.dc-ledger col{width:auto!important}.dc-ledger th,.dc-ledger td{padding:8px 7px}.dc-ledger th{text-align:left}.dc-ledger th.r{text-align:right}.dc-ledger th.c{text-align:center}
.sumrow{display:flex;gap:10px;margin-bottom:12px}.sumrow div{flex:1;border:1px solid #d9e1ec;border-radius:6px;padding:8px 10px;font-size:11px;color:#667085;text-transform:uppercase}.sumrow b{display:block;font-size:15px;color:#172033;text-transform:none;margin-top:2px}
@media print{body{background:#fff}.toolbar{display:none}.page{box-shadow:none;margin:0;max-width:none;padding:0}th{-webkit-print-color-adjust:exact;print-color-adjust:exact}}
</style></head><body>
<div class="toolbar"><button onclick="window.print()">Print</button></div>
<div class="page">
<div class="head"><div><div class="company"><?= $h($company['name'] ?? 'Company'); ?></div><div class="muted"><?= $h($company['address'] ?? ''); ?><?= !empty($company['phone']) ? ' · ' . $h($company['phone']) : ''; ?></div></div>
<div><div class="title">DEBIT/CREDIT VOUCHER LEDGER</div><div class="muted" style="text-align:right">Printed: <?= date('d-m-Y h:i A'); ?></div></div></div>
<div class="who"><strong><?= $h($party['name']); ?></strong> (<?= $h($side); ?><?= trim((string)$party['code']) !== '' ? ' · ' . $h($party['code']) : ''; ?>)<?= trim((string)$party['phone']) !== '' ? ' · Phone: ' . $h($party['phone']) : ''; ?><?= trim((string)$party['address']) !== '' ? '<br><span class="muted">' . $h($party['address']) . '</span>' : ''; ?></div>
<div class="sumrow"><div>Total Debit<b style="color:#c62828"><?= $h(dc_voucher_money($pt['debit'])); ?></b></div><div>Total Credit<b style="color:#1e7e34"><?= $h(dc_voucher_money($pt['credit'])); ?></b></div><div>Received<b style="color:#1e7e34"><?= $h(dc_voucher_money($pt['received'])); ?></b></div><div>Paid<b style="color:#c62828"><?= $h(dc_voucher_money($pt['paid'])); ?></b></div><div>Balance<b><?= $h($balance_text($pt['balance'])); ?></b></div></div>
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
.dc-profile{display:flex;gap:12px;flex-wrap:wrap;margin-bottom:16px}
.dc-who{flex:2 1 320px;display:flex;gap:14px;align-items:center;border:1px solid #e3e8ef;border-radius:10px;padding:14px 16px;background:linear-gradient(135deg,#f8fbff,#fff)}
.dc-avatar{flex:0 0 56px;height:56px;border-radius:50%;background:#102e58;color:#fff;font-size:24px;font-weight:700;display:flex;align-items:center;justify-content:center}
.dc-name{font-size:18px;font-weight:700;color:#102e58;line-height:1.25}.dc-rel{display:inline-block;font-size:11px;font-weight:600;background:#e8eefc;color:#2b4c9b;border-radius:10px;padding:2px 8px;vertical-align:3px}
.dc-meta{font-size:13px;color:#667085;margin-top:3px}.dc-meta i{width:16px;color:#98a2b3;margin-right:5px}
.dc-stat{flex:1 1 150px;border-radius:10px;padding:14px 16px;border:1px solid #e3e8ef;display:flex;flex-direction:column;justify-content:center}
.dc-stat span{font-size:11.5px;font-weight:700;text-transform:uppercase;letter-spacing:.5px;color:#667085}.dc-stat b{font-size:22px;line-height:1.3}.dc-stat small{font-size:12px;font-weight:600}
.dc-stat-out{border-left:4px solid #e53935}.dc-stat-out b{color:#c62828}.dc-stat-in{border-left:4px solid #43a047}.dc-stat-in b{color:#1e7e34}
.dc-stat-ret{border-left:4px solid #f59e0b}.dc-ret-line{font-size:13px;color:#667085;line-height:1.5}.dc-ret-line b{font-size:15px}
.dc-stat-bal{border-left:4px solid #102e58;background:#f8fafc}.dc-stat-bal.get b,.dc-stat-bal.get small{color:#c62828}.dc-stat-bal.give b,.dc-stat-bal.give small{color:#1e7e34}.dc-stat-bal.zero small{color:#667085}
</style>
<section class="content"><div class="container-fluid">
<div class="card card-outline card-primary">
    <div class="card-header"><h3 class="card-title"><i class="fas fa-book mr-2"></i>Debit/Credit Voucher Ledger</h3>
        <div class="card-tools"><a href="index.php" class="btn btn-light btn-sm"><i class="fas fa-arrow-left mr-1"></i>Debit/Credit Voucher</a>
        <?php if ($party) { ?><a href="<?= $h(dc_voucher_ledger_url($party_type, $party_id)); ?>" class="btn btn-outline-primary btn-sm"><i class="fas fa-book-open mr-1"></i>Main Ledger</a> <a href="ledger.php?party=<?= $h($party_key); ?>&amp;print=1" target="_blank" class="btn btn-secondary btn-sm"><i class="fas fa-print mr-1"></i>Print Ledger</a><?php } ?></div></div>
    <div class="card-body">
        <form method="get" class="form-row align-items-end mb-3">
            <div class="col-md-5 mb-2"><label class="small mb-0">Customer / <?= $h($vendor_word); ?></label>
                <select name="party" id="dc-ledger-party" class="form-control" onchange="this.form.submit()">
                    <option value="">Select customer or <?= $h(strtolower($vendor_word)); ?></option>
                    <?php foreach (['customer' => 'Customers', 'vendor' => $vendor_word . 's'] as $s => $group) { if (empty($parties[$s])) continue; ?><optgroup label="<?= $h($group); ?>"><?php foreach ($parties[$s] as $p) { $k = $s . '-' . (int)$p['id']; ?><option value="<?= $h($k); ?>" <?= $party_key === $k ? 'selected' : ''; ?>><?= $h(dc_voucher_party_text($p)); ?></option><?php } ?></optgroup><?php } ?>
                </select></div>
        </form>

        <?php if ($party) { $t = $totals[$party_key] ?? dc_voucher_empty_totals(); $bal = $t['balance']; ?>
            <div class="dc-profile">
                <div class="dc-who">
                    <div class="dc-avatar"><?= $h(mb_strtoupper(mb_substr(trim((string)$party['name']), 0, 1))); ?></div>
                    <div style="min-width:0">
                        <div class="dc-name"><?= $h($party['name']); ?> <span class="dc-rel"><?= $h($side); ?></span></div>
                        <?php if (trim((string)$party['code']) !== '') { ?><div class="dc-meta"><i class="fas fa-id-badge"></i><?= $h($party['code']); ?></div><?php } ?>
                        <?php if (trim((string)$party['phone']) !== '') { ?><div class="dc-meta"><i class="fas fa-phone-alt"></i><?= $h($party['phone']); ?></div><?php } ?>
                        <div class="dc-meta"><i class="fas fa-list-ol"></i><?= count($entries); ?> voucher<?= count($entries) === 1 ? '' : 's'; ?></div>
                    </div>
                </div>
                <div class="dc-stat dc-stat-out"><span>Total Debit</span><b><?= $h(dc_voucher_money($t['debit'])); ?></b></div>
                <div class="dc-stat dc-stat-in"><span>Total Credit</span><b><?= $h(dc_voucher_money($t['credit'])); ?></b></div>
                <div class="dc-stat dc-stat-ret"><span>Returns</span><div class="dc-ret-line">Received: <b class="text-success"><?= $h(dc_voucher_money($t['received'])); ?></b></div><div class="dc-ret-line">Paid: <b class="text-danger"><?= $h(dc_voucher_money($t['paid'])); ?></b></div></div>
                <div class="dc-stat dc-stat-bal <?= abs($bal) < 0.005 ? 'zero' : ($bal > 0 ? 'get' : 'give'); ?>"><span>Balance</span><b><?= $h(dc_voucher_money(abs($bal))); ?></b><small><?= abs($bal) < 0.005 ? 'Settled' : ($bal > 0 ? 'To receive' : 'To pay'); ?></small></div>
            </div>
            <div class="table-responsive"><?= $ledger_table(); ?></div>
        <?php } else { ?>
            <h6 class="font-weight-bold">All customers and <?= $h(strtolower($vendor_word)); ?>s with a voucher</h6>
            <div class="table-responsive"><table class="table table-bordered table-striped table-sm" id="dc-parties-table" data-table-tools="">
                <thead class="thead-light"><tr><th style="width:50px">SL No.</th><th>Name</th><th>Type</th><th>Phone</th><th class="text-right">Debit</th><th class="text-right">Credit</th><th class="text-right">Received</th><th class="text-right">Paid</th><th class="text-right">Balance</th><th style="width:80px">Ledger</th></tr></thead>
                <tbody>
                <?php $sl = 0; foreach ($totals as $key => $t) { [$s, $pid] = dc_voucher_parse_party($key); $p = $parties[$s][$pid] ?? null; if (!$p) continue; $sl++; ?>
                    <tr><td><?= $sl; ?></td><td><strong><?= $h($p['name']); ?></strong><?= trim((string)$p['code']) !== '' ? ' <span class="text-muted">[' . $h($p['code']) . ']</span>' : ''; ?></td><td><?= $s === 'vendor' ? $h($vendor_word) : 'Customer'; ?></td><td><?= $h($p['phone']); ?></td>
                        <td class="text-right"><?= $h(dc_voucher_money($t['debit'])); ?></td><td class="text-right"><?= $h(dc_voucher_money($t['credit'])); ?></td><td class="text-right"><?= $h(dc_voucher_money($t['received'])); ?></td><td class="text-right"><?= $h(dc_voucher_money($t['paid'])); ?></td>
                        <td class="text-right font-weight-bold <?= $t['balance'] > 0.004 ? 'text-danger' : ($t['balance'] < -0.004 ? 'text-success' : ''); ?>"><?= $h($balance_text($t['balance'])); ?></td>
                        <td><a href="ledger.php?party=<?= $h($key); ?>" class="btn btn-success btn-sm">Ledger</a></td></tr>
                <?php } if ($sl === 0) { ?><tr><td colspan="10" class="text-center text-muted">No voucher yet.</td></tr><?php } ?>
                </tbody></table></div>
        <?php } ?>
    </div>
</div>
</div></section>
<?php
$page_script = ($page_script ?? '') . '<script>if (window.jQuery && jQuery.fn.select2) jQuery("#dc-ledger-party").select2({theme: "bootstrap4", width: "100%"});</script>';
require_once '../includes/footer.php';
