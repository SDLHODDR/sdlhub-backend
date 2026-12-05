<?php
/*
 * Lists that depend on another field:
 *   GET ?kind=cctr&acct=        cost centres of an account
 *   GET ?kind=po|so&site=&itemSer=   SO-PO-SO: suppliers (po) / customers (so) of the site,
 *                                    its item series and (with itemSer) order types
 */

require_once __DIR__ . "/customerCommon.php";

try {
    eppCustAccess($empCode);
    $kind = strtolower(trim((string)($_GET['kind'] ?? '')));
    if ($kind === 'cctr') {
        apiResponse(true, "OK", eppCustCctrs(mb_strtoupper(trim((string)($_GET['acct'] ?? '')))));
    }
    if ($kind === 'po' || $kind === 'so') {
        apiResponse(true, "OK", eppCustSiteOptions(
            $kind,
            mb_strtoupper(trim((string)($_GET['site'] ?? ''))),
            mb_strtoupper(trim((string)($_GET['itemSer'] ?? '')))
        ));
    }
    apiResponse(false, "Invalid request.", null, 400);
} catch (Throwable $e) {
    error_log("getCustomerOptions: " . $e->getMessage());
    apiResponse(false, "Unable to load the list. Please try again.", null, 500);
}
