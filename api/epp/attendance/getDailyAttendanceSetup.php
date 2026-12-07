<?php
/*
 * Daily Attendance page start-up, and the groups when the site or date changes.
 * Request:  GET ?site=SDLHO&date=2026-12-06 (both optional)
 * Response: { sites: [{value, label}], groups: [{value, label, access}], shifts: [{value, label}], yesterday }
 */

require_once __DIR__ . "/dailyAttendanceCommon.php";

eppAttAccess($empCode, 'day');

try {
    $site = trim((string)($_GET['site'] ?? ''));
    $date = eppAttDate($_GET['date'] ?? '');
    $sites = eppAttUserSites($empCode);
    if ($site !== '' && !in_array($site, array_column($sites, 'value'), true)) {
        apiResponse(false, "Please select one of your sites.", null, 400, ['site' => "Please select one of your sites."]);
    }
    apiResponse(true, "OK", [
        'sites'     => $sites,
        'groups'    => eppDaGroups($empCode, $site, $date),
        'shifts'    => eppDaShifts(),
        'yesterday' => date('Y-m-d', strtotime('-1 day')),
    ]);
} catch (Throwable $e) {
    error_log("getDailyAttendanceSetup: " . $e->getMessage());
    apiResponse(false, "Unable to load the Daily Attendance page. Please try again.", null, 500);
}
