<?php
/*
 * One tax code with its base (+ sequence), set (+ rates) and the environments using it.
 * Request: GET ?code=
 */

require_once __DIR__ . "/taxSetupCommon.php";

try {
    eppTaxAccess($empCode);
    $code = mb_strtoupper(trim((string)($_GET['code'] ?? '')));
    if ($code === '') {
        apiResponse(false, "Please select a tax code.", null, 400);
    }
    $taxCode = eppTaxCodeGet($code);
    if (!$taxCode) {
        apiResponse(false, "Tax code not found.", null, 404);
    }
    apiResponse(true, "OK", $taxCode);
} catch (Throwable $e) {
    error_log("getTaxCode: " . $e->getMessage());
    apiResponse(false, "Unable to load the tax code. Please try again.", null, 500);
}
