<?php
/*
 * Employee Attendance: one employee's month, day by day (old emp_attendance.php).
 * Request:  GET ?emp=00575&prd=202611
 * Response: { prd, monthLabel, prev, next, employee: {code, name, site, dept, deptName, doj},
 *             shift: {label, start, end, fdayHrs, graceHrs, graceTimes} | null,
 *             access (may change), rows: [{date, ...day row}] }
 */

require_once __DIR__ . "/dailyAttendanceCommon.php";

eppAttAccess($empCode, 'emp');

$emp = trim((string)($_GET['emp'] ?? ''));
$prd = trim((string)($_GET['prd'] ?? ''));
$range = eppDaMonthRange($prd);
if ($emp === '' || !$range) {
    apiResponse(false, "Please select the month and employee.", null, 400, $emp === '' ? ['emp' => "Please select the employee."] : ['prd' => "Please select the month."]);
}

try {
    $e = multiRec(
        "SELECT E.EMP_CODE, TRIM(E.EMP_FNAME || ' ' || E.EMP_LNAME) AS NM, E.WORK_SITE, E.DEPT_CODE, E.PROC_GROUP,
                TO_CHAR(E.DATE_JOIN, 'YYYY-MM-DD') AS DOJ,
                (SELECT MAX(D.DEPT_DESC) FROM HRMSLIVE.HR_DEPARTMENT D WHERE D.DEPT_CODE = E.DEPT_CODE) AS DEPT_DESC,
                S.SHFT_LABEL, S.START_TIME, S.END_TIME, S.FDAY_HRS, S.GRACE_HRS, S.GRACE_TIMES
           FROM BCS_EMPLOYEE E LEFT JOIN BCS_ATTD_SHIFT S ON S.SHFT_CODE = E.WORK_SHIFT
          WHERE E.EMP_CODE = :p_code
            AND EXISTS (SELECT 1 FROM BCS_USER_SITE U WHERE U.SITE_CODE = E.WORK_SITE AND TRIM(U.USER_ID) = :p_emp AND NVL(U.STATUS, 'A') = 'A')",
        [':p_code' => $emp, ':p_emp' => $empCode]
    );
    if (empty($e)) {
        apiResponse(false, "Employee {$emp} doesn't work at one of your sites.", null, 404);
    }
    $e = $e[0];
    $code = trim((string)$e['EMP_CODE']);
    $dates = eppDaDates($range[0], $range[1]);
    $days = eppDaCompute(array_map(fn($d) => [$code, $d], $dates), true);
    $rows = array_map(fn($d) => ['date' => $d] + ($days["{$code}|{$d}"] ?? []), $dates);

    [$months] = eppDaMonths();
    $codes = array_column($months, 'value');
    $prev = eppDaShiftMonth($prd, -1);
    $next = eppDaShiftMonth($prd, 1);
    $txt = fn($v) => trim((string)($v ?? ''));
    apiResponse(true, "OK", [
        'prd'        => $prd,
        'monthLabel' => date('M-Y', strtotime($range[0])),
        'prev'       => in_array($prev, $codes, true) ? $prev : '',
        'next'       => in_array($next, $codes, true) ? $next : '',
        'employee'   => [
            'code' => $code, 'name' => $txt($e['NM']), 'site' => $txt($e['WORK_SITE']), 'dept' => $txt($e['DEPT_CODE']),
            'deptName' => $txt($e['DEPT_DESC']), 'doj' => (string)($e['DOJ'] ?? ''),
        ],
        'shift'      => $txt($e['SHFT_LABEL']) === '' ? null : [
            'label' => $txt($e['SHFT_LABEL']), 'start' => $txt($e['START_TIME']), 'end' => $txt($e['END_TIME']),
            'fdayHrs' => $txt($e['FDAY_HRS']), 'graceHrs' => $txt($e['GRACE_HRS']), 'graceTimes' => $txt($e['GRACE_TIMES']),
        ],
        'access'     => in_array($txt($e['PROC_GROUP']), eppDaAccessGroups($empCode), true),
        'rows'       => $rows,
    ]);
} catch (Throwable $e) {
    error_log("getEmployeeAttendance: " . $e->getMessage());
    apiResponse(false, "Unable to load the attendance. Please try again.", null, 500);
}
