<?php
/*
 * Balance Sheet module (every company type except Car Parking; whole company).
 *
 * Profit follows each type's Profit Report rules (balance_sheet_mode):
 *   stock   (Inventory & Sales, Fashion): sales − purchase price of the goods sold; stock is an asset.
 *   travel  (Travel Agency): bookings − vendor cost − agent commission; client dues and
 *           unpaid commission are counted.
 *   general (Housing, Restaurant and the rest): purchases are expenses (unpaid ones too).
 *
 *   Assets      = cash in wallets + stock (FIFO cost) + customer dues + fixed assets (book value)
 *   Liabilities = supplier dues + customer advances + loans still owed
 *   Equity      = starting capital + capital added later − owner withdrawals + profit so far
 *
 * The app is not double-entry, so the two sides can differ (for example after a manual
 * wallet change or damaged stock); the difference is shown, never hidden.
 *
 * Money In entries carry a type: capital (owner money) or other income (counts as profit).
 * Loans and fixed assets are kept here; their wallet movements are normal transactions.
 */

require_once __DIR__ . '/wallet_helper.php';
require_once __DIR__ . '/transaction_helper.php';

function balance_sheet_company_type($conn, $company_id)
{
    if (!function_exists('project_package_company_type')) {
        require_once __DIR__ . '/project_package_helper.php';
    }
    return (string)project_package_company_type($conn, (int)$company_id);
}

function balance_sheet_enabled($conn, $company_id)
{
    return (int)$company_id > 0 && balance_sheet_company_type($conn, $company_id) !== 'Car Parking';
}

function balance_sheet_mode($conn, $company_id)
{
    $type = balance_sheet_company_type($conn, $company_id);
    if (in_array($type, ['Stock Product', 'Fashion house'], true)) return 'stock';
    if ($type === 'Travel Agency') return 'travel';
    return 'general';
}

// Pages of the module: only admins (and staff with the Wallets permission) of an eligible company.
function balance_sheet_require_access($conn)
{
    $company_id = (int)($_SESSION['user_id'] ?? 0);
    $allowed = $company_id > 0 && !is_super_admin_user() && balance_sheet_enabled($conn, $company_id)
        // Company accounts: the administrator only, not staff logins.
        && is_admin_user();
    if (!$allowed) {
        header('Location: ' . app_path('dashboard.php?error=' . rawurlencode('Balance Sheet is not available for this company.')));
        exit;
    }
}

