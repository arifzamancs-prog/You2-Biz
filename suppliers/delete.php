<?php

require_once '../includes/auth.php';
require_once '../includes/db.php';
require_once '../includes/supplier_helper.php';
require_once '../includes/ledger_document_helper.php';

$user_id = $_SESSION['user_id'];

$id = (int)$_GET['id'];

if(!supplier_has_transactions($conn, $id, $user_id)){
    $stmt = mysqli_prepare($conn, "DELETE FROM suppliers WHERE id=? AND user_id=?");
    mysqli_stmt_bind_param($stmt, 'ii', $id, $user_id);
    mysqli_stmt_execute($stmt);

    // The vendor's ledger documents go with it.
    if(mysqli_stmt_affected_rows($stmt) > 0){
        ledger_documents_remove_for($conn, (int)$user_id, 'supplier', $id);
    }
}

header("Location:index.php");
exit;
