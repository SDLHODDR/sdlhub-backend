<?php

require_once "tb_head.php";

/* Ticket booking: send a saved request for authorization, or resend a rejected one. */

$ticketId = trim((string)($data['ID'] ?? ''));
if (!ctype_digit($ticketId)) {
    apiResponse(false, "Invalid ticket request.", null, 400);
}

if (!empty($data['sendAuth'])) {
    startQry();

    // Only the requester, and only a saved request (one already sent has its task).
    $ticket = tbLockOwnRequest($ticketId, (string)$empCode, ['N'], 'send');

    $taskId = tbSendForAuth($ticket, (string)$empCode);

    if (!$taskId || !endQry("Sent for Authorization!")) {
        endQry();
        apiResponse(false, "Unable to send the request for authorization.", null, 500);
    }
    apiResponse(true, "Request sent for Authorization successfully");
}
else if (!empty($data['resendAuth'])) {
    startQry();

    // Only the requester, and only a rejected request.
    $ticket = tbLockOwnRequest($ticketId, (string)$empCode, ['R'], 'resend');

    // Reopen the request's latest approval task, with a new 2-day deadline; when it has
    // none (very old data) open a new one.
    $last = plainRec(singRec("SELECT MAX(ID) ID FROM EPT_USER_TASKS WHERE TASK_ID = '346' AND TRAN_CODE = :id", [':id' => $ticketId]));
    if (!empty($last['ID'])) {
        executeQry("UPDATE EPT_USER_TASKS SET STATUS = 'O', AUTH_ON = SYSDATE, EXPIRE_ON = SYSDATE + 2, CHG_ON = SYSDATE
                     WHERE ID = :task_id", '', '', [':task_id' => (string)$last['ID']]);
        executeQry("UPDATE EPT_BCS_TRVLTKT_REQUEST SET STATUS = 'T' WHERE ID = :id", '', '', [':id' => $ticketId]);
        $ok = endQry();
    } else {
        $ok = tbSendForAuth($ticket, (string)$empCode) && endQry();
    }

    if (!$ok) {
        endQry();
        apiResponse(false, "Unable to resend the request for authorization.", null, 500);
    }
    apiResponse(true, "Request resent for Authorization successfully");
}

apiResponse(false, "Invalid action.", null, 400);
