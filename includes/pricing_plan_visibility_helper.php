<?php

require_once __DIR__ . '/schema_cache_helper.php';

function ensure_pricing_plan_visibility_column($conn)
{
    if(!schema_once('ensure_pricing_plan_visibility_column')) return;
    static $checked = false;
    if ($checked || !($conn instanceof mysqli)) {
        return;
    }
    $checked = true;
    $result = mysqli_query($conn, "SHOW COLUMNS FROM users LIKE 'show_pricing_plan'");
    if ($result && mysqli_num_rows($result) === 0) {
        mysqli_query($conn, "ALTER TABLE users ADD COLUMN show_pricing_plan TINYINT(1) NOT NULL DEFAULT 1");
    }
}

// Help > Pricing Plan is always shown to every company (the Super Admin's per-company Show / Hide
// was removed; the old show_pricing_plan column is no longer read).
function company_pricing_plan_visible($conn, $company_id)
{
    return true;
}
