<?php

require_once "tb_head.php";

/* Ticket booking: send a saved request for authorization, or resend a rejected one. */

$ticketId = trim((string)($data['ID'] ?? ''));
if (!ctype_digit($ticketId)) {
    apiResponse(false, "Invalid ticket request.", null, 400);
}

if (!empty($data['sendAuth'])) {
    startQry();

    $ticket = tbRequest($ticketId);
    if (!$ticket) {
        apiResponse(false, "Ticket request not found.", null, 404);
    }

    $taskId = tbSendForAuth($ticket, (string)$empCode);

    if (!$taskId || !endQry("Sent for Authorization!")) {
        endQry();
        apiResponse(false, "Unable to send the request for authorization.", null, 500);
    }
    apiResponse(true, "Request sent for Authorization successfully");
}
else if (!empty($data['resendAuth'])) {
    startQry();

    executeQry("UPDATE EPT_USER_TASKS SET STATUS = 'O', AUTH_ON = SYSDATE WHERE TASK_ID = '346' AND TRAN_CODE = :id", '', '',
        [':id' => $ticketId]);
    executeQry("UPDATE EPT_BCS_TRVLTKT_REQUEST SET STATUS = 'T' WHERE ID = :id", '', '', [':id' => $ticketId]);

    if (!endQry()) {
        apiResponse(false, "Unable to resend the request for authorization.", null, 500);
    }
    apiResponse(true, "Request resent for Authorization successfully");
}

apiResponse(false, "Invalid action.", null, 400);