function balance_sheet_schema($conn)
{
    static $done = false;
    if ($done) return;
    $done = true;

    // Transaction types are free text (loan_received, loan_payment, fixed_asset).
    $type = mysqli_fetch_assoc(mysqli_query($conn, "SHOW COLUMNS FROM transactions LIKE 'transaction_type'"));
    if ($type && stripos((string)$type['Type'], 'enum(') === 0) {
        mysqli_query($conn, "ALTER TABLE transactions MODIFY transaction_type VARCHAR(50) NOT NULL");
    }

    $money_type = mysqli_query($conn, "SHOW COLUMNS FROM money_ins LIKE 'money_type'");
    if ($money_type && mysqli_num_rows($money_type) === 0) {
        // Every earlier Money In counts as capital.
        mysqli_query($conn, "ALTER TABLE money_ins ADD COLUMN money_type VARCHAR(20) NOT NULL DEFAULT 'capital' AFTER amount");
    }

    mysqli_query($conn, "CREATE TABLE IF NOT EXISTS balance_sheet_settings (
        user_id BIGINT UNSIGNED PRIMARY KEY,
        start_date DATE NULL,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    mysqli_query($conn, "CREATE TABLE IF NOT EXISTS company_loans (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        user_id BIGINT UNSIGNED NOT NULL,
        loan_no VARCHAR(50) NOT NULL,
        lender_name VARCHAR(150) NOT NULL,
        lender_phone VARCHAR(50) NULL,
        loan_date DATE NOT NULL,
        amount DECIMAL(15,2) NOT NULL,
        wallet_id BIGINT UNSIGNED NOT NULL,
        note VARCHAR(500) NULL,
        created_by BIGINT UNSIGNED NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        KEY idx_company_loans_user (user_id, loan_date)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    mysqli_query($conn, "CREATE TABLE IF NOT EXISTS company_loan_payments (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        user_id BIGINT UNSIGNED NOT NULL,
        loan_id BIGINT UNSIGNED NOT NULL,
        payment_no VARCHAR(50) NOT NULL,
        payment_date DATE NOT NULL,
        amount DECIMAL(15,2) NOT NULL,
        wallet_id BIGINT UNSIGNED NOT NULL,
        note VARCHAR(500) NULL,
        created_by BIGINT UNSIGNED NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        KEY idx_company_loan_payments_loan (user_id, loan_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    mysqli_query($conn, "CREATE TABLE IF NOT EXISTS company_fixed_assets (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        user_id BIGINT UNSIGNED NOT NULL,
        asset_no VARCHAR(50) NOT NULL,
        asset_name VARCHAR(150) NOT NULL,
        category VARCHAR(100) NULL,
        purchase_date DATE NOT NULL,
        cost DECIMAL(15,2) NOT NULL,
        depreciation_rate DECIMAL(6,2) NOT NULL DEFAULT 0,
        wallet_id BIGINT UNSIGNED NULL,
        note VARCHAR(500) NULL,
        created_by BIGINT UNSIGNED NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        KEY idx_company_fixed_assets_user (user_id, purchase_date)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function balance_sheet_money_types()
{
    return ['capital' => 'Capital (Owner Investment)', 'other_income' => 'Other Income'];
}

function balance_sheet_start_date($conn, $company_id)
{
    balance_sheet_schema($conn);
    $row = mysqli_fetch_assoc(mysqli_query($conn, 'SELECT start_date FROM balance_sheet_settings WHERE user_id=' . (int)$company_id));
    return (string)($row['start_date'] ?? '');
}

function balance_sheet_save_start_date($conn, $company_id, $start_date)
{
    balance_sheet_schema($conn);
    $value = $start_date === '' ? null : $start_date;
    $stmt = mysqli_prepare($conn, 'INSERT INTO balance_sheet_settings (user_id, start_date) VALUES (?, ?) ON DUPLICATE KEY UPDATE start_date=VALUES(start_date)');
    mysqli_stmt_bind_param($stmt, 'is', $company_id, $value);
    return mysqli_stmt_execute($stmt);
}

// Book value of a fixed asset on a date: cost less straight-line depreciation (yearly %).
function balance_sheet_asset_values($asset, $on_date = null)
{
    $on_date = $on_date ?: date('Y-m-d');
    $cost = (float)$asset['cost'];
    $rate = max(0, (float)$asset['depreciation_rate']);
    $days = max(0, (int)floor((strtotime($on_date) - strtotime((string)$asset['purchase_date'])) / 86400));
    $depreciation = min($cost, round($cost * $rate / 100 * $days / 365, 2));
    return ['cost' => $cost, 'depreciation' => $depreciation, 'book_value' => round($cost - $depreciation, 2)];
}

function balance_sheet_scalar($conn, $sql)
{
    try {
        $result = mysqli_query($conn, $sql);
        $row = $result ? mysqli_fetch_row($result) : null;
        return (float)($row[0] ?? 0);
    } catch (Throwable $e) {
        return 0.0;
    }
}

function balance_sheet_table_exists($conn, $table)
{
    $result = mysqli_query($conn, "SHOW TABLES LIKE '" . mysqli_real_escape_string($conn, $table) . "'");
    return $result && mysqli_num_rows($result) > 0;
}

/**
 * Every figure of the balance sheet, today, for the whole company (all branches).
 * The profit and the starting figures are counted from the first record up to today.
 */
function balance_sheet_data($conn, $company_id)
{
    balance_sheet_schema($conn);
    $uid = (int)$company_id;
    $today = date('Y-m-d');
    $start_date = balance_sheet_start_date($conn, $uid);
    $mode = balance_sheet_mode($conn, $uid);
    $travel = $mode === 'travel' && balance_sheet_table_exists($conn, 'travel_bookings');
    if ($travel) {
        require_once __DIR__ . '/travel_booking_helper.php';
        $travel = travel_booking_schema($conn);
    }

    // ---- Assets
    $cash = balance_sheet_scalar($conn, "SELECT COALESCE(SUM(balance),0) FROM wallets WHERE user_id={$uid}");
    $wallets = [];
    $result = mysqli_query($conn, "SELECT wallet_name, SUM(balance) AS balance FROM wallets WHERE user_id={$uid} GROUP BY wallet_name HAVING ABS(SUM(balance)) > 0.004 ORDER BY wallet_name");
    while ($result && ($row = mysqli_fetch_assoc($result))) $wallets[] = $row;
    // Stock is an asset only where its purchase price is the cost of what is sold.
    $stock = $mode === 'stock'
        ? balance_sheet_scalar($conn, "SELECT COALESCE(SUM(remaining_quantity * unit_cost),0) FROM stock_batches WHERE user_id={$uid} AND remaining_quantity > 0")
        : 0.0;

    // Customers: what they still owe, and what they paid in advance.
    $customer_sql = "SELECT
            COALESCE(inv.total,0) + COALESCE(od.total,0) - COALESCE(pay.total,0) AS balance
        FROM customers c
        LEFT JOIN (SELECT customer_id, SUM(total_amount) total FROM invoices WHERE user_id={$uid} AND accounting_status='posted' GROUP BY customer_id) inv ON inv.customer_id=c.id
        LEFT JOIN (SELECT customer_id, SUM(amount) total FROM customer_opening_dues WHERE user_id={$uid} GROUP BY customer_id) od ON od.customer_id=c.id
        LEFT JOIN (SELECT customer_id, SUM(amount) total FROM customer_payments WHERE user_id={$uid} GROUP BY customer_id) pay ON pay.customer_id=c.id
        WHERE c.user_id={$uid}";
    $receivable = balance_sheet_scalar($conn, "SELECT COALESCE(SUM(GREATEST(balance,0)),0) FROM ({$customer_sql}) x");
    $customer_advance = balance_sheet_scalar($conn, "SELECT COALESCE(SUM(GREATEST(-balance,0)),0) FROM ({$customer_sql}) x");
    $commission_payable = 0.0;
    if ($travel) {
        // Travel clients: bookings less their payments (negative = advance with us).
        $client_sql = "SELECT b.client_id, SUM(" . travel_effective_price_sql() . ") - COALESCE((SELECT SUM(p.amount) FROM travel_client_payments p WHERE p.user_id={$uid} AND p.client_id=b.client_id),0) AS balance
            FROM travel_bookings b WHERE b.user_id={$uid} GROUP BY b.client_id";
        $receivable += balance_sheet_scalar($conn, "SELECT COALESCE(SUM(GREATEST(balance,0)),0) FROM ({$client_sql}) x");
        $customer_advance += balance_sheet_scalar($conn, "SELECT COALESCE(SUM(GREATEST(-balance,0)),0) FROM ({$client_sql}) x");
        foreach (travel_commission_agents($conn, $uid) as $agent) {
            $commission_payable += max(0, (float)$agent['payable']);
        }
    }

    $assets_list = [];
    $result = mysqli_query($conn, "SELECT * FROM company_fixed_assets WHERE user_id={$uid} ORDER BY purchase_date, id");
    $fixed_cost = $fixed_depreciation = $fixed_book = 0.0;
    while ($result && ($row = mysqli_fetch_assoc($result))) {
        $values = balance_sheet_asset_values($row, $today);
        $fixed_cost += $values['cost'];
        $fixed_depreciation += $values['depreciation'];
        $fixed_book += $values['book_value'];
        $assets_list[] = $row + $values;
    }

    // ---- Liabilities
    $supplier_payable = balance_sheet_scalar($conn, "SELECT COALESCE(SUM(GREATEST(due_amount,0)),0) FROM purchases WHERE user_id={$uid}");
    // Vendors' Previous Due: still owed (an advance paid to a vendor lowers it).
    $opening_vendor_dues = 0.0;
    if (balance_sheet_table_exists($conn, 'supplier_opening_dues')) {
        $supplier_payable += balance_sheet_scalar($conn, "SELECT COALESCE(SUM(due_amount),0) FROM supplier_opening_dues WHERE user_id={$uid}");
        $opening_vendor_dues = balance_sheet_scalar($conn, "SELECT COALESCE(SUM(amount),0) FROM supplier_opening_dues WHERE user_id={$uid}");
    }
    $loans_taken = balance_sheet_scalar($conn, "SELECT COALESCE(SUM(amount),0) FROM company_loans WHERE user_id={$uid}");
    $loans_repaid = balance_sheet_scalar($conn, "SELECT COALESCE(SUM(amount),0) FROM company_loan_payments WHERE user_id={$uid}");
    $loans_owed = $loans_taken - $loans_repaid;

    // ---- Owner's equity
    // Starting capital: what the business began with — stock and customer dues entered as
    // opening figures, and capital Money In up to the start date (all capital when no date).
    $opening_stock = $mode === 'stock'
        ? balance_sheet_scalar($conn, "SELECT COALESCE(SUM(quantity * unit_cost),0) FROM stock_batches WHERE user_id={$uid} AND source_type='product_opening'")
        : 0.0;
    $opening_customer_dues = balance_sheet_scalar($conn, "SELECT COALESCE(SUM(amount),0) FROM customer_opening_dues WHERE user_id={$uid}");
    $capital_where = "user_id={$uid} AND approval_status='approved' AND money_type='capital'";
    $capital_at_start = $start_date !== ''
        ? balance_sheet_scalar($conn, "SELECT COALESCE(SUM(amount),0) FROM money_ins WHERE {$capital_where} AND txn_date <= '" . mysqli_real_escape_string($conn, $start_date) . "'")
        : 0.0;
    $capital_total = balance_sheet_scalar($conn, "SELECT COALESCE(SUM(amount),0) FROM money_ins WHERE {$capital_where}");
    $capital_added = $capital_total - $capital_at_start;
    // Fixed assets the business already owned (not bought from a wallet) were brought in too.
    $opening_assets = balance_sheet_scalar($conn, "SELECT COALESCE(SUM(cost),0) FROM company_fixed_assets WHERE user_id={$uid} AND (wallet_id IS NULL OR wallet_id=0)");
    // What was owed to vendors at the start (their Previous Due) came in as a debt, not capital.
    $starting_capital = $opening_stock + $opening_customer_dues + $opening_assets + $capital_at_start - $opening_vendor_dues;
    // Wallet Cash In/Out: the owner's net withdrawals (cash out less cash in); never profit or expense.
    $withdrawals = 0.0;
    if (balance_sheet_table_exists($conn, 'profit_cash_outs')) {
        $direction_column = mysqli_query($conn, "SHOW COLUMNS FROM profit_cash_outs LIKE 'direction'");
        $withdrawals = $direction_column && mysqli_num_rows($direction_column) > 0
            ? balance_sheet_scalar($conn, "SELECT COALESCE(SUM(CASE WHEN direction='in' THEN -amount ELSE amount END),0) FROM profit_cash_outs WHERE user_id={$uid}")
            : balance_sheet_scalar($conn, "SELECT COALESCE(SUM(amount),0) FROM profit_cash_outs WHERE user_id={$uid}");
    }

    // Profit so far (same rules as the Profit Report for these companies).
    $sales = balance_sheet_scalar($conn, "SELECT COALESCE(SUM(total_amount),0) FROM invoices WHERE user_id={$uid} AND COALESCE(accounting_status,'posted')='posted'");
    if (balance_sheet_table_exists($conn, 'booking_invoices')) {
        $sales += balance_sheet_scalar($conn, "SELECT COALESCE(SUM(bi.amount),0) FROM booking_invoices bi
            LEFT JOIN booking_invoice_types bit ON bit.user_id=bi.user_id AND bit.type_key=bi.invoice_type
            WHERE bi.user_id={$uid} AND bi.status='confirmed' AND COALESCE(bit.behavior,'income')='income'");
    }
    if ($travel) {
        $sales += travel_sales_total($conn, $uid, '1970-01-01', $today);
    }
    $cost_of_sales = 0.0;
    if ($mode === 'stock') {
        $cost_of_sales = balance_sheet_scalar($conn, "SELECT COALESCE(SUM(CASE WHEN ii.cost_amount<>0 THEN ii.cost_amount ELSE ii.quantity*COALESCE(p.purchase_price,0) END),0)
            FROM invoice_items ii JOIN invoices i ON i.id=ii.invoice_id LEFT JOIN products p ON p.id=ii.product_id
            WHERE i.user_id={$uid} AND COALESCE(i.accounting_status,'posted')='posted'");
    } elseif ($travel) {
        // Vendor cost and agent commission of the bookings.
        $cost_of_sales = travel_sales_total($conn, $uid, '1970-01-01', $today, 'cost') + travel_sales_total($conn, $uid, '1970-01-01', $today, 'commission');
    }
    $unpaid_purchases = 0.0;
    if ($mode === 'general') {
        // Purchases are expenses here: the paid part is in the expenses, the unpaid part is added.
        $expenses = balance_sheet_scalar($conn, "SELECT COALESCE(SUM(amount),0) FROM expenses WHERE user_id={$uid} AND approval_status='approved'");
        $unpaid_purchases = balance_sheet_scalar($conn, "SELECT COALESCE(SUM(GREATEST(due_amount,0)),0) FROM purchases WHERE user_id={$uid}");
        $expenses += $unpaid_purchases;
    } elseif ($travel) {
        // Booking vendor bills are counted through the booking cost, so their payments are not
        // expenses; any other purchase is an expense like in the general mode (unpaid ones too).
        $booking_bills = "SELECT purchase_id FROM travel_bookings WHERE user_id={$uid} AND purchase_id>0
            UNION SELECT a.purchase_id FROM travel_booking_adjustments a JOIN travel_bookings b ON b.id=a.booking_id WHERE b.user_id={$uid} AND a.purchase_id>0";
        $expenses = balance_sheet_scalar($conn, "SELECT COALESCE(SUM(amount),0) FROM expenses WHERE user_id={$uid} AND approval_status='approved'
            AND NOT (source_type='purchase_payment' AND source_id IN ({$booking_bills}))
            AND NOT (source_type='supplier_payment' AND source_id IN (SELECT id FROM supplier_payments WHERE user_id={$uid} AND purchase_id IN ({$booking_bills})))");
        $unpaid_purchases = balance_sheet_scalar($conn, "SELECT COALESCE(SUM(GREATEST(due_amount,0)),0) FROM purchases WHERE user_id={$uid} AND id NOT IN ({$booking_bills})");
        $expenses += $unpaid_purchases;
    } else {
        // Stock is counted through its purchase price when sold, so purchase payments are not expenses.
        $expenses = balance_sheet_scalar($conn, "SELECT COALESCE(SUM(amount),0) FROM expenses WHERE user_id={$uid} AND approval_status='approved' AND COALESCE(source_type,'') NOT IN ('purchase_payment','supplier_payment')");
    }
    $staff_costs = balance_sheet_table_exists($conn, 'staff_ledger_entries')
        ? balance_sheet_scalar($conn, "SELECT COALESCE(SUM(amount),0) FROM staff_ledger_entries WHERE user_id={$uid}")
        : 0.0;
    $other_income = balance_sheet_scalar($conn, "SELECT COALESCE(SUM(amount),0) FROM money_ins WHERE user_id={$uid} AND approval_status='approved' AND money_type='other_income'");
    $gross_profit = $sales - $cost_of_sales;
    $net_profit = $gross_profit - $expenses - $staff_costs - $fixed_depreciation + $other_income;

    $total_assets = $cash + $stock + $receivable + $fixed_book;
    $total_liabilities = $supplier_payable + $customer_advance + $commission_payable + $loans_owed;
    $equity = $starting_capital + $capital_added - $withdrawals + $net_profit;
    $difference = round($total_assets - ($total_liabilities + $equity), 2);

    return [
        'date' => $today,
        'start_date' => $start_date,
        'mode' => $mode,
        'assets' => [
            'cash' => $cash, 'wallets' => $wallets, 'stock' => $stock, 'receivable' => $receivable,
            'fixed_cost' => $fixed_cost, 'fixed_depreciation' => $fixed_depreciation, 'fixed_book' => $fixed_book,
            'fixed_list' => $assets_list, 'total' => $total_assets,
        ],
        'liabilities' => [
            'supplier_payable' => $supplier_payable, 'customer_advance' => $customer_advance, 'commission_payable' => $commission_payable,
            'loans_taken' => $loans_taken, 'loans_repaid' => $loans_repaid, 'loans_owed' => $loans_owed,
            'total' => $total_liabilities,
        ],
        'equity' => [
            'opening_stock' => $opening_stock, 'opening_customer_dues' => $opening_customer_dues, 'opening_vendor_dues' => $opening_vendor_dues, 'opening_assets' => $opening_assets,
            'capital_at_start' => $capital_at_start, 'starting_capital' => $starting_capital,
            'capital_added' => $capital_added, 'withdrawals' => $withdrawals, 'net_profit' => $net_profit,
            'total' => $equity,
        ],
        'profit' => [
            'sales' => $sales, 'cost_of_sales' => $cost_of_sales, 'gross_profit' => $gross_profit,
            'expenses' => $expenses, 'unpaid_purchases' => $unpaid_purchases, 'staff_costs' => $staff_costs, 'depreciation' => $fixed_depreciation,
            'other_income' => $other_income, 'net_profit' => $net_profit,
        ],
        'difference' => $difference,
    ];
}
