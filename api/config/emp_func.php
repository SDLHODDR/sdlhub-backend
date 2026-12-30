<?php

require_once __DIR__ . "/env.php";

/* True when mails must not be queued for this address (see MAIL_SKIP_EMAILS in env.php). */
function isMailSkipped($email)
{
	$skip = array_filter(array_map(
		fn($e) => strtolower(trim($e)),
		explode(",", $_ENV["MAIL_SKIP_EMAILS"] ?? "")
	));

	return in_array(strtolower(trim((string)$email)), $skip, true);
}

/**
 * Queues one mail in the ePortal mail queue (EPT_BCS_MAILBOX_EPP + EPT_BCS_MAILBOX_EPP_DETAILS),
 * inside the caller's transaction. Every value is a bind variable, so a quote in a name or
 * remark is stored as typed instead of breaking the INSERT.
 * Returns the mail id, or 0 when there is no address or it is in MAIL_SKIP_EMAILS.
 * $ignoreSkip: queue it even for an address in MAIL_SKIP_EMAILS (an OTP the employee asked for).
 */
function queueEportalMail(string $subject, string $body, ?string $to, ?string $cc, string $descr, string $chgBy, bool $ignoreSkip = false)
{
	$to = strtolower(trim((string)$to));
	if ($to === '' || (!$ignoreSkip && isMailSkipped($to))) {
		return 0;
	}

	$mailId = executeQry("
		INSERT INTO EPT_BCS_MAILBOX_EPP (ID, SUBJECT, MAIL_BODY, ATTACHMENT, STATUS, CHG_ON, CHG_BY, MAIL_DESCR)
		VALUES (NULL, :subject, :body, NULL, 'N', SYSDATE, :chg_by, :descr)
		RETURNING ID INTO :mid", 'mid', '',
		[':subject' => $subject, ':body' => trim($body), ':chg_by' => $chgBy, ':descr' => $descr]);

	if ($mailId) {
		executeQry("
			INSERT INTO EPT_BCS_MAILBOX_EPP_DETAILS (ID, MAIL_ID, EMAIL_TO, EMAIL_CC, EMAIL_BCC)
			VALUES (NULL, :mail_id, :email_to, :email_cc, NULL)", '', '',
			[':mail_id' => (string)$mailId, ':email_to' => $to, ':email_cc' => $cc]);
	}

	return $mailId;
}

