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

const GP_OUT_TYPES = [
    'OD' => 'Out For Full Day',
    'OI' => 'In/Out Same Day',
    'FO' => 'First Half Out',
    'SO' => 'Second Half Out',
    'FW' => 'Field Work',
    'TO' => 'Tour',
];

/**
 * The authorizer's open outdoor duty tasks, by request ID: [TRAN_CODE => user task ID].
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
            $tasks[(string)$row['TRAN_CODE']] = (string)$row['ID'];
        }
    }
    return $tasks;
}

/** Runs a statement; on failure marks the request failed. Returns executeQry's result. */
function gpExec(bool &$ok, string $sql, string $returnId = '')
{
    global $qry_____result;
    $result = executeQry($sql, $returnId);
    if ($qry_____result == 1) $ok = false;
    return $result;
}

/**
 * Rejects an outdoor duty request ($gpass: its EPT_EMPLOYEE_GPASS row): closes the task,
 * marks the request R and queues the mail. Runs inside the caller's startQry()/endQry().
 * Returns true when every step succeeded.
 */
function gpRejectRequest(array $gpass, string $taskId, ?string $remarks, string $empCode): bool
{
    $ok = true;
    $empmail = singRec("select short_name ,email_id_off from EPT_bcs_employee where emp_code='" . $gpass['EMP_CODE'] . "'");

    taskUpdate('C', $remarks, $taskId);

    gpExec($ok, "update ept_employee_gpass set STATUS='R', auth_by='" . $empCode . "', auth_on=sysdate where ID='" . $gpass['ID'] . "' ");

    if (!isMailSkipped($empmail['EMAIL_ID_OFF'] ?? '')) {
        $mailBody = 'Hi
						<br><br> The Following Outdoor Duty Request has been REJECTED
						<br>
						<br><br>
						<b>  Employee  :</b> ' . ($empmail['SHORT_NAME'] ?? '') . '<br><br>
                            <b>  Outdoor Date :</b> ' . $gpass['GPASS_DATE'] . '<br><br>
                            <b>  Out Type : </b> ' . (GP_OUT_TYPES[$gpass['OUT_TYPE']] ?? $gpass['OUT_TYPE']) . ' <br><br>
                            <b>  Remarks : </b> ' . $gpass['REMARKS'] . ' <br><br>
                            <b>  Status :</b> <b>REJECTED</b> <br><br>
						<br><br> Regards<br> Admin';

        $mailBody = addslashes($mailBody);

        $insert_id = gpExec($ok, "INSERT INTO EPT_bcs_mailbox_epp (ID,SUBJECT,MAIL_BODY,ATTACHMENT,STATUS,CHG_ON,CHG_BY,MAIL_DESCR)
            values(
              null,
           ' Rejected Outdoor Duty Of " . getEmpInfoByCode($gpass['EMP_CODE']) . " dated " . $gpass['GPASS_DATE'] . "',
              '" . trim($mailBody) . "',
              null,
              'N',
              SYSDATE,
              '" . $empCode . "',
              'Outdoor Duty')
              returning ID into :newId", 'newId');

        gpExec($ok, "INSERT INTO EPT_bcs_mailbox_epp_details(ID,MAIL_ID,EMAIL_TO,EMAIL_CC,EMAIL_BCC) values(null,'" . $insert_id . "', '" . strtolower($empmail['EMAIL_ID_OFF'] ?? '') . " ','attendance@sdlindia.com',null)");
    }

    return $ok;
}

/**
 * Approves an outdoor duty request ($gpass: its EPT_EMPLOYEE_GPASS row): closes the task,
 * marks the request A with a new gatepass number, opens the authorizer's post remarks
 * review task (21) and queues the mail. Runs inside the caller's startQry()/endQry().
 * Returns true when every step succeeded.
 */
function gpApproveRequest(array $gpass, string $taskId, ?string $remarks, string $empCode): bool
{
    $ok = true;
    $empmail = singRec("select short_name ,email_id_off from EPT_bcs_employee where emp_code='" . $gpass['EMP_CODE'] . "'");

    taskUpdate('C', $remarks, $taskId);
    $gpass_no = singRec("SELECT EPORTAL.EPT_EMPLOYEE_GPASS_SEQ.NEXTVAL AS GPNO FROM dual");

    gpExec($ok, "update ept_employee_gpass set STATUS='A', auth_by='" . $empCode . "', auth_on=sysdate, gpass_no='" . ($gpass_no['GPNO'] ?? '') . "' where ID='" . $gpass['ID'] . "' ");

    gpExec($ok, "insert into EPT_USER_TASKS (
        ID, TASK_ID, CREATED_ON, CREATED_BY, EXPIRE_ON, STATUS, AUTH_BY, AUTH_ON, REMARKS, TRAN_CODE, REF_TASK_ID, TASK_TYPE, UDF_1, TRAN_DESC, SITE_CODE, EMP_CODE_FOR, CHG_ON, UDF_2, TASK_GRP_DESC, IP_ADDR) values (
        null, '" . GP_POST_REMARKS_TASK_ID . "', sysdate,'" . $empCode . "' , (sysdate+2), 'O', null, null, null, '" . $gpass['ID'] . "', null, 'A', null, 'Review Outdoor Duty Post Remarks ', '" . ($_SESSION['eptSiteCode'] ?? '') . "', '" . $empCode . "', sysdate, '', '" . getEmpInfoByCode($gpass['EMP_CODE']) . "', '') returning ID into :taskIdPM", 'taskIdPM');

    $mailBody = 'Hi
		<br><br> The Following Outdoor Duty Request has been APPROVED
	    <br>
	    <br><br>
	    <b>  Employee  :</b> ' . ($empmail['SHORT_NAME'] ?? '') . '<br><br>
			   <b>  Outdoor Date :</b> ' . $gpass['GPASS_DATE'] . '<br><br>
			   <b>  Out Type : </b> ' . (GP_OUT_TYPES[$gpass['OUT_TYPE']] ?? $gpass['OUT_TYPE']) . ' <br><br>
			   <b>  Remarks : </b> ' . $gpass['REMARKS'] . ' <br><br>
			   <b>  Status :</b> <b>APPROVED</b> <br><br>
	    <br><br> Regards<br> Admin';
    $mailBody = addslashes($mailBody);

    $insert_id = gpExec($ok, "INSERT INTO EPT_bcs_mailbox_epp
        (ID,SUBJECT,MAIL_BODY,ATTACHMENT,STATUS,CHG_ON,CHG_BY,MAIL_DESCR)
        values(
           null,
           ' Approved Outdoor Duty Of " . getEmpInfoByCode($gpass['EMP_CODE']) . " dated " . $gpass['GPASS_DATE'] . "',
            '" . trim($mailBody) . "',
            null,
            'N',
            SYSDATE,
            '" . $empCode . "',
            'Outdoor Duty')
            returning ID into :newId", 'newId');

    gpExec($ok, "INSERT INTO EPT_bcs_mailbox_epp_details(ID,MAIL_ID,EMAIL_TO,EMAIL_CC,EMAIL_BCC) values(null,'" . $insert_id . "', '" . strtolower($empmail['EMAIL_ID_OFF'] ?? '') . " ','attendance@sdlindia.com',null)");

    return $ok;
}
