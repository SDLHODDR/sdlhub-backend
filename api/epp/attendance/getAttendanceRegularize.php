<?php
/*
 * Attendance Regularize (old attendance_regularize.php).
 * Request:  GET                                  -> { sites, today }
 *           GET ?groups=1&site=SDLHO&to=...       -> { groups }
 *           GET ?site=&group=&fr=&to=             -> { employees: [{code, name, done}] }
 * done: the employee already has this screen's regularization on a day of the range (the old
 * page showed the name in red).
 */

require_once __DIR__ . "/attendanceRegularizeCommon.php";

eppAttAccess($empCode, 'regularize');

try {
    if (!isset($_GET['site'])) {
        apiResponse(true, "OK", ['sites' => eppAttUserSites($empCode), 'today' => date('Y-m-d')]);
    }
    if (!empty($_GET['groups'])) {
        $site = trim((string)($_GET['site'] ?? ''));
        if ($site !== '' && !eppAttHasSite($empCode, $site)) {
            apiResponse(false, "Please select one of your sites.", null, 400, ['site' => "Please select one of your sites."]);
        }
        apiResponse(true, "OK", ['groups' => eppArGroups($site, eppAttDate($_GET['to'] ?? '') ?: date('Y-m-d'))]);
    }
    [$site, $group, $fr, $to] = eppArFilters($empCode, $_GET, true);
    apiResponse(true, "OK", ['employees' => eppArEmployees($site, $group, $fr, $to)]);
} catch (Throwable $e) {
    error_log("getAttendanceRegularize: " . $e->getMessage());
    apiResponse(false, "Unable to load. Please try again.", null, 500);
}
