<?php
/*
 * Active cost centres of an account.
 * Request: GET ?acct=
 */

require_once __DIR__ . "/taxSetupCommon.php";

try {
    eppTaxAccess($empCode);
    apiResponse(true, "OK", eppTaxCctrs(mb_strtoupper(trim((string)($_GET['acct'] ?? '')))));
} catch (Throwable $e) {
    error_log("getTaxCctrs: " . $e->getMessage());
    apiResponse(false, "Unable to load the cost centres. Please try again.", null, 500);
}
