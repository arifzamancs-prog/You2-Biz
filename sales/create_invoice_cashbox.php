<?php

// Create Invoice (Cash Box): the Create Invoice page with Receive Amount and Return Amount in
// place of Paid Amount and Due Amount. Exchanges stay on the normal Create Invoice page.
unset($_GET['exchange']);
$invoice_cash_box_mode = true;

require __DIR__ . '/create_invoice.php';
