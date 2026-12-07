<?php
/*
 * Cost centres of an account, for a Terms page form.
 * Request: GET ?kind=&acct=
 */

require_once __DIR__ . "/termsCommon.php";

try {
    $kind = strtolower(trim((string)($_GET['kind'] ?? '')));
    $cfg = eppTermConfig($kind);
    eppTermAccess($cfg, $empCode);
    apiResponse(true, "OK", eppVndCctrs(mb_strtoupper(trim((string)($_GET['acct'] ?? '')))));
} catch (Throwable $e) {
    error_log("getTermOptions: " . $e->getMessage());
    apiResponse(false, "Unable to load the list. Please try again.", null, 500);
}
