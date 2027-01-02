<?php
/*
 * One row of the Products list (products/index.php): included for every product of the page
 * shown at first (the first rows) and of each later part loaded in the background
 * (index.php?rows_offset=…). Uses index.php's variables ($row, $conn, $user_id, …).
 */
?>

            <?php
            $product_has_transactions = product_has_transactions($conn, (int)$row['id'], $user_id);
            // Stock of each variant in the place shown: one branch, or every branch (All Branch,
            // Multi Branch) when $stock_branch_id is 0.
            $variant_stock_stmt = mysqli_prepare(
                $conn,
                'SELECT variant_name, COALESCE(SUM(remaining_quantity),0) AS quantity
                 FROM stock_batches
                 WHERE product_id=? AND user_id=? AND (?=0 OR branch_id=?) AND variant_name<>\'\'
                 GROUP BY variant_name ORDER BY variant_name'
            );
            mysqli_stmt_bind_param($variant_stock_stmt, 'iiii', $row['id'], $user_id, $stock_branch_id, $stock_branch_id);
            mysqli_stmt_execute($variant_stock_stmt);
            $variant_stocks = mysqli_stmt_get_result($variant_stock_stmt);
            $variant_quantities = [];
            while($variant_stock = mysqli_fetch_assoc($variant_stocks)){
                $variant_quantities[$variant_stock['variant_name']] = $variant_stock['quantity'];
            }
            mysqli_stmt_close($variant_stock_stmt);
            ?>

            <?php // Category / Sub Cat. / Model of the row, for the filters in the browser (index.php). ?>
            <tr data-cat="<?= (int)($row['category_id'] ?? 0); ?>" data-sub="<?= htmlspecialchars((string)($row['product_sub_category'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>" data-model="<?= htmlspecialchars(trim((string)($product_purchase_details[(int)$row['id']]['model'] ?? '')), ENT_QUOTES, 'UTF-8'); ?>">
                <?php if($product_photos_enabled){ ?><td><button type="button" class="product-photo-preview" data-photo-src="<?= htmlspecialchars(product_image_url($conn, $row['photo_path'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>" data-photo-alt="<?= htmlspecialchars($row['product_name'], ENT_QUOTES, 'UTF-8'); ?>" title="Click to view larger photo"><img src="<?= htmlspecialchars(product_image_url($conn, $row['photo_path'] ?? '')); ?>" alt="<?= htmlspecialchars($row['product_name']); ?>" style="width:46px;height:46px;object-fit:cover;border-radius:4px"></button></td><?php } ?>

                <td class="product-name-column<?= !$product_photos_enabled ? ' inventory-product-column' : '' ?>">
                    <?= htmlspecialchars($row['product_name']); ?><?php if(!empty($row['rack_no']) && function_exists('product_location_enabled') && product_location_enabled($conn, (int)$user_id)){ ?> <small class="text-muted text-nowrap"><?= htmlspecialchars(trim(product_location_label($row['rack_no']))); ?></small><?php } ?>
                </td>

                <?php if($product_model_brand_columns){ ?>
                    <td class="product-model-column"><?= htmlspecialchars(trim((string)($product_purchase_details[(int)$row['id']]['model'] ?? '')) ?: '-'); ?></td>
                    <td class="product-brand-column"><?= htmlspecialchars(trim((string)($row['product_sub_category'] ?? '')) ?: '-'); ?></td>
                <?php } ?>
                <td class="product-code-column"><?= trim((string)$row['sku']) !== '' ? htmlspecialchars($row['sku']) : '-'; ?></td>

                <?php $product_barcode = $product_barcodes[(int)$row['id']][''] ?? ''; ?>
                <td class="product-barcode-column">
                    <?php if($product_barcode !== ''){ ?>
                        <span class="product-barcode-img" role="button" tabindex="0" data-barcode="<?= htmlspecialchars($product_barcode, ENT_QUOTES, 'UTF-8'); ?>" data-product-id="<?= (int)$row['id']; ?>" data-product-name="<?= htmlspecialchars($row['product_name'], ENT_QUOTES, 'UTF-8'); ?>" title="<?= htmlspecialchars($product_barcode, ENT_QUOTES, 'UTF-8'); ?> (click to print)" aria-label="Print barcode of <?= htmlspecialchars($row['product_name'], ENT_QUOTES, 'UTF-8'); ?>"><span class="d-none"><?= htmlspecialchars($product_barcode); ?></span></span>
                    <?php }else{ ?>
                        -
                    <?php } ?>
                </td>

                <td class="purchase-price-column">
                    BDT <?= number_format($row['purchase_price'],2); ?>
                    <?= product_purchase_details_list_html($product_purchase_details[(int)$row['id']] ?? null, $product_model_brand_columns ? ['model'] : []); ?>
                </td>

                <td class="sale-price-column">
                    <span class="ppe-value">BDT <?= number_format($row['sale_price'],2); ?></span>
                    <?php if($can_edit_sale_price){ ?><button type="button" class="btn btn-link btn-sm p-0 ml-1 product-price-edit" data-id="<?= (int)$row['id']; ?>" data-price="<?= htmlspecialchars(number_format((float)$row['sale_price'], 2, '.', '')); ?>" title="Change sale price" aria-label="Change sale price of <?= htmlspecialchars($row['product_name'], ENT_QUOTES, 'UTF-8'); ?>"><i class="fas fa-pen"></i></button><?php } ?>
                </td>

                <?php if($show_expired_on){ ?>
                    <td><?= htmlspecialchars(app_date($row['expired_on'] ?? '')); ?></td>
                <?php } ?>

                <?php // Stock: of the place chosen (Multi Branch: All Branch or one branch). ?>
                <?php
                // Pointer on the stock: every branch's stock (Multi Branch).
                $row_branch_title = '';
                if (!empty($multi_branch) && $row['category_type'] !== 'non_stock') {
                    $row_branch_lines = [];
                    $row_branch_qty = $product_branch_stock[(int)$row['id']] ?? [];
                    foreach (($product_branch_names ?? []) as $pbs_branch_id => $pbs_branch_name) {
                        if (isset($row_branch_qty[$pbs_branch_id])) $row_branch_lines[] = $pbs_branch_name . ': ' . rtrim(rtrim(number_format($row_branch_qty[$pbs_branch_id], 2, '.', ','), '0'), '.');
                    }
                    $row_branch_title = $row_branch_lines ? implode("\n", $row_branch_lines) : 'No stock in any branch';
                }
                ?>
                <td class="all-branch-stock-column"<?= $row_branch_title !== '' ? ' title="' . htmlspecialchars($row_branch_title) . '" style="cursor:help"' : ''; ?>>
                    <?= $row['category_type'] === 'non_stock' ? 'Not tracked' : number_format($row['current_stock'], 0); ?>
                    <?php
                    $variant_order = $variants_enabled
                        ? array_unique(array_merge(product_variant_names($conn, (int)$row['id'], $user_id), array_keys($variant_quantities)))
                        : [];
                    $variant_parts = [];
                    foreach($variant_order as $variant_name){
                        if(array_key_exists($variant_name, $variant_quantities)){
                            $variant_parts[] = htmlspecialchars($variant_name) . ': ' . number_format($variant_quantities[$variant_name], 0);
                        }
                    }
                    ?>
                    <?php if($variant_parts){ ?><small class="d-block text-muted"><?= implode(' || ', $variant_parts); ?></small><?php } ?>
                </td>


                <td>

                    <?php if($row['status']=='active' && $can_share_hide){
                        // Status on the shared list: Active, Hide, Hot Sale or New Arrival (click to choose).
                        // Several tags can be on at once ("offer,hot"); the page's script draws one badge each.
                        $share_row_tags = product_share_tags($row['share_tag'] ?? '');
                        $share_status = (int)($row['share_hidden'] ?? 0) === 1 ? 'hide' : ($share_row_tags ? implode(',', $share_row_tags) : 'active');
                        $share_badges = ['active' => ['Active', 'badge-success'], 'hide' => ['Hide', 'badge-secondary'], 'hot' => ['Hot Sale', 'badge-danger'], 'new' => ['New Arrival', 'badge-primary'], 'offer' => ['Offered', 'badge-warning'], 'best' => ['Best Selling', 'bg-purple text-white'], 'soon' => ['Coming Soon', 'badge-info']]; ?>

                        <button type="button" class="border-0 bg-transparent p-0 product-share-toggle" data-product-id="<?= (int)$row['id']; ?>" data-status="<?= htmlspecialchars($share_status); ?>" title="Status on the shared Product List. Click to change it." style="cursor:pointer"><?php foreach(($share_row_tags && $share_status !== 'hide' ? $share_row_tags : [$share_status]) as $share_key){ ?><span class="badge mr-1 mb-1 <?= $share_badges[$share_key][1]; ?>"><?= $share_badges[$share_key][0]; ?></span><?php } ?><i class="fas fa-caret-down text-muted"></i></button>

                    <?php } elseif($row['status']=='active'){ ?>

                        <span class="badge badge-success">
                            Active
                        </span>

                    <?php } else { ?>

                        <span class="badge <?= $row['status'] === 'hidden' ? 'badge-dark' : 'badge-danger'; ?>">
                            <?= $row['status'] === 'hidden' ? 'Hidden' : 'Inactive'; ?>
                        </span>

                    <?php } ?>

                </td>

                <?php if(manager_can_modify() && stock_can_manage_warehouse($conn)){ ?>
                <td class="product-action-column">

                    <?php if(!$product_has_transactions || $product_edit_always){ ?>
                        <a
                            href="edit.php?id=<?= $row['id']; ?>"
                            class="btn btn-warning btn-sm"
                            title="<?= $product_has_transactions ? 'Edit Product (category, purchase price and opening stock are locked)' : 'Edit Product' ?>">

                            <i class="fas fa-edit"></i>

                        </a>

                    <?php }else{ ?>
                        <button
                            type="button"
                            class="btn btn-warning btn-sm"
                            disabled
                            title="This product is locked because it already has transactions.">

                            <i class="fas fa-edit"></i>

                        </button>
                    <?php } ?>

                    <?php // This product's own sale report (this year; the dates can be changed there). ?>
                    <a
                        href="../reports/product_sales_report.php?<?= htmlspecialchars(http_build_query(['from_date' => date('Y-01-01'), 'to_date' => date('Y-m-d'), 'product_id' => (int)$row['id'], 'range' => 'This Year'] + (!empty($filter_branch_id) ? ['branch_id' => (int)$filter_branch_id] : []))); ?>"
                        class="btn btn-info btn-sm"
                        title="Sales Report of this product">

                        <i class="fas fa-chart-line"></i>

                    </a>

                    <?php if(!$product_has_transactions){ ?>
                        <button type="button"
                            data-product-id="<?= (int)$row['id']; ?>"
                            class="btn btn-danger btn-sm product-delete"
                            title="Delete Product">

                            <i class="fas fa-trash"></i>

                        </button>
                    <?php }else{ ?>
                        <button
                            type="button"
                            class="btn btn-danger btn-sm"
                            disabled
                            title="This product is locked because it already has transactions.">

                            <i class="fas fa-trash"></i>

                        </button>
                    <?php } ?>

                </td>
                <?php } ?>

            </tr>
