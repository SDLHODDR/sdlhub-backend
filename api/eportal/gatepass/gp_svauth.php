<?php

require_once "gp_head.php";
require_once "gp_auth_common.php";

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

    // Only an outdoor duty task open for this user (as listed on the authorization page).
    $openTasks = gpOpenAuthTasks($empCode);
    if (($openTasks[$requestId] ?? null) !== $taskId) {
        apiResponse(false, "This outdoor duty request is not pending with you.", null, 409);
    }

    startQry();

    $gpass = gpRequest($requestId);
    if (empty($gpass['ID']) || $gpass['STATUS'] !== 'T') {
        apiResponse(false, "This outdoor duty request is no longer pending.", null, 409);
    }

    $remarks = isset($data["AUTH_REMARKS"]) && $data["AUTH_REMARKS"] !== ''
            ? $data["AUTH_REMARKS"]
            : null;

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
    $taskId = trim((string)($data['TASK_ID'] ?? ''));
    if (!ctype_digit($taskId)) {
        apiResponse(false, "Invalid task.", null, 422);
    }
    startQry();
    $chk = singRec("SELECT * FROM EPT_USER_TASKS WHERE ID = :id", [':id' => $taskId]);
    if (!empty($chk)) {
        // Reviewing the post remarks only closes the review task (21).
        // The outdoor duty stays Approved (A), as in the old ePortal, where an
        // approved request was never changed to Cancelled after the fact.
        taskUpdate('C', "OUtDuty Progress and POST Remarks reviewed", $taskId);
    }
    endQry('Task Clossed');
    apiResponse(true,"Record Clossed successfully");
}

ob_end_flush();
