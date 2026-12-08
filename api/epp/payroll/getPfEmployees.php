<?php
/*
 * Employees (active and former) paid at one of the user's sites.
 * Request: GET ?site=
 * Response: [{value, label}]
 */

require_once __DIR__ . "/pfCommon.php";

try {
    eppPfAccess($empCode);
    $site = mb_strtoupper(trim((string)($_GET['site'] ?? '')));
    if (!in_array($site, array_column(eppVndUserSites($empCode), 'value'), true)) {
        apiResponse(false, "Please select the site.", null, 400);
    }
    apiResponse(true, "OK", eppPfEmployees($site));
} catch (Throwable $e) {
    error_log("getPfEmployees: " . $e->getMessage());
    apiResponse(false, "Unable to load the employees. Please try again.", null, 500);
}
