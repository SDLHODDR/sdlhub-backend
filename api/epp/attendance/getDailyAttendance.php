<?php
/*
 * Daily Attendance: one day of a site's payroll group.
 * Request:  GET ?site=SDLHO&date=2026-12-06&group=S1001
 * Response: { date, site, group, access (may change), depts: [{dept, deptName, rows: [...]}], count }
 */

require_once __DIR__ . "/dailyAttendanceCommon.php";

eppAttAccess($empCode, 'day');

$site = trim((string)($_GET['site'] ?? ''));
$date = eppAttDate($_GET['date'] ?? '');
$group = trim((string)($_GET['group'] ?? ''));
$errors = [];
if ($date === '') {
    $errors['date'] = "Please select the date.";
}
if ($site === '' || !eppAttHasSite($empCode, $site)) {
    $errors['site'] = "Please select one of your sites.";
}
if ($group === '') {
    $errors['group'] = "Please select the group.";
}
if ($errors) {
    apiResponse(false, reset($errors), null, 400, $errors);
}

try {
    $depts = eppDaGrid($site, $date, $group);
    apiResponse(true, "OK", [
        'date'   => $date,
        'site'   => $site,
        'group'  => $group,
        'access' => in_array($group, eppDaAccessGroups($empCode), true),
        'depts'  => $depts,
        'count'  => array_sum(array_map(fn($d) => count($d['rows']), $depts)),
    ]);
} catch (Throwable $e) {
    error_log("getDailyAttendance: " . $e->getMessage());
    apiResponse(false, "Unable to load the attendance. Please try again.", null, 500);
}
