<?php

function reserved_expense_category_names()
{
    return [
        'Salary',
        'Bonus',
        'Incentive',
        'Supplier Payment',
        // Staff "Others" payments (Other Payments page). Not "Others", so a company's own
        // "Others" expense category is never taken over or hidden.
        'Staff Others',
    ];
}

function expense_category_is_reserved($category_name)
{
    return in_array(trim((string)$category_name), reserved_expense_category_names(), true);
}

function ensure_expense_support_tables($conn, $user_id)
{
    ensure_expense_column($conn, 'staff_id', "ALTER TABLE expenses ADD COLUMN staff_id BIGINT UNSIGNED NULL AFTER category_id");
    ensure_expense_index($conn, 'idx_expenses_staff', "ALTER TABLE expenses ADD INDEX idx_expenses_staff (staff_id)");
    ensure_expense_column($conn, 'source_type', "ALTER TABLE expenses ADD COLUMN source_type VARCHAR(40) NULL AFTER note");
    ensure_expense_column($conn, 'source_id', "ALTER TABLE expenses ADD COLUMN source_id BIGINT UNSIGNED NULL AFTER source_type");
    ensure_expense_index($conn, 'idx_expenses_source', "ALTER TABLE expenses ADD INDEX idx_expenses_source (user_id, source_type, source_id)");
    ensure_expense_column($conn, 'approval_status', "ALTER TABLE expenses ADD COLUMN approval_status VARCHAR(20) NOT NULL DEFAULT 'approved' AFTER source_id");
    ensure_expense_column($conn, 'created_by', "ALTER TABLE expenses ADD COLUMN created_by BIGINT UNSIGNED NULL AFTER approval_status");
    ensure_expense_column($conn, 'approved_by', "ALTER TABLE expenses ADD COLUMN approved_by BIGINT UNSIGNED NULL AFTER created_by");
    ensure_expense_column($conn, 'approved_at', "ALTER TABLE expenses ADD COLUMN approved_at DATETIME NULL AFTER approved_by");
    ensure_expense_column($conn, 'receiver_type', "ALTER TABLE expenses ADD COLUMN receiver_type VARCHAR(20) NULL AFTER staff_id");
    ensure_category_column($conn, 'is_hidden', "ALTER TABLE categories ADD COLUMN is_hidden TINYINT(1) NOT NULL DEFAULT 0 AFTER category_name");

    ensure_reserved_expense_categories($conn, $user_id);
}

/**
 * Expense receiver list, by who is logged in:
 * - Admin: "Admin" first, then the staff list (Head Office: every active staff;
 *   another branch: that branch's staff who have an active login).
 * - Staff login: every active staff of the branch the expense belongs to.
 */
function expense_receiver_scope_sql($conn, $user_id, $branch_id)
{
    $user_id = (int)$user_id;
    $branch_id = (int)$branch_id;
    $scope = "s.user_id={$user_id} AND s.status='active'";

    $multi_branch = function_exists('company_multi_branch_enabled') && company_multi_branch_enabled($conn, $user_id);
    $is_head_office = true;
    if ($branch_id > 0) {
        $stmt = mysqli_prepare($conn, 'SELECT is_head_office FROM branches WHERE id=? AND user_id=? LIMIT 1');
        mysqli_stmt_bind_param($stmt, 'ii', $branch_id, $user_id);
        mysqli_stmt_execute($stmt);
        $branch = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
        mysqli_stmt_close($stmt);
        $is_head_office = !$branch || (int)$branch['is_head_office'] === 1;
    }

    if (is_manager_user()) {
        if (!$multi_branch || $branch_id <= 0) {
            return $scope;
        }
        // Head Office also owns staff saved before branches existed (no branch set).
        return $scope . ($is_head_office
            ? " AND (s.branch_id={$branch_id} OR s.branch_id IS NULL OR s.branch_id=0)"
            : " AND s.branch_id={$branch_id}");
    }

    if (!$is_head_office) {
        // Access Management stores the assigned branch on the linked staff record.
        $scope .= " AND s.branch_id={$branch_id}"
            . " AND EXISTS (SELECT 1 FROM users u WHERE u.owner_id=s.user_id AND u.staff_id=s.id AND u.role='manager' AND u.status='active')";
    }
    return $scope;
}

function expense_receiver_can_pick_admin()
{
    return is_admin_user();
}

function expense_receiver_label($row)
{
    if (($row['receiver_type'] ?? '') === 'admin') {
        return 'Admin';
    }
    if (!empty($row['staff_name'])) {
        return $row['staff_name'] . (!empty($row['staff_code']) ? ' (' . $row['staff_code'] . ')' : '');
    }
    return '';
}

function ensure_expense_column($conn, $column, $alter_sql)
{
    ensure_table_column($conn, 'expenses', $column, $alter_sql);
}

function ensure_category_column($conn, $column, $alter_sql)
{
    ensure_table_column($conn, 'categories', $column, $alter_sql);
}

function ensure_table_column($conn, $table, $column, $alter_sql)
{
    $result = mysqli_query($conn, "SHOW COLUMNS FROM `{$table}` LIKE '" . mysqli_real_escape_string($conn, $column) . "'");
    if($result && mysqli_num_rows($result) > 0){
        return;
    }

    if(!mysqli_query($conn, $alter_sql)){
        throw new Exception("Database update failed for {$table}.{$column}: " . mysqli_error($conn));
    }
}

