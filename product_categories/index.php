<?php

require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/product_category_helper.php';

if(($_SESSION['company_type'] ?? '') === 'Restaurant & Cafe'){
    require_once '../restaurant/categories_index.php';
    exit;
}

$user_id = $_SESSION['user_id'];
$variants_enabled = product_variants_enabled($conn, $user_id);
$is_inventory_sales = normalize_company_type($_SESSION['company_type'] ?? '') === 'Stock Product';

ensure_fifo_only_product_categories($conn, $user_id);
ensure_product_variant_schema($conn);
ensure_product_subcategory_schema($conn);

$sql = "SELECT *
        FROM product_categories
        WHERE user_id=?
        ORDER BY id ASC";

$stmt = mysqli_prepare($conn,$sql);

mysqli_stmt_bind_param(
    $stmt,
    "i",
    $user_id
);

mysqli_stmt_execute($stmt);

$result = mysqli_stmt_get_result($stmt);

require_once '../includes/header.php';
require_once '../includes/navbar.php';
require_once '../includes/sidebar.php';

?>

<div class="card">

    <div class="card-header">

        <h3 class="card-title">

            <i class="fas fa-tags mr-2"></i>

            Product Categories

        </h3>

        <?php if(manager_can_modify()){ ?>

        <div class="card-tools">

            <a
                href="create.php" id="category-add-open"
                class="btn btn-primary btn-sm">

                <i class="fas fa-plus"></i>

                Add Category

            </a>

        </div>

        <?php } ?>

    </div>

    <div class="card-body">

        <table
            id="example1"
            class="table table-bordered table-striped">

            <thead>

            <tr>

                <th>Category Name</th>
                <th>Sub Cat.</th>
                <?php if($variants_enabled){ ?><th>Variants</th><?php } ?>
                <th>Status</th>
                <th<?= $is_inventory_sales ? ' class="inventory-sales-fit-cell"' : '' ?>>Created</th>
                <?php if(manager_can_modify()){ ?>
                    <th<?= $is_inventory_sales ? ' class="inventory-sales-fit-cell"' : ' width="150"' ?>>Action</th>
                <?php } ?>

            </tr>

            </thead>

            <tbody>

            <?php while($row = mysqli_fetch_assoc($result)){ ?>

            <tr>

                <td><?= htmlspecialchars($row['category_name']); ?>
                    <?php if (($_SESSION['company_type'] ?? '') === 'Restaurant & Cafe') { ?>
                    <div class="small text-muted"><?= htmlspecialchars(product_category_type_label($row['category_type'])); ?></div>
                    <?php } ?>
                </td>
                <td><?= htmlspecialchars($row['sub_category'] ?: '-'); ?></td>
                <?php if($variants_enabled){ ?><td><?= htmlspecialchars($row['variant_options'] ?: '-'); ?></td><?php } ?>

                <td>

                    <?php if($row['status']=='active'){ ?>

                        <span class="badge badge-success">

                            Active

                        </span>

                    <?php } else { ?>

                        <span class="badge badge-danger">

                            Inactive

                        </span>

                    <?php } ?>

                </td>

                <td<?= $is_inventory_sales ? ' class="inventory-sales-fit-cell"' : '' ?>><?= !empty($row['created_at']) ? date('d-m-Y', strtotime($row['created_at'])) : '-'; ?></td>

                <?php if(manager_can_modify()){ ?>
                <td<?= $is_inventory_sales ? ' class="inventory-sales-fit-cell"' : '' ?>>

                    <a
                        href="edit.php?id=<?= $row['id']; ?>"
                        class="btn btn-warning btn-sm">

                        <i class="fas fa-edit"></i>

                    </a>

                    <?php if(product_category_has_usage($conn, $row['id'], $user_id)){ ?>

                        <span class="text-muted small ml-1">In use</span>

                    <?php } else { ?>

                    <a
                        href="delete.php?id=<?= $row['id']; ?>"
                        class="btn btn-danger btn-sm"
                        onclick="return confirm('Delete this category?')">

                        <i class="fas fa-trash"></i>

                    </a>

                    <?php } ?>

                </td>
                <?php } ?>

            </tr>

            <?php } ?>

            </tbody>

        </table>

    </div>

</div>

<?php if($is_inventory_sales){ ?>
<style>
#example1 .inventory-sales-fit-cell { width: 1%; white-space: nowrap; }
</style>
<?php } ?>

<?php
require_once '../includes/footer.php';
?>
<?php // Add opens the create form in a popup here, as on the Vendor list. ?>
<script src="<?= htmlspecialchars(app_path('assets/js/modal_create.js') . '?v=' . @filemtime(dirname(__DIR__) . '/assets/js/modal_create.js')); ?>"></script>
<script>if (window.ModalCreate) ModalCreate.bind('#category-add-open', {url: 'create.php', title: 'Add Category', focus: '[name=category_name]'});</script>

