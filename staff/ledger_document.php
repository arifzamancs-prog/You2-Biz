<?php
// Staff ledger documents: view / download / upload / delete (see includes/ledger_document_helper.php).
// The company admin and staff managers; only the company admin deletes them.
require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/ledger_document_helper.php';

require_staff_manage_access();

ledger_document_handle_request($conn, 'staff', 'staff/profile.php');
