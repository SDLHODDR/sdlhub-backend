<?php

require_once "tb_head.php";
require_once "tb_auth_common.php";
require_once __DIR__ . "/../common/taskAuthAccess.php";

/* Ticket booking authorization popup: approve (A) or reject (R) one request. */

if (!empty($data['authForm'])) {
    $taskId = trim((string)($data['TASK_ID'] ?? ''));
    $flag = (string)($data['flag'] ?? '');
    if (!ctype_digit($taskId) || !in_array($flag, ['A', 'R'], true)) {
        apiResponse(false, "Invalid ticket request.", null, 422);
    }

    $userTask = tbOpenAuthTask($taskId, (string)$empCode);
    if (empty($userTask['ID'])) {
        // An admin (Maintenance > Pending Authorizations) may decide any open ticket request.
        $userTask = taskAuthCanAct($taskId, '346', (string)$empCode);
    }
    if (empty($userTask['ID'])) {
        apiResponse(false, "This ticket request is not pending with you.", null, 409);
    }

    $remarks = isset($data["AUTH_REMARKS"]) && trim((string)$data["AUTH_REMARKS"]) !== '' ? trim((string)$data["AUTH_REMARKS"]) : null;
    // Same as the bulk reject: the employee is told why.
    if ($flag === 'R' && $remarks === null) {
        apiResponse(false, "Enter the reason for rejection.", ['field' => 'AUTH_REMARKS'], 422);
    }
    if ($remarks !== null && strlen($remarks) > TB_AUTH_REMARKS_MAX) {
        apiResponse(false, "Auth Remarks can be at most " . TB_AUTH_REMARKS_MAX . " characters.", null, 422);
    }

    startQry();
    $problem = tbDecide($userTask, $flag, $remarks, (string)$empCode);
    if ($problem !== null) {
        endQry();
        apiResponse(false, "$problem. Please refresh the list.", null, 409);
    }
    if (!endQry($flag === 'A' ? 'Task Approved' : 'Task Rejected')) {
        apiResponse(false, "Unable to save the decision. Please try again.", null, 500);
    }
    apiResponse(true, $flag === 'A' ? "Record Authroized successfully" : "Record Rejected successfully");
}

apiResponse(false, "Invalid action.", null, 400);
