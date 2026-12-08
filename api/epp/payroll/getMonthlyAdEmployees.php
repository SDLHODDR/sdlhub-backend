<?php
/*
 * Active employees paid at one of the user's sites.
 * Request: GET ?site=
 * Response: [{value, label}]
 */

require_once __DIR__ . "/monthlyAdCommon.php";

try {
    eppMoaAccess($empCode);
    $site = mb_strtoupper(trim((string)($_GET['site'] ?? '')));
    if (!in_array($site, array_column(eppVndUserSites($empCode), 'value'), true)) {
        apiResponse(false, "Please select the site.", null, 400);
    }
    apiResponse(true, "OK", eppMoaEmployees($site));
} catch (Throwable $e) {
    error_log("getMonthlyAdEmployees: " . $e->getMessage());
    apiResponse(false, "Unable to load the employees. Please try again.", null, 500);
}
