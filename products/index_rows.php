<?php
/*
 * One row of the Products list (products/index.php): included for every product of the page
 * shown at first (the first rows) and of each later part loaded in the background
 * (index.php?rows_offset=…). Uses index.php's variables ($row, $conn, $user_id, …).
 */
?>

            <?php
            $product_has_transactions = product_has_transactions($conn, (int)$row['id'], $user_id);
            $variant_stock_stmt = mysqli_prepare(
                $conn,
                'SELECT variant_name, COALESCE(SUM(remaining_quantity),0) AS quantity
                 FROM stock_batches
                 WHERE product_id=? AND user_id=? AND branch_id=? AND variant_name<>\'\'
                 GROUP BY variant_name ORDER BY variant_name'
            );
            mysqli_stmt_bind_param($variant_stock_stmt, 'iii', $row['id'], $user_id, $stock_branch_id);
            mysqli_stmt_execute($variant_stock_stmt);
            $variant_stocks = mysqli_stmt_get_result($variant_stock_stmt);
            $variant_quantities = [];
            while($variant_stock = mysqli_fetch_assoc($variant_stocks)){
                $variant_quantities[$variant_stock['variant_name']] = $variant_stock['quantity'];
            }
            mysqli_stmt_close($variant_stock_stmt);
            $total_variant_quantities = [];

            if($multi_branch){
                $total_variant_stock_stmt = mysqli_prepare(
                    $conn,
                    'SELECT variant_name, COALESCE(SUM(remaining_quantity),0) AS quantity
                     FROM stock_batches
                     WHERE product_id=? AND user_id=? AND variant_name<>\'\'
                     GROUP BY variant_name'
                );
                mysqli_stmt_bind_param($total_variant_stock_stmt, 'ii', $row['id'], $user_id);
                mysqli_stmt_execute($total_variant_stock_stmt);
                $total_variant_stocks = mysqli_stmt_get_result($total_variant_stock_stmt);

                while($total_variant_stock = mysqli_fetch_assoc($total_variant_stocks)){
                    $total_variant_quantities[$total_variant_stock['variant_name']] = $total_variant_stock['quantity'];
                }

                mysqli_stmt_close($total_variant_stock_stmt);
            }
            ?>

            <tr>
                <?php if($product_photos_enabled){ ?><td><button type="button" class="product-photo-preview" data-photo-src="<?= htmlspecialchars(product_image_url($conn, $row['photo_path'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>" data-photo-alt="<?= htmlspecialchars($row['product_name'], ENT_QUOTES, 'UTF-8'); ?>" title="Click to view larger photo"><img src="<?= htmlspecialchars(product_image_url($conn, $row['photo_path'] ?? '')); ?>" alt="<?= htmlspecialchars($row['product_name']); ?>" style="width:46px;height:46px;object-fit:cover;border-radius:4px"></button></td><?php } ?>

                <td class="product-name-column<?= !$product_photos_enabled ? ' inventory-product-column' : '' ?>">
                    <?= htmlspecialchars($row['product_name']); ?>
                </td>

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
                    <?= product_purchase_details_list_html($product_purchase_details[(int)$row['id']] ?? null); ?>
                </td>

                <td class="sale-price-column">
                    <span class="ppe-value">BDT <?= number_format($row['sale_price'],2); ?></span>
                    <?php if($can_edit_sale_price){ ?><button type="button" class="btn btn-link btn-sm p-0 ml-1 product-price-edit" data-id="<?= (int)$row['id']; ?>" data-price="<?= htmlspecialchars(number_format((float)$row['sale_price'], 2, '.', '')); ?>" title="Change sale price" aria-label="Change sale price of <?= htmlspecialchars($row['product_name'], ENT_QUOTES, 'UTF-8'); ?>"><i class="fas fa-pen"></i></button><?php } ?>
                </td>

                <?php if($multi_branch){ ?>
                    <?php // Branch Stock: every branch except the Main Warehouse (Total Stock − Warehouse Stock). ?>
                    <td class="branch-stock-column">
                        <?php if($row['category_type'] === 'non_stock'){ ?>
                            Not tracked
                        <?php }else{ ?>
                            <?= number_format(max(0, (float)$row['total_stock'] - (float)$row['current_stock']), 0); ?>
                            <?php
                            $branch_variant_parts = [];
                            $branch_variant_order = $variants_enabled
                                ? array_unique(array_merge(product_variant_names($conn, (int)$row['id'], $user_id), array_keys($total_variant_quantities)))
                                : [];
                            foreach($branch_variant_order as $variant_name){
                                $branch_quantity = (float)($total_variant_quantities[$variant_name] ?? 0) - (float)($variant_quantities[$variant_name] ?? 0);
                                if($branch_quantity > 0){
                                    $branch_variant_parts[] = htmlspecialchars($variant_name) . ': ' . number_format($branch_quantity, 0);
                                }
                            }
                            ?>
                            <?php if($branch_variant_parts){ ?><small class="d-block text-muted"><?= implode(' || ', $branch_variant_parts); ?></small><?php } ?>
                        <?php } ?>
                    </td>
                <?php } ?>

                <?php if($show_expired_on){ ?>
                    <td><?= htmlspecialchars(app_date($row['expired_on'] ?? '')); ?></td>
                <?php } ?>

                <td>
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

                <?php if($multi_branch){ ?>
                    <td class="all-branch-stock-column">
                        <?= $row['category_type'] === 'non_stock' ? 'Not tracked' : number_format($row['total_stock'], 0); ?>
                        <?php
                        $total_variant_order = $variants_enabled
                            ? array_unique(array_merge(
                                product_variant_names($conn, (int)$row['id'], $user_id),
                                array_keys($total_variant_quantities)
                            ))
                            : [];
                        $total_variant_parts = [];
                        foreach($total_variant_order as $variant_name){
                            if(array_key_exists($variant_name, $total_variant_quantities)){
                                $total_variant_parts[] = htmlspecialchars($variant_name) . ': '
                                    . number_format($total_variant_quantities[$variant_name], 0);
                            }
                        }
                        ?>
                        <?php if($total_variant_parts){ ?><small class="d-block text-muted"><?= implode(' || ', $total_variant_parts); ?></small><?php } ?>
                    </td>
                <?php } ?>

                <td>

                    <?php if($row['status']=='active' && $can_share_hide){
                        // Status on the shared list: Active, Hide, Hot Sale or New Arrival (click to choose).
                        $share_status = (int)($row['share_hidden'] ?? 0) === 1 ? 'hide' : (in_array($row['share_tag'] ?? '', ['hot', 'new', 'offer', 'soon'], true) ? $row['share_tag'] : 'active');
                        $share_badges = ['active' => ['Active', 'badge-success'], 'hide' => ['Hide', 'badge-secondary'], 'hot' => ['Hot Sale', 'badge-danger'], 'new' => ['New Arrival', 'badge-primary'], 'offer' => ['Offered', 'badge-warning'], 'soon' => ['Coming Soon', 'badge-info']]; ?>

                        <button type="button" class="badge border-0 product-share-toggle <?= $share_badges[$share_status][1]; ?>" data-product-id="<?= (int)$row['id']; ?>" data-status="<?= $share_status; ?>" title="Status on the shared Product List. Click to change it." style="cursor:pointer"><?= $share_badges[$share_status][0]; ?> <i class="fas fa-caret-down ml-1"></i></button>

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
