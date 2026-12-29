<?php
// The DO table (Create Invoice(DO) page: last 10; More: all). Columns can be resized and shown /
// hidden (table tools). Actions: Sell (a DO not sold yet), the purchase and invoice prints, and
// Delete (the DO's purchase, while not sold).
if (!function_exists('do_sales_table')) {
    function do_sales_table(array $rows, callable $h, $vendor_word, $table_id)
    { ?>
        <div class="table-responsive">
        <table class="table table-bordered table-striped table-sm" id="<?= $h($table_id); ?>" data-table-tools="">
            <thead class="thead-light"><tr>
                <th style="width:50px">SL</th><th>Date</th><th>DO No.</th><th><?= $h($vendor_word); ?></th><th>Products</th><th class="text-right">Qty</th>
                <th class="text-right">Purchase</th><th class="text-right">Sale Value</th><th>Status</th><th>Invoice</th><th>Customer</th><th style="width:150px">Action</th>
            </tr></thead>
            <tbody>
            <?php $sl = 0; foreach ($rows as $r) { $sl++; $sold = $r['invoice_id'] !== null; ?>
                <tr>
                    <td><?= $sl; ?></td>
                    <td class="text-nowrap"><?= $h(app_date($r['purchase_date'])); ?></td>
                    <td><span class="do-no"><?= $h($r['do_no']); ?></span><br><small class="text-muted"><?= $h($r['purchase_no']); ?></small></td>
                    <td><?= $h($r['supplier_name'] ?? '-'); ?></td>
                    <td><small><?= $h($r['products_text'] ?? ''); ?></small></td>
                    <td class="text-right"><?= (int)$r['total_qty']; ?></td>
                    <td class="text-right text-nowrap"><?= number_format((float)$r['total_amount'], 2); ?><?php if ((float)$r['due_amount'] > 0.004) { ?><br><small class="text-danger">Due <?= number_format((float)$r['due_amount'], 2); ?></small><?php } ?></td>
                    <td class="text-right text-nowrap"><?= number_format($sold ? (float)$r['sale_total'] : (float)$r['sale_value'], 2); ?></td>
                    <td><?= $sold ? '<span class="do-badge-sold">Sold</span>' : '<span class="do-badge-open">Not sold</span>'; ?></td>
                    <td class="text-nowrap"><?= $sold ? $h($r['invoice_no']) . '<br><small class="text-muted">' . $h(app_date($r['invoice_date'])) . '</small>' : '<span class="text-muted">—</span>'; ?></td>
                    <td><?= $sold ? $h($r['customer_name']) : '<span class="text-muted">—</span>'; ?></td>
                    <td class="text-nowrap">
                        <?php if (!$sold) { ?><a href="index.php?sell=<?= (int)$r['id']; ?>" class="btn btn-danger btn-sm" title="Sell this DO">Sell</a><?php } ?>
                        <a href="../purchases/print_purchase.php?id=<?= (int)$r['id']; ?>" target="_blank" class="btn btn-success btn-sm" title="Print the DO purchase"><i class="fas fa-truck"></i></a>
                        <?php if ($sold) { ?><a href="../sales/print_invoice.php?id=<?= (int)$r['invoice_id']; ?>" target="_blank" class="btn btn-info btn-sm" title="Print the sale invoice"><i class="fas fa-print"></i></a><?php } ?>
                        <?php if (!$sold) { ?><a href="../purchases/delete.php?id=<?= (int)$r['id']; ?>" class="btn btn-outline-danger btn-sm" title="Delete this DO (its purchase)" onclick="return confirm('Delete DO <?= $h(addslashes((string)$r['do_no'])); ?> and its purchase?');"><i class="fas fa-trash"></i></a><?php } ?>
                    </td>
                </tr>
            <?php } if (!$rows) { ?><tr><td colspan="12" class="text-center text-muted">No DO yet.</td></tr><?php } ?>
            </tbody>
        </table>
        </div>
    <?php }
}
