<?php

require_once "gp_head.php";
require_once "gp_auth_common.php";
require_once __DIR__ . "/../common/taskAuthAccess.php";

/*
 * Outdoor Duty authorization popup.
 *  authForm + flag A / R : approve or reject one request (steps in gp_auth_common.php,
 *                          shared with gp_auth_bulk.php);
 *  closeTask             : close the post remarks review task (21).
 */

if ($data['authForm'] == true)
{
    $requestId = trim((string)($data['ID'] ?? ''));
    $taskId = trim((string)($data['TASK_ID'] ?? ''));
    if (!ctype_digit($requestId) || !ctype_digit($taskId)) {
        apiResponse(false, "Invalid outdoor duty request.", null, 422);
    }

    // Only an outdoor duty task open for this user (as listed on the authorization page),
    // or any open one for an admin (Maintenance > Pending Authorizations).
    $openTasks = gpOpenAuthTasks($empCode);
    if (!in_array($taskId, $openTasks[$requestId] ?? [], true)
        && empty(taskAuthCanAct($taskId, (string)GP_AUTH_TASK_ID, (string)$empCode, $requestId))) {
        apiResponse(false, "This outdoor duty request is not pending with you.", null, 409);
    }

    startQry();

    $gpass = gpRequest($requestId);
    if (empty($gpass['ID'])) {
        apiResponse(false, "Outdoor duty request not found.", null, 404);
    }
    if ($gpass['STATUS'] !== 'T') {
        // Already approved / rejected / cancelled, but a task was left open (e.g. a
        // duplicate from sending it twice): close the leftover tasks, as the bulk screen does.
        $okClose = true;
        taskUpdate('C', 'Closed: outdoor duty request already handled', $taskId);
        gpCloseOtherOpenTasks($okClose, $requestId, $taskId, $empCode);
        endQry();
        $done = ['A' => 'approved', 'R' => 'rejected', 'X' => 'cancelled'][$gpass['STATUS']] ?? 'handled';
        apiResponse(false, "This outdoor duty request was already {$done}. It has been removed from your list.", ["refresh" => true], 409);
    }

    $remarks = isset($data["AUTH_REMARKS"]) && $data["AUTH_REMARKS"] !== ''
            ? $data["AUTH_REMARKS"]
            : null;

    // Saved in EPT_USER_TASKS / EPT_USER_TASKS_LOG.REMARKS: 500 BYTE (strlen counts bytes).
    if ($remarks !== null && strlen((string)$remarks) > 500) {
        apiResponse(false, "Auth Remarks can be at most 500 characters.", null, 400);
    }

    if ($data['flag'] == 'R')
	{
        $ok = gpRejectRequest($gpass, $taskId, $remarks, $empCode);
        if (!$ok) forceRollback('gp_svauth reject failed');

        $chk = singRec("SELECT * FROM EPT_USER_TASKS WHERE ID = :id", [':id' => $taskId]);

        endQry('Task Rejected');

        apiResponse(
            $ok,
            $ok ? "Record Rejected successfully" : "Unable to reject the outdoor duty request.",
            [ "chkTask" => $chk]
        );

    } else if ($data['flag'] == 'A') {
        $ok = gpApproveRequest($gpass, $taskId, $remarks, $empCode);
        if (!$ok) forceRollback('gp_svauth approve failed');
        endQry('Task Approved');
        apiResponse($ok, $ok ? "Record Authroized successfully" : "Unable to approve the outdoor duty request.");
    }
} else if (!empty($data['closeTask'])) {
    /*
     * Step 4: the approver marks the post meeting remarks as read. Read = the review task
     * (21) closed; its AUTH_ON is the read time. The request stays Approved; the employee
     * is mailed and can now close their post remarks task (gp_auth.php closePostTask).
     */
    $taskId = trim((string)($data['TASK_ID'] ?? ''));
    if (!ctype_digit($taskId)) {
        apiResponse(false, "Invalid task.", null, 422);
    }
    $chk = singRec("SELECT ID, TASK_ID, STATUS, EMP_CODE_FOR, TRAN_CODE FROM EPT_USER_TASKS WHERE ID = :id", [':id' => $taskId]);
    if (empty($chk['ID']) || (string)$chk['TASK_ID'] !== GP_TASK_REVIEW
        || ((string)$chk['EMP_CODE_FOR'] !== (string)$empCode && !taskAuthIsAdmin((string)$empCode))) {
        apiResponse(false, "This review is not pending with you.", null, 409);
    }
    if ($chk['STATUS'] !== 'O') {
        apiResponse(false, "These remarks are already marked as read.", ["refresh" => true], 409);
    }

    startQry();
    taskUpdate('C', 'Post meeting remarks read', $taskId);
    executeQry("UPDATE EPT_USER_TASKS SET AUTH_BY = :auth_by, AUTH_ON = SYSDATE WHERE ID = :id", '', '',
        [':auth_by' => (string)$empCode, ':id' => $taskId]);

    $gpass = gpRequest($chk['TRAN_CODE']);
    if (!empty($gpass['ID'])) {
        $h = fn($v) => htmlspecialchars(html_entity_decode((string)$v, ENT_QUOTES, 'UTF-8'), ENT_QUOTES, 'UTF-8');
        $reader = ucwords(strtolower(getEmpInfoByCode($empCode)));
        queueEportalMail(
            'Post Meeting Remarks read - Outdoor Duty dated ' . $gpass['GPASS_DATE'],
            'Hi ' . $h(ucwords(strtolower(getEmpInfoByCode($gpass['EMP_CODE'])))) . ',<br><br>'
                . $h($reader) . ' has read your Post Meeting Remarks for the outdoor duty dated <b>' . $h($gpass['GPASS_DATE']) . '</b>.<br><br>'
                . 'You can now close the task from the Outdoor Duty page.<br><br>Regards<br>Admin',
            gpOfficeEmail($gpass['EMP_CODE']),
            null,
            'Outdoor Duty',
            (string)$empCode
        );
    }

    if (!endQry('Post meeting remarks read')) {
        apiResponse(false, "Unable to mark the remarks as read.", null, 500);
    }
    apiResponse(true, "Marked as read.");
}

ob_end_flush();
