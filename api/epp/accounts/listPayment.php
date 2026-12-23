<?php
/*
 * Accounts > Lists/Reports > Payment.
 * Request:  GET                                   { types, site, from, to }
 *           GET ?kind=parties&type=<SUNDRY_TYPE>  { parties }
 *           GET ?kind=page&type&code&from&to[&search&cols[]&first&rows&sortField&sortOrder]
 *                                                 { rows, total, vouchers, payAmt, debAmt }
 */

require_once __DIR__ . "/payListCommon.php";

try {
    eppPylAccess($empCode);
    $kind = (string)($_GET['kind'] ?? '');
    if ($kind === 'parties') {
        apiResponse(true, "OK", ['parties' => eppPylParties(trim((string)($_GET['type'] ?? '')))]);
    }
    if ($kind === 'page') {
        apiResponse(true, "OK", eppPylPage($_GET));
    }
    if ($kind !== '') {
        apiResponse(false, "Unknown request.", null, 400);
    }
    apiResponse(true, "OK", eppPylSetup());
} catch (Throwable $e) {
    error_log("listPayment: " . $e->getMessage());
    apiResponse(false, "Unable to load the payments. Please try again.", null, 500);
}
