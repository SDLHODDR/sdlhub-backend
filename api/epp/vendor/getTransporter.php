<?php
/*
 * One transporter (with its sites and open task, if any).
 * Request: GET ?code=
 */

require_once __DIR__ . "/transporterCommon.php";

try {
    eppTranAccess($empCode);
    $code = mb_strtoupper(trim((string)($_GET['code'] ?? '')));
    if ($code === '') {
        apiResponse(false, "Please select a transporter.", null, 400);
    }
    $transporter = eppTranGet($code);
    if (!$transporter) {
        apiResponse(false, "Transporter not found.", null, 404);
    }
    apiResponse(true, "OK", $transporter);
} catch (Throwable $e) {
    error_log("getTransporter: " . $e->getMessage());
    apiResponse(false, "Unable to load the transporter. Please try again.", null, 500);
}
