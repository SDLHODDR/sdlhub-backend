<?php
/*
 * Employee Attendance pickers (old emp_attendance.php).
 * Request:  GET [?site=SDLHO&prd=202612[&dept=04]]
 * Response: { months, current, sites, shifts, find: [{value, label}] (active employees of the user's sites),
 *             depts: [{value, label}] (site + month), employees: [{value, label}] (site + dept + month) }
 */

require_once __DIR__ . "/dailyAttendanceCommon.php";

eppAttAccess($empCode, 'emp');

try {
    [$months, $current] = eppDaMonths();
    $site = trim((string)($_GET['site'] ?? ''));
    $prd = trim((string)($_GET['prd'] ?? '')) ?: $current;
    $dept = trim((string)($_GET['dept'] ?? ''));
    $range = eppDaMonthRange($prd);
    $out = ['months' => $months, 'current' => $current, 'sites' => eppAttUserSites($empCode), 'shifts' => eppDaShifts(), 'depts' => [], 'employees' => []];

    if ($site === '' && $dept === '') {
        $out['find'] = eppItemOpts(multiRec(
            "SELECT DISTINCT E.EMP_CODE AS V, TRIM(E.EMP_FNAME || ' ' || E.EMP_LNAME) AS D
               FROM BCS_EMPLOYEE E JOIN BCS_USER_SITE U ON U.SITE_CODE = E.WORK_SITE AND NVL(U.STATUS, 'A') = 'A'
              WHERE TRIM(U.USER_ID) = :p_emp AND E.STATUS = 'A' ORDER BY 1",
            [':p_emp' => $empCode]
        ));
    }
    if ($site !== '' && $range) {
        if (!eppAttHasSite($empCode, $site)) {
            apiResponse(false, "Please select one of your sites.", null, 400, ['site' => "Please select one of your sites."]);
        }
        $b = [':p_site' => $site, ':p_to' => $range[1]];
        $alive = "(E.STATUS = 'A' OR LAST_DAY(TO_DATE(:p_to, 'YYYY-MM-DD')) <= LAST_DAY(E.RELIEVE_DATE))";
        $out['depts'] = eppItemOpts(multiRec(
            "SELECT D.DEPT_CODE AS V, D.DEPT_DESC AS D FROM HRMSLIVE.HR_DEPARTMENT D
              WHERE D.DEPT_CODE IN (SELECT E.DEPT_CODE FROM BCS_EMPLOYEE E WHERE E.WORK_SITE = :p_site AND {$alive})
              ORDER BY 2",
            $b
        ));
        if ($dept !== '') {
            $out['employees'] = eppItemOpts(multiRec(
                "SELECT E.EMP_CODE AS V, TRIM(E.EMP_FNAME || ' ' || E.EMP_LNAME) AS D FROM BCS_EMPLOYEE E
                  WHERE E.WORK_SITE = :p_site AND E.DEPT_CODE = :p_dept AND {$alive} ORDER BY 1",
                $b + [':p_dept' => $dept]
            ));
        }
    }
    apiResponse(true, "OK", $out);
} catch (Throwable $e) {
    error_log("getEmployeeAttendanceSetup: " . $e->getMessage());
    apiResponse(false, "Unable to load the Employee Attendance page. Please try again.", null, 500);
}
