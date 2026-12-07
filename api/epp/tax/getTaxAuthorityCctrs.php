<?php
/*
 * Cost centres of an account (Cost Center Payable list).
 * Request: GET ?acct=
 */

require_once __DIR__ . "/taxAuthorityCommon.php";

try {
    apiResponse(true, "OK", eppTaCctrs(mb_strtoupper(trim((string)($_GET['acct'] ?? '')))));
} catch (Throwable $e) {
    error_log("getTaxAuthorityCctrs: " . $e->getMessage());
    apiResponse(false, "Unable to load the cost centres. Please try again.", null, 500);
}
