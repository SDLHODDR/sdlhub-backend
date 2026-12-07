<?php
/*
 * Daily Attendance: delete an employee's whole day (old attendance_sv.php?deleteAttd).
 * Request:  POST { screen ('day' | 'emp' | 'fieldleave'), emp, date }
 * Response: { message }
 *
 * In one transaction: authorized leave starting that day is given back to the leave balance
 * covering it; the day's regularization, tour regularization (starting that day), leave
 * (starting that day) and attendance row are deleted.
 */

require_once __DIR__ . "/dailyAttendanceCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}
$screen = eppAttPopupScreen($empCode, $data);

$date = eppAttDate($data['date'] ?? '');
if ($date === '') {
    apiResponse(false, "Invalid date.", null, 400);
}
$employee = eppDaEditableEmployee($empCode, trim((string)($data['emp'] ?? '')), $screen === 'fieldleave');

try {
    $kb = [':p_emp' => $employee['code'], ':p_dt' => $date];
    $leaves = multiRec(
        "SELECT ID, LVE_CODE, NVL(NO_DAYS, 0) AS NO_DAYS FROM BCS_EMP_LEAVES
          WHERE EMP_CODE = :p_emp AND LVE_DATE_FR = TO_DATE(:p_dt, 'YYYY-MM-DD') AND STATUS = 'A' FOR UPDATE",
        $kb
    ) ?: [];
    foreach ($leaves as $l) {
        $lb = [':p_emp' => $employee['code'], ':p_lve' => trim((string)$l['LVE_CODE']), ':p_dt' => $date, ':p_id' => (string)$l['ID']];
        eppItemExec(
            "UPDATE BCS_LEAVE_BALANCE SET
                    CONS_DAYS = CONS_DAYS - (SELECT NVL(NO_DAYS, 0) FROM BCS_EMP_LEAVES WHERE ID = TO_NUMBER(:p_id)),
                    BAL_DAYS = BAL_DAYS + (SELECT NVL(NO_DAYS, 0) FROM BCS_EMP_LEAVES WHERE ID = TO_NUMBER(:p_id))
              WHERE EMP_CODE = :p_emp AND LVE_CODE = :p_lve AND TO_DATE(:p_dt, 'YYYY-MM-DD') BETWEEN EFF_DATE AND UPTO_DATE",
            $lb
        );
    }
    $n = 0;
    foreach ([
        "DELETE FROM BCS_ATTD_REGULARIZE WHERE EMP_CODE = :p_emp AND ATTD_DATE = TO_DATE(:p_dt, 'YYYY-MM-DD')",
        "DELETE FROM BCS_ATTD_REGULARIZE_TOUR WHERE EMP_CODE = :p_emp AND FROM_DATE = TO_DATE(:p_dt, 'YYYY-MM-DD')",
        "DELETE FROM BCS_EMP_LEAVES WHERE EMP_CODE = :p_emp AND LVE_DATE_FR = TO_DATE(:p_dt, 'YYYY-MM-DD')",
        "DELETE FROM BCS_ATTD_REG WHERE EMP_CODE = :p_emp AND ATTD_DATE = TO_DATE(:p_dt, 'YYYY-MM-DD')",
    ] as $sql) {
        $db = $kb;
        $n += eppItemExec($sql, $db);
    }
    oci_commit($sql___func___con);
    apiResponse(true, $n || $leaves ? "The day's attendance was deleted." : "There was nothing to delete for this day.");
} catch (Throwable $e) {
    oci_rollback($sql___func___con);
    error_log("deleteDailyAttendance: " . $e->getMessage());
    apiResponse(false, "Unable to delete the attendance. Nothing was changed.", null, 500);
}
