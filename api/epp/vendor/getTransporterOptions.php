<?php
/*
 * Cost centres of an account, for the Transporter form.
 * Request: GET ?kind=cctr&acct=
 */

require_once __DIR__ . "/transporterCommon.php";

try {
    eppTranAccess($empCode);
    if (strtolower(trim((string)($_GET['kind'] ?? ''))) !== 'cctr') {
        apiResponse(false, "Invalid request.", null, 400);
    }
    apiResponse(true, "OK", eppVndCctrs(mb_strtoupper(trim((string)($_GET['acct'] ?? '')))));
} catch (Throwable $e) {
    error_log("getTransporterOptions: " . $e->getMessage());
    apiResponse(false, "Unable to load the list. Please try again.", null, 500);
}
