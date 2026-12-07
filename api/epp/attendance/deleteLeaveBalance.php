<?php
/*
 * Leave Balance: delete one balance (only while nothing of it was consumed).
 * Request:  POST { id, emp }
 * Response: the employee's page data {employee, rows, taskId}.
 */

require_once __DIR__ . "/leaveBalanceCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}
eppAttAccess($empCode, 'leave_balance');

$id = trim((string)($data['id'] ?? ''));
$employee = eppAttEmployee($empCode, trim((string)($data['emp'] ?? '')), true);
if (!ctype_digit($id) || !$employee) {
    apiResponse(false, "Invalid request.", null, 400);
}

try {
    $b = [':p_id' => $id, ':p_emp' => $employee['code']];
    $n = eppItemExec("DELETE FROM BCS_LEAVE_BALANCE WHERE ID = TO_NUMBER(:p_id) AND EMP_CODE = :p_emp AND NVL(CONS_DAYS, 0) = 0", $b);
    if ($n !== 1) {
        eppAttFail("This balance can't be deleted: it no longer exists or leave was already taken from it. Please reload.", [], 409);
    }
    oci_commit($sql___func___con);
    apiResponse(true, "Leave balance deleted.", eppLbEmployeeData($employee));
} catch (Throwable $e) {
    oci_rollback($sql___func___con);
    error_log("deleteLeaveBalance: " . $e->getMessage());
    apiResponse(false, "Unable to delete the leave balance. Nothing was changed.", null, 500);
}
