<?php
session_start();
require_once __DIR__.'/../backend/db.php';
require_once __DIR__.'/../backend/management_payment_helper.php';
$scope=synk_management_require_scope($conn);
try{synk_management_require_permission($conn,$scope,'records');}catch(SynkManagementPermissionDenied $error){http_response_code(403);exit(synk_management_h($error->getMessage()));}
try { $receipt=synk_management_payment_receipt($conn,synk_management_input_id($_GET['payment_id'] ?? null),null,$scope); }
catch (OutOfBoundsException|DomainException $error) { http_response_code(404);exit('Receipt unavailable.'); }
header('Cache-Control: no-store, private');
require __DIR__.'/payment-receipt-view.php';
