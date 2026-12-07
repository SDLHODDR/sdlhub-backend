<?php
/*
 * One tax environment: header, states, tax code sequence, open task and the pending tax
 * codes its authorization covers.
 * Request: GET ?code=
 */

require_once __DIR__ . "/taxSetupCommon.php";

try {
    eppTaxAccess($empCode);
    $code = mb_strtoupper(trim((string)($_GET['code'] ?? '')));
    if ($code === '') {
        apiResponse(false, "Please select a tax environment.", null, 400);
    }
    $env = eppTaxEnvGet($code);
    if (!$env) {
        apiResponse(false, "Tax environment not found.", null, 404);
    }
    apiResponse(true, "OK", $env);
} catch (Throwable $e) {
    error_log("getTaxEnv: " . $e->getMessage());
    apiResponse(false, "Unable to load the tax environment. Please try again.", null, 500);
}
