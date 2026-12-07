<?php
/*
 * Regularize popup: Delete (old attendance_sv.php?deleteRegl).
 * Request:  POST { screen, emp, fr, to }
 * Response: { message }
 *
 * In one transaction: each regularization of the employee on the dates is deleted; its
 * attendance row too when nothing was punched, else the row is only unlinked. The employee's
 * outdoor-duty pass (EPORTAL gate pass) on the dates is marked cancelled (X), as before.
 */

require_once __DIR__ . "/attendancePopupCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}
$screen = eppAttPopupScreen($empCode, $data);
$employee = eppDaEditableEmployee($empCode, trim((string)($data['emp'] ?? '')), $screen === 'fieldleave');
$emp = $employee['code'];
$fr = eppAttDate($data['fr'] ?? '');
$to = eppAttDate($data['to'] ?? '') ?: $fr;
if ($fr === '' || $to < $fr) {
    apiResponse(false, "Invalid dates.", null, 400);
}
$range = [':p_emp' => $emp, ':p_fr' => $fr, ':p_to' => $to];

try {
    eppApLockEmployee($emp);
    $rows = multiRec(
        "SELECT ID FROM BCS_ATTD_REGULARIZE
          WHERE EMP_CODE = :p_emp AND ATTD_DATE BETWEEN TO_DATE(:p_fr, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD')",
        $range
    ) ?: [];
    foreach ($rows as $r) {
        $b = [':p_emp' => $emp, ':p_rid' => (string)$r['ID']];
        eppItemExec(
            "DELETE FROM BCS_ATTD_REG WHERE EMP_CODE = :p_emp AND REG_ID = TO_NUMBER(:p_rid) AND IN_TIME IS NULL AND OUT_TIME IS NULL",
            $b
        );
        $b2 = $b;
        eppItemExec("UPDATE BCS_ATTD_REG SET REG_ID = NULL WHERE EMP_CODE = :p_emp AND REG_ID = TO_NUMBER(:p_rid)", $b2);
        $b3 = [':p_id' => (string)$r['ID']];
        eppItemExec("DELETE FROM BCS_ATTD_REGULARIZE WHERE ID = TO_NUMBER(:p_id)", $b3);
    }
    $g = multiRec(
        "SELECT ID FROM EPORTAL.EPT_EMPLOYEE_GPASS
          WHERE EMP_CODE = :p_emp AND GPASS_DATE BETWEEN TO_DATE(:p_fr, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD') ORDER BY ID",
        $range
    );
    if (!$rows && empty($g)) {
        eppApFail("There is no regularization on these dates. Please reload.", [], 404);
    }
    if (!empty($g)) {
        $gb = [':p_id' => (string)$g[0]['ID']];
        eppItemExec("UPDATE EPORTAL.EPT_EMPLOYEE_GPASS SET STATUS = 'X' WHERE ID = TO_NUMBER(:p_id)", $gb);
    }
    oci_commit($sql___func___con);
    apiResponse(true, "Regularization deleted.");
} catch (Throwable $e) {
    oci_rollback($sql___func___con);
    error_log("deleteAttendanceRegularize: " . $e->getMessage());
    apiResponse(false, "Unable to delete the regularization. Nothing was changed.", null, 500);
}
