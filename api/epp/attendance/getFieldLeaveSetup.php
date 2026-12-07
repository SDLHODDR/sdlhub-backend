<?php
/*
 * Field Leave page start-up (old emp_attendance_leave.php).
 * Response: { months, current, groups: [{value, label}] (payroll groups the user has payroll access to), site }
 */

require_once __DIR__ . "/dailyAttendanceCommon.php";

eppAttAccess($empCode, 'fieldleave');

try {
    [$months, $current] = eppDaMonths();
    apiResponse(true, "OK", [
        'months'  => $months,
        'current' => $current,
        'groups'  => eppItemOpts(multiRec(
            "SELECT DISTINCT E.PROC_GROUP AS V, PP.PGRP_DESC AS D
               FROM BCS_EMPLOYEE E
               JOIN BCS_USER_PAYROLL_ACCESS P ON P.PGRP_CODE = E.PROC_GROUP
               JOIN BCS_PAYROLL_GROUPS PP ON PP.PGRP_CODE = P.PGRP_CODE
              WHERE TRIM(P.EMP_CODE) = :p_emp AND E.STATUS = 'A'
              ORDER BY 1",
            [':p_emp' => $empCode]
        )),
        'site'    => (string)($_SESSION['epp_context']['site'] ?? ''),
    ]);
} catch (Throwable $e) {
    error_log("getFieldLeaveSetup: " . $e->getMessage());
    apiResponse(false, "Unable to load the Field Leave page. Please try again.", null, 500);
}
