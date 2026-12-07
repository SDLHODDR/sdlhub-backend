<?php
/*
 * Credit Comp Off page.
 * Request:  GET ?emp=70144 (optional)
 * Response: { sites, employees (header: those with comp off), days: ["0.5","1","1.5"], window: [from, to],
 *             employee: {code, name, site} | null, siteEmployees, rows: [{id, date, days, remarks, status, statusText, authBy, authOn}] }
 */

require_once __DIR__ . "/compOffCommon.php";

eppAttAccess($empCode, 'compoff');

try {
    $out = [
        'sites'         => eppAttUserSites($empCode),
        'employees'     => eppCoEmployees($empCode),
        'days'          => EPP_ATT_CO_DAYS,
        'window'        => eppCoWindow(),
        'employee'      => null,
        'siteEmployees' => [],
        'rows'          => [],
    ];
    $emp = trim((string)($_GET['emp'] ?? ''));
    if ($emp !== '') {
        $employee = eppAttEmployee($empCode, $emp);
        if (!$employee) {
            apiResponse(false, "Employee {$emp} isn't paid at one of your sites.", null, 404);
        }
        $out = eppCoEmployeeData($empCode, $employee) + $out;
        $out['siteEmployees'] = eppAttSiteEmployees($employee['site']);
    }
    apiResponse(true, "OK", $out);
} catch (Throwable $e) {
    error_log("getCompOff: " . $e->getMessage());
    apiResponse(false, "Unable to load the comp off. Please try again.", null, 500);
}
