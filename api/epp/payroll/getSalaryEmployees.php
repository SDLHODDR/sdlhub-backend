<?php
/*
 * Active employees paid at a site (the Employee list).
 * Request: GET ?site=
 * Response: [{value, label}]
 */

require_once __DIR__ . "/salaryCommon.php";

try {
    eppSalAccess($empCode);
    $site = mb_strtoupper(trim((string)($_GET['site'] ?? '')));
    if (!in_array($site, array_column(eppSalSites(), 'value'), true)) {
        apiResponse(false, "Please select the site.", null, 400);
    }
    apiResponse(true, "OK", eppSalEmployees($site));
} catch (Throwable $e) {
    error_log("getSalaryEmployees: " . $e->getMessage());
    apiResponse(false, "Unable to load the employees. Please try again.", null, 500);
}
