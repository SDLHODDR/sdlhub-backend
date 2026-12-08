<?php
/*
 * Salary Calculation pickers, as of Month To.
 * Request: GET ?kind=group|emp&period (Month To)&site[&grpFrom&grpTo]
 * Response: { options: [{value, label}] }
 */

require_once __DIR__ . "/salCalcCommon.php";

try {
    eppSlcAccess($empCode);
    $period = trim((string)($_GET['period'] ?? ''));
    $site = mb_strtoupper(trim((string)($_GET['site'] ?? '')));
    if (!in_array($period, array_column(eppSlcMonths(), 'value'), true)
        || !in_array($site, array_column(eppVndUserSites($empCode), 'value'), true)) {
        apiResponse(false, "Please select the site code and Month To.", null, 400);
    }
    $kind = (string)($_GET['kind'] ?? '');
    if ($kind === 'group') {
        $options = eppAtcGroups($site, $period);
    } elseif ($kind === 'emp') {
        $options = eppAtcEmployees(
            $site,
            $period,
            mb_strtoupper(trim((string)($_GET['grpFrom'] ?? ''))),
            mb_strtoupper(trim((string)($_GET['grpTo'] ?? '')))
        );
    } else {
        apiResponse(false, "Invalid request.", null, 400);
    }
    apiResponse(true, "OK", ['options' => $options]);
} catch (Throwable $e) {
    error_log("getSalCalcOptions: " . $e->getMessage());
    apiResponse(false, "Unable to load the list. Please try again.", null, 500);
}
