<?php
// Shared start-up (session, $data, $empCode, label maps)
require_once __DIR__ . "/../common/moduleHead.php";

/* One ticket request, or [] when the id is unknown. */
function tbRequest($id): array
{
    return plainRec(singRec("SELECT * FROM EPT_BCS_TRVLTKT_REQUEST WHERE ID = :id", [':id' => (string)$id]));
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
