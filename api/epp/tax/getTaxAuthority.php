<?php
/*
 * One tax authority.
 * Request: GET ?code=
 */

require_once __DIR__ . "/taxAuthorityCommon.php";

try {
    $code = mb_strtoupper(trim((string)($_GET['code'] ?? '')));
    if ($code === '') {
        apiResponse(false, "Please select a tax authority.", null, 400);
    }
    $authority = eppTaGet($code);
    if (!$authority) {
        apiResponse(false, "Tax authority not found.", null, 404);
    }
    apiResponse(true, "OK", $authority);
} catch (Throwable $e) {
    error_log("getTaxAuthority: " . $e->getMessage());
    apiResponse(false, "Unable to load the tax authority. Please try again.", null, 500);
}
