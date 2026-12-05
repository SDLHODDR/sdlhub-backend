<?php
/*
 * One customer with all its tabs (basic info, addresses, sites, emails, SO-PO-SO) and its
 * open task, if any (the customer can't be changed until that task is decided).
 * Request: GET ?code=
 */

require_once __DIR__ . "/customerCommon.php";

try {
    eppCustAccess($empCode);
    $code = mb_strtoupper(trim((string)($_GET['code'] ?? '')));
    if ($code === '') {
        apiResponse(false, "Please select a customer.", null, 400);
    }
    $customer = eppCustGet($code);
    if (!$customer) {
        apiResponse(false, "Customer not found.", null, 404);
    }
    apiResponse(true, "OK", $customer);
} catch (Throwable $e) {
    error_log("getCustomer: " . $e->getMessage());
    apiResponse(false, "Unable to load the customer. Please try again.", null, 500);
}
