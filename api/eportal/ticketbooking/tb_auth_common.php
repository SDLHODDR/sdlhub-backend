<?php
/*
 * Ticket booking authorization, shared by the single popup (tb_svauth.php) and the
 * group / bulk approval (tb_svauth_bulk.php), so both do exactly the same steps.
 * Needs tb_head.php (session, $empCode, db helpers).
 */

require_once __DIR__ . "/../common/decisionNotification.php";

// EPT_USER_TASKS.REMARKS is 200 BYTE on some servers (strlen counts bytes).
const TB_AUTH_REMARKS_MAX = 200;

/**
 * The open ticket approval task (346) with this ID that the user can act on (same rule as
 * getTable.php: assigned to them, or unassigned and in one of their profiles); [] otherwise.
 */
function tbOpenAuthTask(string $taskId, string $empCode): array
{
    return plainRec(singRec("
        SELECT eut.*
          FROM EPT_USER_TASKS eut
         WHERE eut.ID = :task_id AND eut.TASK_ID = '346' AND eut.STATUS = 'O'
           AND (eut.EMP_CODE_FOR = :emp_code
                OR (eut.EMP_CODE_FOR IS NULL
                    AND eut.TASK_ID IN (SELECT ept.TASK_ID FROM EPT_PROFILE_TASK ept
                                         WHERE ept.PROFILE_ID IN (SELECT PROFILE_ID FROM EPT_EMP_PROFILE WHERE EMP_CODE = :emp_code))))
    ", [':task_id' => $taskId, ':emp_code' => $empCode]));
}

/**
 * Approves ("A") or rejects ("R") one ticket request from its open task. Must run inside
 * startQry() / endQry(): closes the task, on approval opens the travel desk task (347),
 * sets the request status and tells the employees in the header notifications.
 * The task and the request are locked first and must still be open / pending (T): a
 * double click, two authorisers or a cancel at the same moment cannot decide it twice
 * (an approval twice would give the travel desk two booking tasks). Returns null when
 * done, else the reason it was not decided (nothing written).
 */
function tbDecide(array $userTask, string $flag, ?string $remarks, string $empCode): ?string
{
    $ticketId = (string)$userTask['TRAN_CODE'];

    $task = plainRec(singRec("SELECT STATUS FROM EPT_USER_TASKS WHERE ID = :id FOR UPDATE", [':id' => (string)$userTask['ID']]));
    if (trim((string)($task['STATUS'] ?? '')) !== 'O') {
        return 'Already decided by someone else';
    }
    $request = plainRec(singRec("SELECT STATUS FROM EPT_BCS_TRVLTKT_REQUEST WHERE ID = :id FOR UPDATE", [':id' => $ticketId]));
    if (empty($request)) {
        return 'Ticket request not found';
    }
    if (trim((string)$request['STATUS']) !== 'T') {
        $names = ['N' => 'saved, not sent', 'A' => 'already approved', 'R' => 'already rejected', 'X' => 'cancelled'];
        return 'The request is ' . ($names[trim((string)$request['STATUS'])] ?? 'not pending');
    }

    taskUpdate('C', $remarks, $userTask['ID']);

    if ($flag === 'A') {
        $ticket = plainRec(singRec("
            SELECT a.*, 'Ticket from ' || a.TRVL_FROM_LOC || ' To ' || a.TRVL_TO_LOC || ' Dated ' || a.TRVL_DATE AS NEWTASKDETS
              FROM EPT_BCS_TRVLTKT_REQUEST a
             WHERE a.ID = :id", [':id' => $ticketId]));

        $site = singRec("SELECT PAY_SITE FROM EPT_BCS_EMPLOYEE WHERE EMP_CODE = :emp_code", [':emp_code' => (string)($ticket['EMP_CODE'] ?? '')]);

        // Travel desk task (347) to book the approved ticket.
        executeQry("
            INSERT INTO EPT_BCS_USER_TASKS (ID, TASK_ID, CREATED_ON, CREATED_BY, EXPIRE_ON, STATUS, AUTH_BY, AUTH_ON, REMARKS,
                TRAN_CODE, REF_TASK_ID, TASK_TYPE, UDF_1, TRAN_DESC, SITE_CODE, EMP_CODE_FOR, CHG_ON, UDF_2, TASK_GRP_DESC, IP_ADDR)
            VALUES (NULL, '347', SYSDATE, :created_by, SYSDATE + 2, 'O', NULL, NULL, NULL,
                :tran_code, NULL, 'A', NULL, :tran_desc, :site_code, NULL, SYSDATE, NULL, :grp_desc, NULL)", '', '', [
            ':created_by' => $empCode,
            ':tran_code'  => $ticketId,
            ':tran_desc'  => (string)($ticket['NEWTASKDETS'] ?? ''),
            ':site_code'  => (string)(!empty($site['PAY_SITE']) ? $site['PAY_SITE'] : ($_SESSION['eptSiteCode'] ?? '')),
            ':grp_desc'   => (string)$userTask['TASK_GRP_DESC'],
        ]);
    }

    executeQry("UPDATE EPT_BCS_TRVLTKT_REQUEST SET STATUS = :status, AUTH_BY = :auth_by, AUTH_ON = SYSDATE WHERE ID = :id", '', '',
        [':status' => $flag, ':auth_by' => $empCode, ':id' => $ticketId]);

    tbNotifyDecision($ticketId, $flag === 'A', $remarks, $empCode);
    return null;
}

/**
 * Header bell notification that the ticket request was approved or rejected: to the employee
 * who raised it and, when booked for a colleague, to the travelling employee too.
 * Parsed by parseTicketDecision() in the frontend's notificationText.js.
 */
function tbNotifyDecision(string $ticketId, bool $approved, ?string $remarks, string $approverCode): void
{
    $ticket = tbRequest($ticketId);
    if (empty($ticket['ID'])) return;

    $word = $approved ? 'approved' : 'rejected';
    $mode = trim((string)masterDataLabel(MASTER_TRAVEL_MODE, $ticket['TRVL_MODE']));
    $descr = 'Ticket Booking ' . $word . ': ' . trim(getEmpInfoByCode($approverCode)) . ' has ' . $word . ' the ticket request of '
        . ucwords(strtolower(trim((string)$ticket['PERSON_NAME']))) . ' dated ' . decisionDate($ticket['TRVL_DATE'])
        . ' (' . trim((string)$ticket['TRVL_FROM_LOC']) . ' to ' . trim((string)$ticket['TRVL_TO_LOC']) . ($mode !== '' ? ', ' . $mode : '') . ').'
        . ($approved ? ' It is now with the travel desk for booking.' : '')
        . decisionRemarks($approved, $remarks);

    notifyDecision(
        [$ticket['REQ_BY'], ($ticket['TRVL_EMP'] ?? '') === 'E' ? $ticket['EMP_CODE'] : ''],
        $approverCode,
        $approved ? 'TB_APPROVE' : 'TB_REJECT',
        $descr
    );
}
