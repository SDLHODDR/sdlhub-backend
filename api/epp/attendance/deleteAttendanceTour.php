<?php
/*
 * Tour popup: Delete (old attendance_sv.php?deleteTour).
 * Request:  POST { screen, emp, date (the day clicked) }
 * Response: { message }
 *
 * In one transaction: the tour covering the day is deleted with the regularization and the
 * attendance row of its date; the employee's tour gate pass (EPORTAL, OUT_TYPE TO) of the day
 * is marked cancelled (X), as before.
 */

require_once __DIR__ . "/attendancePopupCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}
$screen = eppAttPopupScreen($empCode, $data);
$employee = eppDaEditableEmployee($empCode, trim((string)($data['emp'] ?? '')), $screen === 'fieldleave');
$emp = $employee['code'];
$date = eppAttDate($data['date'] ?? '');
if ($date === '') {
    apiResponse(false, "Invalid date.", null, 400);
}

try {
    eppApLockEmployee($emp);
    $kb = [':p_emp' => $emp, ':p_dt' => $date];
    $t = multiRec(
        "SELECT ID, TO_CHAR(FROM_DATE, 'YYYY-MM-DD') AS F FROM BCS_ATTD_REGULARIZE_TOUR
          WHERE EMP_CODE = :p_emp AND TO_DATE(:p_dt, 'YYYY-MM-DD') BETWEEN FROM_DATE AND TO_DATE ORDER BY ID",
        $kb
    );
    $g = multiRec(
        "SELECT ID FROM EPORTAL.EPT_EMPLOYEE_GPASS
          WHERE EMP_CODE = :p_emp AND GPASS_DATE = TO_DATE(:p_dt, 'YYYY-MM-DD') AND OUT_TYPE = 'TO' ORDER BY ID",
        $kb
    );
    if (empty($t) && empty($g)) {
        eppApFail("There is no tour on this day. Please reload.", [], 404);
    }
    if (!empty($t)) {
        $fb = [':p_emp' => $emp, ':p_dt' => $t[0]['F']];
        foreach ([
            "DELETE FROM BCS_ATTD_REGULARIZE WHERE EMP_CODE = :p_emp AND ATTD_DATE = TO_DATE(:p_dt, 'YYYY-MM-DD')",
            "DELETE FROM BCS_ATTD_REG WHERE EMP_CODE = :p_emp AND ATTD_DATE = TO_DATE(:p_dt, 'YYYY-MM-DD')",
        ] as $sql) {
            $b = $fb;
            eppItemExec($sql, $b);
        }
        $db = [':p_id' => (string)$t[0]['ID']];
        eppItemExec("DELETE FROM BCS_ATTD_REGULARIZE_TOUR WHERE ID = TO_NUMBER(:p_id)", $db);
    }
    if (!empty($g)) {
        $gb = [':p_id' => (string)$g[0]['ID']];
        eppItemExec("UPDATE EPORTAL.EPT_EMPLOYEE_GPASS SET STATUS = 'X' WHERE ID = TO_NUMBER(:p_id)", $gb);
    }
    oci_commit($sql___func___con);
    apiResponse(true, "Tour deleted.");
} catch (Throwable $e) {
    oci_rollback($sql___func___con);
    error_log("deleteAttendanceTour: " . $e->getMessage());
    apiResponse(false, "Unable to delete the tour. Nothing was changed.", null, 500);
}
