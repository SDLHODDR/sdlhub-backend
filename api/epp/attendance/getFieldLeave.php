<?php
/*
 * Field Leave: approved leave (N) waiting to be authorized, of a month, at the EPP site chosen
 * at login, for the payroll groups the user has payroll access to (old emp_attendance_leave.php).
 * Request:  GET ?prd=202612[&group=S1001]  (no group: all of them)
 * Response: { prd, site, count, depts: [{dept, deptName, rows: [{emp, name, date, ...day row}]}] }
 */

require_once __DIR__ . "/dailyAttendanceCommon.php";

eppAttAccess($empCode, 'fieldleave');

$prd = trim((string)($_GET['prd'] ?? ''));
$group = trim((string)($_GET['group'] ?? ''));
$range = eppDaMonthRange($prd);
if (!$range) {
    apiResponse(false, "Please select the month.", null, 400, ['prd' => "Please select the month."]);
}
$site = (string)($_SESSION['epp_context']['site'] ?? '');

try {
    $rows = multiRec(
        "SELECT E.EMP_CODE, TRIM(E.EMP_FNAME || ' ' || E.EMP_LNAME) AS NM, E.DEPT_CODE, E.WORK_SHIFT,
                (SELECT MAX(D.DEPT_DESC) FROM HRMSLIVE.HR_DEPARTMENT D WHERE D.DEPT_CODE = E.DEPT_CODE) AS DEPT_DESC,
                TO_CHAR(L.LVE_DATE_FR, 'YYYY-MM-DD') AS DT
           FROM BCS_EMPLOYEE E JOIN BCS_EMP_LEAVES L ON L.EMP_CODE = E.EMP_CODE
          WHERE E.PROC_GROUP = NVL(:p_grp, E.PROC_GROUP)
            AND E.PROC_GROUP IN (SELECT PGRP_CODE FROM BCS_USER_PAYROLL_ACCESS WHERE TRIM(EMP_CODE) = :p_emp)
            AND (E.STATUS = 'A' OR LAST_DAY(TO_DATE(:p_fr, 'YYYY-MM-DD')) <= E.RELIEVE_DATE)
            AND E.WORK_SITE = :p_site
            AND NVL(E.DATE_JOIN, TRUNC(SYSDATE)) <= LAST_DAY(TO_DATE(:p_fr, 'YYYY-MM-DD'))
            AND L.STATUS = 'N' AND L.LVE_DATE_FR BETWEEN TO_DATE(:p_fr, 'YYYY-MM-DD') AND LAST_DAY(TO_DATE(:p_fr, 'YYYY-MM-DD'))
          ORDER BY E.DEPT_CODE, E.EMP_CODE, L.LVE_DATE_FR",
        [':p_grp' => $group, ':p_emp' => $empCode, ':p_fr' => $range[0], ':p_site' => $site]
    ) ?: [];
    $days = eppDaCompute(array_map(fn($r) => [trim((string)$r['EMP_CODE']), $r['DT']], $rows));

    $depts = [];
    $seen = [];
    foreach ($rows as $r) {
        $code = trim((string)$r['EMP_CODE']);
        if (isset($seen["{$code}|{$r['DT']}"])) {
            continue;
        }
        $seen["{$code}|{$r['DT']}"] = true;
        $dept = trim((string)($r['DEPT_CODE'] ?? ''));
        if (!isset($depts[$dept])) {
            $depts[$dept] = ['dept' => $dept, 'deptName' => trim((string)($r['DEPT_DESC'] ?? '')), 'rows' => []];
        }
        $depts[$dept]['rows'][] = [
            'emp' => $code, 'name' => trim((string)$r['NM']), 'date' => $r['DT'], 'workShift' => trim((string)($r['WORK_SHIFT'] ?? '')),
        ] + ($days["{$code}|{$r['DT']}"] ?? []);
    }
    apiResponse(true, "OK", [
        'prd'   => $prd,
        'site'  => $site,
        'count' => count($seen),
        'depts' => array_values($depts),
    ]);
} catch (Throwable $e) {
    error_log("getFieldLeave: " . $e->getMessage());
    apiResponse(false, "Unable to load the field leave. Please try again.", null, 500);
}
