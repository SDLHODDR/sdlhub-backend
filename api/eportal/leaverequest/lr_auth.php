<?php
/*
 * Approve (flag A) or reject (flag R) one leave request from the Leaves Authorization popup.
 * POST { authForm: true, flag, ID (request), TASK_ID (user task), EMP_CODE, AUTH_REMARKS }.
 * The steps themselves are in lr_auth_common.php (shared with lr_auth_bulk.php).
 */

require_once "lr_head.php";
require_once "lr_auth_common.php";
require_once __DIR__ . "/../common/taskAuthAccess.php";

if ($data['authForm'] == true)
{
    $requestId = trim((string)($data['ID'] ?? ''));
    $taskId = trim((string)($data['TASK_ID'] ?? ''));
    if (!ctype_digit($requestId) || !ctype_digit($taskId)) {
        apiResponse(false, "Invalid leave request.", null, 422);
    }

    // Only a leave task open for this user (as listed on the Leaves Authorization page),
    // or any open leave task for an admin (Maintenance > Pending Authorizations).
    $openTasks = lrOpenLeaveTasks($empCode);
    if (($openTasks[$requestId] ?? null) !== $taskId
        && empty(taskAuthCanAct($taskId, (string)LR_LEAVE_TASK_ID, (string)$empCode, $requestId))) {
        apiResponse(false, "This leave request is not pending with you.", null, 409);
    }

    startQry();

    $get_temp_leave = plainRec(singRec("SELECT * FROM EPT_BCS_EMP_LEAVES_TEMP WHERE ID = :id", [':id' => (string)$requestId]));
    if (empty($get_temp_leave['ID']) || $get_temp_leave['STATUS'] !== 'T') {
        apiResponse(false, "This leave request is no longer pending.", null, 409);
    }

    $remarks = isset($data["AUTH_REMARKS"]) && $data["AUTH_REMARKS"] !== ''
            ? $data["AUTH_REMARKS"]
            : null;

    if ($data['flag'] == 'R')
    {
        // The employee is told why the leave was rejected.
        if (trim((string)$remarks) === '') {
            apiResponse(false, "Enter the reason for rejection.", null, 422);
        }
        $ok = lrRejectRequest($get_temp_leave, $taskId, $remarks, $empCode);
        if (!$ok) forceRollback('lr_auth reject failed');
        endQry();
        apiResponse($ok, $ok ? "Record Rejected successfully" : "Unable to reject the leave request.");

    } else if ($data['flag'] == 'A') {
        $leaveEmpCode = trim((string)($data['EMP_CODE'] ?? '')) ?: $get_temp_leave['EMP_CODE'];
        $ok = lrApproveRequest($get_temp_leave, $taskId, $remarks, $leaveEmpCode);
        if (!$ok) forceRollback('lr_auth approve failed');
        endQry();
        apiResponse($ok, $ok ? "Record Authroized successfully" : "Unable to approve the leave request.");
    }
}

ob_end_flush();
