<?php
/*
 * Leave popup: Delete (old attendance_sv.php?deleteLeave).
 * Request:  POST { screen, emp, fr, to }
 * Response: { message }
 *
 * In one transaction: every approved (N) or authorized (A) leave of the employee touching the
 * dates gives its days back to the balance covering it and is deleted; the employee's leave
 * requests covering it (BCS_EMP_LEAVES_TEMP) are marked cancelled (X), as before.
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

try {
    eppApLockEmployee($emp);
    $leaves = eppApLeavesIn($emp, $fr, $to);
    if (!$leaves) {
        eppApFail("There is no leave on these dates. Please reload.", [], 404);
    }
    foreach ($leaves as $l) {
        eppApConsume($emp, (string)$l['LVE_CODE'], $l['FR'], -(float)$l['NO_DAYS']);
        $db = [':p_id' => (string)$l['ID']];
        eppItemExec("DELETE FROM BCS_EMP_LEAVES WHERE ID = TO_NUMBER(:p_id)", $db);
        $tb = [':p_emp' => $emp, ':p_dt' => $l['FR']];
        eppItemExec(
            "UPDATE BCS_EMP_LEAVES_TEMP SET STATUS = 'X' WHERE EMP_CODE = :p_emp AND TO_DATE(:p_dt, 'YYYY-MM-DD') BETWEEN LVE_DATE_FR AND LVE_DATE_TO",
            $tb
        );
    }
    oci_commit($sql___func___con);
    apiResponse(true, count($leaves) . " leave row(s) deleted; the days went back to the balance.");
} catch (Throwable $e) {
    oci_rollback($sql___func___con);
    error_log("deleteAttendanceLeave: " . $e->getMessage());
    apiResponse(false, "Unable to delete the leave. Nothing was changed.", null, 500);
}
