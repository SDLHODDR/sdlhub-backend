<?php
/*
 * Attendance Calculation pickers.
 * Request: GET ?kind=group|emp&period&site[&grpFrom&grpTo]
 * Response: { options: [{value, label}] }
 */

require_once __DIR__ . "/attdCalcCommon.php";

try {
    eppAtcAccess($empCode);
    [$period, $site] = eppAtcScope($_GET, $empCode);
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
    error_log("getAttdCalcOptions: " . $e->getMessage());
    apiResponse(false, "Unable to load the list. Please try again.", null, 500);
}
