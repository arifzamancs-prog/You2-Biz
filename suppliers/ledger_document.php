<?php
// Vendor ledger documents: view / download / upload / delete (see includes/ledger_document_helper.php).
// Who may open the vendor ledger may use its documents; only the company admin deletes them.
require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/ledger_document_helper.php';

ledger_document_handle_request($conn, 'supplier', 'suppliers/supplier_ledger.php');
