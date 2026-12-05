<?php

require_once "tb_head.php";

/* Ticket booking authorization popup: approve (A) or reject (R) one request. */

if (!empty($data['authForm'])) {
    $taskId = trim((string)($data['TASK_ID'] ?? ''));
    $flag = (string)($data['flag'] ?? '');
    if (!ctype_digit($taskId) || !in_array($flag, ['A', 'R'], true)) {
        apiResponse(false, "Invalid ticket request.", null, 422);
    }

    // Only an open ticket task this user can see on the authorization page (same rule as
    // getTable.php: assigned to them, or unassigned and in one of their profiles).
    $userTask = singRec("
        SELECT eut.*
          FROM EPT_USER_TASKS eut
         WHERE eut.ID = :task_id AND eut.TASK_ID = '346' AND eut.STATUS = 'O'
           AND (eut.EMP_CODE_FOR = :emp_code
                OR (eut.EMP_CODE_FOR IS NULL
                    AND eut.TASK_ID IN (SELECT ept.TASK_ID FROM EPT_PROFILE_TASK ept
                                         WHERE ept.PROFILE_ID IN (SELECT PROFILE_ID FROM EPT_EMP_PROFILE WHERE EMP_CODE = :emp_code))))
    ", [':task_id' => $taskId, ':emp_code' => (string)$empCode]);

    if (empty($userTask['ID'])) {
        apiResponse(false, "This ticket request is not pending with you.", null, 409);
    }

    $remarks = isset($data["AUTH_REMARKS"]) && $data["AUTH_REMARKS"] !== '' ? $data["AUTH_REMARKS"] : null;
    $ticketId = (string)$userTask['TRAN_CODE'];

    startQry();

    taskUpdate('C', $remarks, $userTask['ID']);

    if ($flag === 'A') {
        $ticket = singRec("
            SELECT a.*, 'Ticket from ' || a.TRVL_FROM_LOC || ' To ' || a.TRVL_TO_LOC || ' Dated ' || a.TRVL_DATE AS NEWTASKDETS
              FROM EPT_BCS_TRVLTKT_REQUEST a
             WHERE a.ID = :id", [':id' => $ticketId]);

        $site = singRec("SELECT PAY_SITE FROM EPT_BCS_EMPLOYEE WHERE EMP_CODE = :emp_code", [':emp_code' => (string)($ticket['EMP_CODE'] ?? '')]);

        // Travel desk task (347) to book the approved ticket.
        executeQry("
            INSERT INTO EPT_BCS_USER_TASKS (ID, TASK_ID, CREATED_ON, CREATED_BY, EXPIRE_ON, STATUS, AUTH_BY, AUTH_ON, REMARKS,
                TRAN_CODE, REF_TASK_ID, TASK_TYPE, UDF_1, TRAN_DESC, SITE_CODE, EMP_CODE_FOR, CHG_ON, UDF_2, TASK_GRP_DESC, IP_ADDR)
            VALUES (NULL, '347', SYSDATE, :created_by, SYSDATE + 2, 'O', NULL, NULL, NULL,
                :tran_code, NULL, 'A', NULL, :tran_desc, :site_code, NULL, SYSDATE, NULL, :grp_desc, NULL)", '', '', [
            ':created_by' => (string)$empCode,
            ':tran_code'  => $ticketId,
            ':tran_desc'  => (string)($ticket['NEWTASKDETS'] ?? ''),
            ':site_code'  => (string)(!empty($site['PAY_SITE']) ? $site['PAY_SITE'] : ($_SESSION['eptSiteCode'] ?? '')),
            ':grp_desc'   => (string)$userTask['TASK_GRP_DESC'],
        ]);
    }

    executeQry("UPDATE EPT_BCS_TRVLTKT_REQUEST SET STATUS = :status, AUTH_BY = :auth_by, AUTH_ON = SYSDATE WHERE ID = :id", '', '',
        [':status' => $flag, ':auth_by' => (string)$empCode, ':id' => $ticketId]);

    if (!endQry($flag === 'A' ? 'Task Approved' : 'Task Rejected')) {
        apiResponse(false, "Unable to save the decision. Please try again.", null, 500);
    }
    apiResponse(true, $flag === 'A' ? "Record Authroized successfully" : "Record Rejected successfully");
}

apiResponse(false, "Invalid action.", null, 400);
