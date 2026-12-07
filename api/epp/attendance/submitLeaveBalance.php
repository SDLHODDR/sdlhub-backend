<?php
/*
 * Leave Balance: Submit closes the employee's open "Update Employees Leaves" task (emp_leaves),
 * as the old page's Submit (taskUpdate 'C'). Needs a balance in force today.
 * Request:  POST { emp, taskId }
 * Response: the employee's page data {employee, rows, taskId}.
 */

require_once __DIR__ . "/leaveBalanceCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}
eppAttAccess($empCode, 'leave_balance');

$taskId = trim((string)($data['taskId'] ?? ''));
$employee = eppAttEmployee($empCode, trim((string)($data['emp'] ?? '')), true);
if (!ctype_digit($taskId) || !$employee) {
    apiResponse(false, "Invalid request.", null, 400);
}

try {
    if (!eppLbRows($employee['code'])) {
        apiResponse(false, "Please add the employee's leave balances first.", null, 400);
    }
    $b = [
        ':p_id' => $taskId, ':p_emp' => $employee['code'], ':p_by' => mb_substr(mb_strtoupper($empCode), 0, 20),
        ':p_ip' => mb_substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 100),
    ];
    $n = eppItemExec(
        "UPDATE BCS_USER_TASKS SET STATUS = 'C', AUTH_BY = :p_by, AUTH_ON = SYSDATE, REMARKS = NULL, IP_ADDR = :p_ip
          WHERE ID = TO_NUMBER(:p_id) AND TRAN_CODE = :p_emp AND STATUS = 'O' AND TASK_ID = " . EPP_ATT_LEAVE_TASK_ID,
        $b
    );
    if ($n !== 1) {
        eppAttFail("This task was already closed. Please reload.", [], 409);
    }
    eppTaskLog($taskId, EPP_ATT_LEAVE_TASK_ID, $employee['code'], eppTaskSite(), 'C', null, $empCode);
    oci_commit($sql___func___con);
    apiResponse(true, "Task is closed.", eppLbEmployeeData($employee));
} catch (Throwable $e) {
    oci_rollback($sql___func___con);
    error_log("submitLeaveBalance: " . $e->getMessage());
    apiResponse(false, "Unable to close the task. Nothing was changed.", null, 500);
}
