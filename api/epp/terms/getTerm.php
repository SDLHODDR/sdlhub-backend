<?php
/*
 * One code of a Terms page.
 * Request: GET ?kind=&code=
 */

require_once __DIR__ . "/termsCommon.php";

try {
    $kind = strtolower(trim((string)($_GET['kind'] ?? '')));
    $cfg = eppTermConfig($kind);
    eppTermAccess($cfg, $empCode);
    $code = mb_strtoupper(trim((string)($_GET['code'] ?? '')));
    $term = $code === '' ? null : eppTermGet($cfg, $kind, $code);
    if (!$term) {
        apiResponse(false, "Not found.", null, 404);
    }
    apiResponse(true, "OK", $term);
} catch (Throwable $e) {
    error_log("getTerm: " . $e->getMessage());
    apiResponse(false, "Unable to load. Please try again.", null, 500);
}