function getEmpInfoByCode($id)
{
	// Guest users (config/guest.php) are not in EPT_BCS_EMPLOYEE: "Name (Company)".
	if (preg_match('/^G\d{5}$/', trim((string)$id))) {
		require_once __DIR__ . '/guest.php';
		return guestName($id);
	}
	$EmpName = singRec("SELECT EMP_FNAME, EMP_LNAME 
								FROM EPT_bcs_employee
								WHERE emp_code = :emp_code", [':emp_code' => (string)$id]);
	$name = $EmpName['EMP_FNAME'] . ' ' . $EmpName['EMP_LNAME'];
	return ucwords(strtolower($name));
}

function getEmpInfoByCodeHR($id)
{
	$EmpName = singRec("SELECT FNAME,LNAME 
							FROM HR_EMPLOYEE_INFO
							WHERE EMP_CODE = :emp_code", [':emp_code' => (string)$id]);
	$name = $EmpName['FNAME'] . ' ' . $EmpName['LNAME'];
	return ucwords(strtolower($name));
}

function getEmpoffice($empId)
{
	$res = singRec("SELECT ddmonyyyy(b.doj)doj , ddmonyyyy(b.dol)dol , get_division_name(a.divsn_id)div , get_dept_name(a.dept_id)dept , 
							get_design_name(a.desi_id)desig , get_org_loc_name(org_loc_id)loc , a.org_id,a.divsn_id,a.dept_id,c.company,d.TITLE_DESC
							FROM hr_emp_office_det a 
							inner join hr_employee_info b on a.emp_code=b.emp_code
							inner join hr_organogram c on a.org_id = c.id 
							inner join hr_titles d on d.title_id = b.title
							where trunc(sysdate) between effec_from and nvl(effec_to , '01-Mar-3000') and a.emp_code = :emp_code", [':emp_code' => (string)$empId]);
	return $res;
}

function findParentOrgEmp($empCode)
{
	$office = singRec("SELECT  ORG_ID,ORG_LOC_ID FROM 
			(SELECT ORG_ID ,ORG_LOC_ID FROM HRMSLIVE.HR_EMP_OFFICE_DET 
				WHERE emp_code = :emp_code order by EFFEC_TO desc 
			) WHERE ROWNUM=1", [':emp_code' => (string)$empCode]);

	$report = singRec("SELECT PARENT_ORGID , PARENT_LOCID from hrmslive.hr_org_loc_parent 
						WHERE org_id = :org_id and 
						SYSDATE between effec_from and nvl(effec_to , '01-Mar-3000') 
						and ORG_LOC_ID = :org_loc_id",
						[':org_id' => (string)($office['ORG_ID'] ?? ''), ':org_loc_id' => (string)($office['ORG_LOC_ID'] ?? '')]);

	$orgEmp = singRec("SELECT HO.EMP_CODE FROM hrmslive.HR_EMPLOYEE_INFO HO
					INNER JOIN hrmslive.HR_EMP_OFFICE_DET HD ON HD.EMP_CODE = HO.EMP_CODE
					WHERE HD.ORG_ID = :org_id
					AND HD.ORG_LOC_ID = :org_loc_id AND HO.STATUS='A'",
					[':org_id' => (string)($report['PARENT_ORGID'] ?? ''), ':org_loc_id' => (string)($report['PARENT_LOCID'] ?? '')]);

	return $orgEmp['EMP_CODE'] ?? null;
}

function getbtwn_twodate($fromDate, $toDate, $format = 'd-M-Y')
{
	$dates = array();
	$current = strtotime($fromDate);
	$date2 = strtotime($toDate);
	$stepVal = '+1 day';
	while ($current <= $date2) {
		$dates[] = date($format, $current);
		$current = strtotime($stepVal, $current);
	}
	return $dates;
}

function generateTask(
	$task_grp = null,
	$tran_code = null,
	$tran_desc = null,
	$user = null,
	$status = null,
	$remarks = null,
	$ref_task_id = null,
	$emp_code_for = null,
	$created_on = null,
	$task_grp_desc = null,
	$siteCode = null,
	$udf1 = null,
	$udf2 = null
) {
	if (empty($user)) {
		$user = $_SESSION['emp_code'];  // $_SESSION['ept']['eptuserId'];
	}
	if (empty($status)) {
		$status = 'O';
	}
	$tsk = singRec("SELECT * FROM EPT_TASK_MASTER WHERE TASK_GRP = :task_grp", [':task_grp' => (string)$task_grp]);
	$site = (string)($siteCode ? $siteCode : ($_SESSION['ept']['eptSiteCode'] ?? ''));
	$tranCode = trim(strtoupper((string)$tran_code));

	// Every value is a bind variable, so a quote in a name or remark is stored as typed.
	// NVL(:created_on, SYSDATE) and "+ :expiry_days" convert exactly as the old quoted text did.
	$common = [
		':task_id'     => trim(strtoupper((string)$tsk['ID'])),
		':created_on'  => (string)$created_on,
		':created_by'  => trim(strtoupper((string)$user)),
		':expiry_days' => (string)$tsk['EXPIRY_DAYS'],
		':status'      => (string)$status,
		':tran_code'   => $tranCode,
		':remarks'     => (string)$remarks,
		':ref_task_id' => (string)$ref_task_id,
	];
	$taskLog = function ($newId, $empCodeFor) use ($tsk, $tranCode, $site, $status, $remarks) {
		execQry(array(
			'type' => 'insert', 'table' => 'EPT_USER_TASKS_LOG', 'bind' => true,
			'data' => array(
				'USER_TASKID' => $newId, 'TASK_ID' => $tsk['ID'], 'TRAN_CODE' => $tranCode,
				'SITE_CODE' => $site, 'STATUS' => $status, 'REMARKS' => $remarks,
				'EMP_CODE_FOR' => $empCodeFor, 'IP_ADDR' => $_SERVER['REMOTE_ADDR'] ?? '',
				'CHG_ON' => 'SYSDATE', 'CHG_BY' => $_SESSION['ept']['eptuserId'] ?? null
			), 'return' => '',
			'print' => 0
		));
	};

	if ($tsk['TASK_TYPE'] == 'N')  // Notifiaction
	{
		$taskAccess = multiRec("SELECT u.EMP_CODE 
									FROM EPT_PROFILE_TASK pt 
									INNER JOIN BCS_USER_RIGHTS r on pt.PROFILE_ID=r.PROFILE_ID 
									INNER JOIN BCS_USERS u on r.USER_CODE=u.CODE
									WHERE pt.TASK_ID = :task_id
									AND r.STATUS='A' and u.STATUS='A'
									AND u.code <> :user_code", [':task_id' => (string)$tsk['ID'], ':user_code' => (string)$user]);
		$newId = null;
		$newIdArr = null;
		foreach ($taskAccess as $u) {
			$userNoti = singRec("SELECT ID FROM ept_user_tasks 
									WHERE task_id = :task_id
									AND upper(tran_code) = :tran_code", [':task_id' => (string)$tsk['ID'], ':tran_code' => strtoupper((string)$tran_code)]);
			if ($userNoti['ID'] ?? null) {
				$newId = executeQry("insert into EPT_USER_TASKS(ID, TASK_ID, CREATED_ON, CREATED_BY, EXPIRE_ON, STATUS, TRAN_CODE,
										TASK_TYPE, TRAN_DESC, TASK_GRP_DESC, SITE_CODE, REMARKS, REF_TASK_ID, EMP_CODE_FOR)
									values(Null, :task_id, nvl(:created_on, SYSDATE), :created_by,
										to_date(nvl(:created_on, SYSDATE)) + :expiry_days, :status, :tran_code,
										'A', :tran_desc, :task_grp_desc, :site_code, :remarks, :ref_task_id, :emp_code_for)
									returning ID into :newId", 'newId', '', $common + [
					':tran_desc'     => trim(strtoupper(substr((string)$tran_desc, 0, 120))),
					':task_grp_desc' => trim(strtoupper((string)$task_grp_desc)),
					':site_code'     => $site,
					':emp_code_for'  => (string)$u['EMP_CODE'],
				]);
				$taskLog($newId, $u['EMP_CODE']);
				$newIdArr[] = $newId;
			}
		}
		return $newIdArr;
	} else  // Task
	{
		$res = singRec("SELECT a.ID , a.task_id
							FROM EPT_USER_TASKS a,ept_task_master b
							WHERE b.task_grp = :task_grp
							AND a.tran_code = :tran_code
							AND b.id=a.task_id 
							AND a.SITE_CODE = :site_code",
			[':task_grp' => (string)$task_grp, ':tran_code' => strtoupper((string)$tran_code), ':site_code' => $site]);
		if (($res['ID'] ?? null) && $res['TASK_ID'] != '7') {
			$common2 = $common;
			unset($common2[':task_id'], $common2[':tran_code']);
			$newId = executeQry("UPDATE EPT_USER_TASKS 
									SET CREATED_ON = nvl(:created_on, SYSDATE), 
										CREATED_BY = :created_by,
										EXPIRE_ON = to_date(nvl(:created_on, SYSDATE)) + :expiry_days, 
										STATUS = :status,
										TRAN_DESC = :tran_desc,
										REF_TASK_ID = :ref_task_id,
										EMP_CODE_FOR = :emp_code_for, REMARKS = :remarks
									WHERE id = :id
									returning ID into :newId", 'newId', '', $common2 + [
				':tran_desc'    => trim(strtoupper((string)$tran_desc)),
				':emp_code_for' => (string)$emp_code_for,
				':id'           => (string)$res['ID'],
			]);
			$taskLog($newId, $emp_code_for);
		} else {
			$newId = executeQry("insert into EPT_USER_TASKS
										(ID, TASK_ID, CREATED_ON, CREATED_BY, EXPIRE_ON, STATUS, 
										TRAN_CODE,TASK_TYPE,TRAN_DESC,TASK_GRP_DESC,SITE_CODE,REMARKS,REF_TASK_ID,EMP_CODE_FOR, UDF_1, UDF_2)
										values(Null, :task_id, nvl(:created_on, SYSDATE), :created_by,
										to_date(nvl(:created_on, SYSDATE)) + :expiry_days, :status,
										:tran_code, 'A', :tran_desc, :task_grp_desc, :site_code, :remarks, :ref_task_id, :emp_code_for,
										:udf1, :udf2)
										returning ID into :newId", 'newId', '', $common + [
				':tran_desc'     => trim(strtoupper((string)$tran_desc)),
				':task_grp_desc' => trim(strtoupper((string)$task_grp_desc)),
				':site_code'     => $site,
				':emp_code_for'  => (string)$emp_code_for,
				':udf1'          => (string)$udf1,
				':udf2'          => (string)$udf2,
			]);
			$taskLog($newId, $emp_code_for);
		}
		return $newId;
	}
}

// function arr($request = null)
// {
// #requestDecoder();
// echo '<pre>';
// if (empty($request))
// 	print_r($_REQUEST);
// else
// 	print_r($request);
// echo '</pre>';
// }

function sum_the_time($time1, $time2)
{
	$times = array($time1, $time2);
	$seconds = 0;
	foreach ($times as $time) {
		list($hour, $minute, $second) = explode(':', $time);
		$seconds += $hour * 3600;
		$seconds += $minute * 60;
		$seconds += $second;
	}
	$hours = floor($seconds / 3600);
	$seconds -= $hours * 3600;
	$minutes = floor($seconds / 60);
	$seconds -= $minutes * 60;
	// return "{$hours}:{$minutes}:{$seconds}";
	if ($seconds > 0)
		return sprintf('%02d:%02d:%02d', $hours, $minutes, $seconds);
	else
		return sprintf('%02d:%02d', $hours, $minutes);
}


?>