function ensure_expense_index($conn, $index_name, $alter_sql)
{
    $result = mysqli_query($conn, "SHOW INDEX FROM expenses WHERE Key_name='" . mysqli_real_escape_string($conn, $index_name) . "'");
    if($result && mysqli_num_rows($result) > 0){
        return;
    }

    if(!mysqli_query($conn, $alter_sql)){
        throw new Exception("Database index update failed for expenses.{$index_name}: " . mysqli_error($conn));
    }
}

function ensure_reserved_expense_categories($conn, $user_id)
{
    foreach(reserved_expense_category_names() as $category_name){
        $stmt = mysqli_prepare(
            $conn,
            "SELECT id
             FROM categories
             WHERE user_id=?
             AND category_name=?
             LIMIT 1"
        );
        mysqli_stmt_bind_param($stmt, 'is', $user_id, $category_name);
        mysqli_stmt_execute($stmt);
        $result = mysqli_stmt_get_result($stmt);
        $row = $result ? mysqli_fetch_assoc($result) : null;

        if($row){
            $update_stmt = mysqli_prepare(
                $conn,
                "UPDATE categories
                 SET status='active', is_hidden=1
                 WHERE id=?
                 AND user_id=?"
            );
            $category_id = (int)$row['id'];
            mysqli_stmt_bind_param($update_stmt, 'ii', $category_id, $user_id);
            mysqli_stmt_execute($update_stmt);
            continue;
        }

        $insert_stmt = mysqli_prepare(
            $conn,
            "INSERT INTO categories (user_id, category_name, status, is_hidden)
             VALUES (?, ?, 'active', 1)"
        );
        mysqli_stmt_bind_param($insert_stmt, 'is', $user_id, $category_name);
        mysqli_stmt_execute($insert_stmt);
    }
}

function reserved_expense_category_id($conn, $user_id, $category_name)
{
    ensure_reserved_expense_categories($conn, $user_id);

    $stmt = mysqli_prepare(
        $conn,
        "SELECT id
         FROM categories
         WHERE user_id=?
         AND category_name=?
         LIMIT 1"
    );
    mysqli_stmt_bind_param($stmt, 'is', $user_id, $category_name);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    $row = $result ? mysqli_fetch_assoc($result) : null;

    return (int)($row['id'] ?? 0);
}

function reserved_expense_category_name_from_entry_type($entry_type)
{
    $map = [
        'salary' => 'Salary',
        'bonus' => 'Bonus',
        'incentive' => 'Incentive',
        'others' => 'Staff Others',
    ];

    $entry_type = strtolower(trim((string)$entry_type));

    if(isset($map[$entry_type])){
        return $map[$entry_type];
    }

    return function_exists('staff_ledger_type_label')
        ? staff_ledger_type_label($entry_type)
        : ucwords(str_replace('_', ' ', $entry_type));
}

/**
 * Adds an accounting row for a supplier-related payment. The caller has
 * already debited the wallet, so this function never creates another wallet
 * transaction or changes the wallet balance.
 */
// $one_per_wallet: a Multi-wallet payment records one expense per wallet for the same source.
function record_supplier_payment_expense($conn, $user_id, $wallet_id, $amount, $txn_date, $note, $source_type, $source_id, $one_per_wallet = false)
{
    $user_id = (int)$user_id;
    $wallet_id = (int)$wallet_id;
    $amount = (float)$amount;
    $source_id = (int)$source_id;
    $source_type = trim((string)$source_type);

    if($amount <= 0 || $wallet_id <= 0 || $source_id <= 0 || !in_array($source_type, ['purchase_payment', 'supplier_payment'], true)){
        return 0;
    }

    ensure_expense_support_tables($conn, $user_id);

    $existing_stmt = mysqli_prepare(
        $conn,
        "SELECT id FROM expenses
         WHERE user_id=? AND source_type=? AND source_id=?
         LIMIT 1"
    );
    mysqli_stmt_bind_param($existing_stmt, 'isi', $user_id, $source_type, $source_id);
    mysqli_stmt_execute($existing_stmt);
    $existing = mysqli_fetch_assoc(mysqli_stmt_get_result($existing_stmt));

    if($existing && !$one_per_wallet){
        return (int)$existing['id'];
    }

    $category_id = reserved_expense_category_id($conn, $user_id, 'Supplier Payment');
    if($category_id <= 0){
        throw new Exception('Supplier Payment expense category could not be created.');
    }

    $txn_no = function_exists('generate_short_unique_txn_no')
        ? generate_short_unique_txn_no($conn, 'EXP', 'expenses')
        : 'EXP-' . date('ymdHis') . '-' . $source_id;
    $staff_id = 0;
    $approval_status = 'approved';
    $approved_at = date('Y-m-d H:i:s');

    $insert_stmt = mysqli_prepare(
        $conn,
        "INSERT INTO expenses
         (branch_id, txn_no, user_id, wallet_id, category_id, staff_id, txn_date, amount, note, source_type, source_id, approval_status, created_by, approved_by, approved_at)
         VALUES ((SELECT branch_id FROM wallets WHERE id=" . (int)$wallet_id . " AND user_id=" . (int)$user_id . "), ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
    );
    $bind_types = 's' . str_repeat('i', 4) . 's' . 'd' . 's' . 's' . 'i' . 's' . str_repeat('i', 2) . 's';
    mysqli_stmt_bind_param(
        $insert_stmt,
        $bind_types,
        $txn_no,
        $user_id,
        $wallet_id,
        $category_id,
        $staff_id,
        $txn_date,
        $amount,
        $note,
        $source_type,
        $source_id,
        $approval_status,
        $user_id,
        $user_id,
        $approved_at
    );

    if(!mysqli_stmt_execute($insert_stmt)){
        throw new Exception(mysqli_stmt_error($insert_stmt));
    }

    return (int)mysqli_insert_id($conn);
}
