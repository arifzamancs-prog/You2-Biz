<?php

// Open pages ask this every few seconds: is the emergency system update on, how long has it run,
// and how long is it expected to take? (no login, no database)
require_once __DIR__ . '/includes/maintenance_helper.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');
echo json_encode(['active' => maintenance_active()] + maintenance_times());
