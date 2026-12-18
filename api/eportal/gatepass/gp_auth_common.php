<?php
/*
 * Outdoor Duty authorization helpers, shared by gp_svauth.php (one request) and
 * gp_auth_bulk.php (several).
 *
 * Requests are EPT_EMPLOYEE_GPASS rows (T = pending, A = approved, R = rejected,
 * X = cancelled, N = not sent); the authorizer's task is the open EPT_USER_TASKS row
 * (task 349) whose TRAN_CODE is the request ID. Approving also opens the authorizer's
 * "Review Outdoor Duty Post Remarks" task (21), as before.
 */

const GP_AUTH_TASK_ID = 349;
const GP_POST_REMARKS_TASK_ID = 21;

/**
 * The authorizer's open outdoor duty tasks, by request ID: [TRAN_CODE => [user task IDs]].
 * A request can have more than one open task when it was sent for authorization twice.
 * Same visibility as getTable.php: assigned to them, or unassigned and in their profile.
 */
function gpOpenAuthTasks(string $empCode): array
{
    $rows = multiRec("
        SELECT DISTINCT eut.ID, eut.TRAN_CODE
        FROM EPT_USER_TASKS eut
        INNER JOIN EPT_PROFILE_TASK ept ON eut.TASK_ID = ept.TASK_ID
        WHERE eut.TASK_ID = :p_task_id AND eut.STATUS = 'O'
          AND (eut.EMP_CODE_FOR = :p_emp_code
               OR (eut.EMP_CODE_FOR IS NULL
                   AND ept.PROFILE_ID IN (SELECT PROFILE_ID FROM EPT_EMP_PROFILE WHERE EMP_CODE = :p_emp_code2)))
    ", [':p_task_id' => GP_AUTH_TASK_ID, ':p_emp_code' => $empCode, ':p_emp_code2' => $empCode]);

    $tasks = [];
    foreach ($rows ?: [] as $row) {
        if ((string)$row['TRAN_CODE'] !== '') {
            $tasks[(string)$row['TRAN_CODE']][] = (string)$row['ID'];
        }
    }
    return $tasks;
}

/**
 * Closes every other open approval task (349) of a request, e.g. duplicates left when it
 * was sent for authorization twice, so they do not stay in the authorizers' lists.
 */
function gpCloseOtherOpenTasks(bool &$ok, string $requestId, string $keepTaskId, string $empCode): void
{
    gpExec($ok, "
        UPDATE EPT_USER_TASKS
        SET STATUS = 'C', AUTH_BY = :auth_by, AUTH_ON = SYSDATE, CHG_ON = SYSDATE,
            REMARKS = 'Closed: duplicate of an outdoor duty task already handled'
        WHERE TASK_ID = :task_id AND TRAN_CODE = :tran_code AND STATUS = 'O' AND ID <> :keep_id", '',
        [':auth_by' => $empCode, ':task_id' => (string)GP_AUTH_TASK_ID, ':tran_code' => $requestId, ':keep_id' => $keepTaskId]);
}

/** Runs a statement; on failure marks the request failed. Returns executeQry's result. */
function gpExec(bool &$ok, string $sql, string $returnId = '', array $binds = [])
{
    global $qry_____result;
    $result = executeQry($sql, $returnId, '', $binds);
    if ($qry_____result == 1) $ok = false;
    return $result;
}

/* Name and official e-mail of the employee who raised the request. */
function gpRequester(array $gpass): array
{
    return singRec("SELECT SHORT_NAME, EMAIL_ID_OFF FROM EPT_BCS_EMPLOYEE WHERE EMP_CODE = :emp_code",
        [':emp_code' => (string)$gpass['EMP_CODE']]);
}

/* Mail to the employee that the request was APPROVED / REJECTED. */
function gpMailDecision(bool &$ok, array $gpass, array $requester, string $decision, string $empCode): void
{
    global $qry_____result;
    $h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');

    $body = 'Hi<br><br>The Following Outdoor Duty Request has been ' . $decision . '<br><br>'
        . '<b>Employee :</b> ' . $h($requester['SHORT_NAME'] ?? '') . '<br><br>'
        . '<b>Outdoor Date :</b> ' . $h($gpass['GPASS_DATE']) . '<br><br>'
        . '<b>Out Type :</b> ' . $h(masterDataLabel(MASTER_OUTDOOR_DUTY_TYPE, $gpass['OUT_TYPE'])) . '<br><br>'
        . '<b>Remarks :</b> ' . $h($gpass['REMARKS']) . '<br><br>'
        . '<b>Status :</b> <b>' . $decision . '</b><br><br>'
        . '<br>Regards<br>Admin';

    queueEportalMail(
        ($decision === 'APPROVED' ? 'Approved' : 'Rejected') . ' Outdoor Duty Of ' . getEmpInfoByCode($gpass['EMP_CODE']) . ' dated ' . $gpass['GPASS_DATE'],
        $body,
        $requester['EMAIL_ID_OFF'] ?? '',
        'attendance@sdlindia.com',
        'Outdoor Duty',
        $empCode
    );
    if ($qry_____result == 1) $ok = false;
}

/**
 * Header bell notification to the employee that the outdoor duty was approved or rejected,
 * with the approver's remarks.
 * The popup shows it in parts (parseOutdoorDutyDecision() in the frontend's notificationText.js):
 * keep the wording here and there the same.
 */
function gpNotifyDecision(bool &$ok, array $gpass, bool $approved, string $approverCode, ?string $remarks): void
{
    $word = $approved ? 'approved' : 'rejected';
    // Plain text: singRec() HTML-escapes the values, undo that here.
    $plain = static fn($v) => trim(html_entity_decode((string)$v, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    $time = strtotime($plain($gpass['GPASS_DATE']));
    $remarks = trim((string)$remarks);

    $descr = 'Outdoor Duty ' . $word . ': ' . $plain(getEmpInfoByCode($approverCode)) . ' has ' . $word
        . ' your Outdoor Duty request dated ' . ($time ? date('d-M-Y', $time) : $plain($gpass['GPASS_DATE']))
        . ' (' . $plain(masterDataLabel(MASTER_OUTDOOR_DUTY_TYPE, $plain($gpass['OUT_TYPE']))) . ').'
        // Next step for the employee, unless the remarks were already submitted.
        . ($approved && trim((string)($gpass['POST_REMARKS'] ?? '')) === '' ? ' Please submit your Post Meeting Remarks.' : '')
        . ($remarks !== '' ? ($approved ? ' Remarks: ' : ' Reason for rejection: ') . $remarks : '');

    gpExec($ok, "
        INSERT INTO EPT_NOTIFICATION (ID, EMP_CODE, ASON_DATE, ATTN_TYPE, DESCR, VIEWED_ON)
        VALUES (NULL, :emp_code, SYSDATE, :attn_type, :descr, NULL)", '', [
        ':attn_type' => $approved ? 'OD_APPROVE' : 'OD_REJECT', // the column holds 10 characters
        ':emp_code'  => trim((string)$gpass['EMP_CODE']),
        ':descr'     => mb_strcut($descr, 0, 4000, 'UTF-8'),
    ]);
}

/**
 * Rejects an outdoor duty request ($gpass: its EPT_EMPLOYEE_GPASS row): closes the task,
 * marks the request R, queues the mail and tells the employee in the header notifications. Runs inside the caller's startQry()/endQry().
 * Returns true when every step succeeded.
 */
function gpRejectRequest(array $gpass, string $taskId, ?string $remarks, string $empCode): bool
{
    $ok = true;
    $requester = gpRequester($gpass);

    taskUpdate('C', $remarks, $taskId);
    gpCloseOtherOpenTasks($ok, (string)$gpass['ID'], $taskId, $empCode);

    gpExec($ok, "UPDATE EPT_EMPLOYEE_GPASS SET STATUS = 'R', AUTH_BY = :auth_by, AUTH_ON = SYSDATE WHERE ID = :id", '',
        [':auth_by' => $empCode, ':id' => (string)$gpass['ID']]);

    gpMailDecision($ok, $gpass, $requester, 'REJECTED', $empCode);
    gpNotifyDecision($ok, $gpass, false, $empCode, $remarks);

    return $ok;
}

/**
 * Approves an outdoor duty request ($gpass: its EPT_EMPLOYEE_GPASS row): closes the task,
 * marks the request A with a new gatepass number, opens the authorizer's post remarks
 * review task (21), queues the mail and tells the employee in the header notifications. Runs inside the caller's startQry()/endQry().
 * Returns true when every step succeeded.
 */
function gpApproveRequest(array $gpass, string $taskId, ?string $remarks, string $empCode): bool
{
    $ok = true;
    $requester = gpRequester($gpass);

    taskUpdate('C', $remarks, $taskId);
    gpCloseOtherOpenTasks($ok, (string)$gpass['ID'], $taskId, $empCode);
    $gpassNo = singRec("SELECT EPORTAL.EPT_EMPLOYEE_GPASS_SEQ.NEXTVAL AS GPNO FROM DUAL");

    gpExec($ok, "UPDATE EPT_EMPLOYEE_GPASS SET STATUS = 'A', AUTH_BY = :auth_by, AUTH_ON = SYSDATE, GPASS_NO = :gpass_no WHERE ID = :id", '',
        [':auth_by' => $empCode, ':gpass_no' => (string)($gpassNo['GPNO'] ?? ''), ':id' => (string)$gpass['ID']]);

    // Step 2: the employee's post meeting remarks task. If the remarks were already
    // submitted while the request was pending, the approver's review task opens too.
    global $qry_____result;
    gpCreatePostRemarksTask($gpass, $empCode);
    if (trim((string)($gpass['POST_REMARKS'] ?? '')) !== '') {
        gpCreateReviewTask($gpass, $empCode, $empCode);
    }
    if ($qry_____result == 1) $ok = false;

    gpMailDecision($ok, $gpass, $requester, 'APPROVED', $empCode);
    gpNotifyDecision($ok, $gpass, true, $empCode, $remarks);

    return $ok;
}

/**
 * Marks the post meeting remarks of a review task (21) as read: closes the task with the
 * reader as AUTH_BY, mails the employee and adds a bell notification (OD_READ). Must run inside startQry() / endQry().
 * $task = EPT_USER_TASKS row (ID, TRAN_CODE). Used by gp_svauth.php and gp_review_read_bulk.php.
 */
function gpMarkReviewRead(array $task, string $empCode): void
{
    $taskId = (string)$task['ID'];
    taskUpdate('C', 'Post meeting remarks read', $taskId);
    executeQry("UPDATE EPT_USER_TASKS SET AUTH_BY = :auth_by, AUTH_ON = SYSDATE WHERE ID = :id", '', '',
        [':auth_by' => $empCode, ':id' => $taskId]);

    $gpass = gpRequest($task['TRAN_CODE']);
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
            $empCode
        );

        // Header bell notification as well (not only the mail): the employee can now close
        // the post meeting remarks task. Shown in parts by parseOutdoorDutyRead() in the
        // frontend's notificationText.js: keep the wording here and there the same.
        $plain = static fn($v) => trim(html_entity_decode((string)$v, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $time = strtotime($plain($gpass['GPASS_DATE']));
        $employee = trim((string)$gpass['EMP_CODE']);
        if ($employee !== '' && $employee !== trim($empCode)) {
            executeQry("
                INSERT INTO EPT_NOTIFICATION (ID, EMP_CODE, ASON_DATE, ATTN_TYPE, DESCR, VIEWED_ON)
                VALUES (NULL, :emp_code, SYSDATE, 'OD_READ', :descr, NULL)", '', '', [
                ':emp_code' => $employee,
                ':descr'    => mb_strcut('Outdoor Duty remarks read: ' . $plain(getEmpInfoByCode($empCode))
                    . ' has read your Post Meeting Remarks for the Outdoor Duty dated '
                    . ($time ? date('d-M-Y', $time) : $plain($gpass['GPASS_DATE']))
                    . ' (' . $plain(masterDataLabel(MASTER_OUTDOOR_DUTY_TYPE, $plain($gpass['OUT_TYPE']))) . ').'
                    . ' You can now close the task from the Outdoor Duty page.', 0, 4000, 'UTF-8'),
            ]);
        }
    }
}
