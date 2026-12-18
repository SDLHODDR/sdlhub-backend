<?php
// Shared start-up (session, $data, $empCode, label maps)
require_once __DIR__ . "/../common/moduleHead.php";

/* One ticket request, or [] when the id is unknown. */
function tbRequest($id): array
{
    return plainRec(singRec("SELECT * FROM EPT_BCS_TRVLTKT_REQUEST WHERE ID = :id", [':id' => (string)$id]));
}

/*
 * The request, locked until commit / rollback (two clicks or two tabs cannot both act on
 * it), when the user raised it (REQ_BY: the My Activities list shows only those) and its
 * status is one of $statuses. Otherwise ends the transaction and answers with the reason.
 * Status: N saved, T sent for authorization, A approved, R rejected, X cancelled.
 */
function tbLockOwnRequest(string $id, string $empCode, array $statuses, string $action): array
{
    $ticket = plainRec(singRec("SELECT * FROM EPT_BCS_TRVLTKT_REQUEST WHERE ID = :id FOR UPDATE", [':id' => $id]));
    $refuse = static function (string $message, int $code) {
        endQry();
        apiResponse(false, $message, null, $code);
    };
    if (empty($ticket['ID'])) {
        $refuse("Ticket request not found.", 404);
    }
    if (trim((string)$ticket['REQ_BY']) !== trim($empCode)) {
        $refuse("Only the employee who raised this ticket request can $action it.", 403);
    }
    $status = trim((string)$ticket['STATUS']);
    if (!in_array($status, $statuses, true)) {
        $names = ['N' => 'saved', 'T' => 'pending authorization', 'A' => 'approved', 'R' => 'rejected', 'X' => 'cancelled'];
        $refuse("This ticket request is " . ($names[$status] ?? 'in another status') . ", so you cannot $action it now. Please refresh the list.", 409);
    }
    return $ticket;
}

/*
 * Sends a saved ticket request for authorization: opens the approval task (346)
 * and marks the request T. Returns the task id (false when the insert failed).
 * Site of the task: the travelling employee's pay site, or the user's site for
 * another person.
 */
function tbSendForAuth(array $ticket, string $empCode)
{
    if (($ticket['TRVL_EMP'] ?? '') === 'E') {
        $site = singRec("SELECT PAY_SITE FROM EPT_BCS_EMPLOYEE WHERE EMP_CODE = :emp_code", [':emp_code' => (string)$ticket['EMP_CODE']]);
        $siteCode = (string)($site['PAY_SITE'] ?? '');
    } else {
        $siteCode = (string)($_SESSION['eptSiteCode'] ?? '');
    }

    $taskId = executeQry("
        INSERT INTO EPT_USER_TASKS (ID, TASK_ID, CREATED_ON, CREATED_BY, EXPIRE_ON, STATUS, AUTH_BY, AUTH_ON, REMARKS,
            TRAN_CODE, REF_TASK_ID, TASK_TYPE, UDF_1, TRAN_DESC, SITE_CODE, EMP_CODE_FOR, CHG_ON, UDF_2, TASK_GRP_DESC, IP_ADDR)
        VALUES (NULL, '346', SYSDATE, :created_by, SYSDATE + 2, 'O', NULL, NULL, NULL,
            :tran_code, NULL, 'A', NULL, :tran_desc, :site_code, NULL, SYSDATE, NULL, :person_name, NULL)
        RETURNING ID INTO :taskId", 'taskId', '', [
        ':created_by'  => $empCode,
        ':tran_code'   => (string)$ticket['ID'],
        ':tran_desc'   => 'Ticket Request From ' . $ticket['TRVL_FROM_LOC'] . ' To ' . $ticket['TRVL_TO_LOC'] . ' Dated ' . $ticket['TRVL_DATE'],
        ':site_code'   => $siteCode,
        ':person_name' => (string)$ticket['PERSON_NAME'],
    ]);

    executeQry("UPDATE EPT_BCS_TRVLTKT_REQUEST SET STATUS = 'T' WHERE ID = :id", '', '', [':id' => (string)$ticket['ID']]);

    return $taskId;
}
