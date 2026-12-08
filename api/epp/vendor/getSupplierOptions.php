<?php
/*
 * Lists that depend on another field / the Supplier Items tab:
 *   GET ?kind=cctr&acct=                     cost centres of an account
 *   GET ?kind=items&code=&site=&itemSer=     the supplier's items at a site (series optional)
 *   GET ?kind=pick&code=&site=&itemSer=      every item of the site + series, with mapped / approved
 */

require_once __DIR__ . "/supplierCommon.php";

try {
    eppSuppAccess($empCode);
    $kind = strtolower(trim((string)($_GET['kind'] ?? '')));
    $get = fn($k) => mb_strtoupper(trim((string)($_GET[$k] ?? '')));
    if ($kind === 'cctr') {
        apiResponse(true, "OK", eppVndCctrs($get('acct')));
    }
    if ($kind === 'items' || $kind === 'pick') {
        if ($get('code') === '' || $get('site') === '' || ($kind === 'pick' && $get('itemSer') === '')) {
            apiResponse(false, "Please select the site" . ($kind === 'pick' ? " and item series." : "."), null, 400);
        }
        apiResponse(true, "OK", eppSuppItems($get('code'), $get('site'), $get('itemSer'), $kind === 'pick'));
    }
    apiResponse(false, "Invalid request.", null, 400);
} catch (Throwable $e) {
    error_log("getSupplierOptions: " . $e->getMessage());
    apiResponse(false, "Unable to load the list. Please try again.", null, 500);
}
