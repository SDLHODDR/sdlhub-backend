<?php
/*
 * Admin > Attendance: active employees paid at one of the user's sites (Leave Balance and
 * Credit Comp Off "Employee" picker).
 * Request:  GET ?screen=leave_balance|compoff&site=SDLHO
 * Response: { employees: [{value, label}] }
 */

require_once __DIR__ . "/attendanceCommon.php";

$screen = (string)($_GET['screen'] ?? '');
if (!in_array($screen, ['leave_balance', 'compoff'], true)) {
    apiResponse(false, "Invalid request.", null, 400);
}
eppAttAccess($empCode, $screen);

$site = trim((string)($_GET['site'] ?? ''));
// Leave Balance listed every site linked to the user; Comp Off the active links only.
if ($site === '' || !eppAttHasSite($empCode, $site, $screen === 'leave_balance')) {
    apiResponse(false, "Please select one of your sites.", null, 400, ['site' => "Please select one of your sites."]);
}
apiResponse(true, "OK", ['employees' => eppAttSiteEmployees($site)]);
