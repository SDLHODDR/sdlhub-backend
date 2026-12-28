<?php
// Shared start-up (session, $data, $empCode, label maps)
require_once __DIR__ . "/../common/moduleHead.php";

/* Status of the Outdoor Duty task itself (used by getTable.php) */
$statusAuthColorMap = [
    'O' => 'warning',
    'C' => 'success',
    'X' => 'danger',
];

$statusAuthTextMap = [
    'O' => 'Open',
    'C' => 'Close',
    'X' => 'Cancel',
];

// Rich-text cleaning (gpCleanHtml, gpHtmlText): shared with other modules
require_once __DIR__ . "/../common/richText.php";

/* One Outdoor Duty request, or [] when the id is unknown. */
function gpRequest($id): array
{
    return plainRec(singRec("SELECT * FROM EPT_EMPLOYEE_GPASS WHERE ID = :id", [':id' => (string)$id]));
}

/* The employee's reporting manager (organogram parent when HR has none set). */
function gpManagerOf($empCode): string
{
    $row = singRec("SELECT hr_get_emp_mgr(:emp_code, SYSDATE) EMP_CODE FROM DUAL", [':emp_code' => (string)$empCode]);
    return (string)(!empty($row['EMP_CODE']) ? $row['EMP_CODE'] : findParentOrgEmp($empCode));
}

/* Official e-mail address of an employee ('' when none). */
function gpOfficeEmail($empCode): string
{
    $row = singRec("SELECT EMAIL_ID_OFF FROM EPT_BCS_EMPLOYEE WHERE EMP_CODE = :emp_code", [':emp_code' => (string)$empCode]);
    return (string)($row['EMAIL_ID_OFF'] ?? '');
}

/*
 * Outdoor Duty flow (task ids in EPT_USER_TASKS, TRAN_CODE = request ID):
 *   1. employee sends the request          -> 349 for the manager (approve / reject)
 *   2. manager approves                     -> 22 for the employee (post meeting remarks)
 *   3. employee submits post meeting remarks -> 21 for the approver (review), mailed
 *   4. approver opens it and "Mark as Read" -> 21 closed (read = closed 21, AUTH_ON = read on)
 *   5. employee "Close Task"                -> 22 closed (only after step 4)
 */
const GP_TASK_APPROVE = '349';
const GP_TASK_POST_REMARKS = '22';
const GP_TASK_REVIEW = '21';

/* Inserts one open task; returns its ID (executeQry marks the transaction failed on error). */
function gpInsertTask(string $taskId, array $gpass, string $createdBy, ?string $forEmp, string $desc)
{
    return executeQry("
        INSERT INTO EPT_USER_TASKS (ID, TASK_ID, CREATED_ON, CREATED_BY, EXPIRE_ON, STATUS, AUTH_BY, AUTH_ON, REMARKS,
            TRAN_CODE, REF_TASK_ID, TASK_TYPE, UDF_1, TRAN_DESC, SITE_CODE, EMP_CODE_FOR, CHG_ON, UDF_2, TASK_GRP_DESC, IP_ADDR)
        VALUES (NULL, :task_id, SYSDATE, :created_by, SYSDATE + 2, 'O', NULL, NULL, NULL,
            :tran_code, NULL, 'A', NULL, :tran_desc, :site_code, :emp_code_for, SYSDATE, NULL, :emp_name, NULL)
        RETURNING ID INTO :newId", 'newId', '', [
        ':task_id'      => $taskId,
        ':created_by'   => $createdBy,
        ':tran_code'    => (string)$gpass['ID'],
        ':tran_desc'    => $desc,
        ':site_code'    => (string)($_SESSION['eptSiteCode'] ?? ''),
        ':emp_code_for' => $forEmp,
        ':emp_name'     => getEmpInfoByCode($gpass['EMP_CODE']),
    ]);
}

/* Number of open tasks of one kind for a request. */
function gpOpenTaskCount(string $taskId, $requestId): int
{
    $row = singRec("SELECT COUNT(*) CNT FROM EPT_USER_TASKS WHERE TASK_ID = :task_id AND TRAN_CODE = :id AND STATUS = 'O'",
        [':task_id' => $taskId, ':id' => (string)$requestId]);
    return (int)($row['CNT'] ?? 0);
}

/* Step 1: the manager's approval task. Returns its ID. */
function gpCreateAuthTask(array $gpass, string $manager, string $empCode)
{
    return gpInsertTask(GP_TASK_APPROVE, $gpass, $empCode, $manager, 'Outdoor DATED ' . $gpass['GPASS_DATE']);
}

/* Step 2: the employee's post meeting remarks task (once per request). */
function gpCreatePostRemarksTask(array $gpass, string $approver)
{
    if (gpOpenTaskCount(GP_TASK_POST_REMARKS, $gpass['ID']) > 0) {
        return true;
    }
    return gpInsertTask(GP_TASK_POST_REMARKS, $gpass, $approver, (string)$gpass['EMP_CODE'],
        'Outdoor DATED ' . $gpass['GPASS_DATE'] . ' Post Meeting Remarks');
}

/* Close the employee's open post meeting remarks tasks (22) of a request. Returns how many. */
function gpClosePostRemarksTasks(string $requestId, string $empCode, string $remark): int
{
    $tasks = multiRec("SELECT ID FROM EPT_USER_TASKS
                        WHERE TASK_ID = :task_id AND TRAN_CODE = :id AND EMP_CODE_FOR = :emp_code AND STATUS = 'O'",
        [':task_id' => GP_TASK_POST_REMARKS, ':id' => $requestId, ':emp_code' => $empCode]) ?: [];
    foreach ($tasks as $t) {
        taskUpdate('C', $remark, $t['ID']);
    }
    return count($tasks);
}

/* Header bell notification (EPT_NOTIFICATION, OD_CLOSE) to the manager: the employee closed the
   outdoor, with the post meeting remarks ($remarksHtml) or without them (''). */
function gpNotifyManagerClosed(array $gpass, string $manager, string $remarksHtml): void
{
    if ($manager === '' || $manager === (string)$gpass['EMP_CODE']) {
        return;
    }
    $plain = fn($v) => trim(html_entity_decode((string)$v, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    $text = $plain(gpHtmlText($remarksHtml));
    $descr = 'Outdoor Duty closed: ' . ucwords(strtolower($plain(getEmpInfoByCode($gpass['EMP_CODE']))))
        . ' (' . $plain($gpass['EMP_CODE']) . ') has closed the Outdoor Duty dated ' . $plain($gpass['GPASS_DATE'])
        . ' (' . masterDataLabel(MASTER_OUTDOOR_DUTY_TYPE, $plain($gpass['OUT_TYPE'])) . ')'
        . ($text !== '' ? '. Post meeting remarks: ' . $text : ' without post meeting remarks (no outcome).');
    executeQry("
        INSERT INTO EPT_NOTIFICATION (ID, EMP_CODE, ASON_DATE, ATTN_TYPE, DESCR, VIEWED_ON)
        VALUES (NULL, :emp_code, SYSDATE, 'OD_CLOSE', :descr, NULL)", '', '', [
        ':emp_code' => $manager,
        ':descr'    => mb_strcut($descr, 0, 4000, 'UTF-8'),
    ]);
}

/* Step 3: the approver's review task for the submitted post meeting remarks (once). */
function gpCreateReviewTask(array $gpass, string $reviewer, string $createdBy)
{
    if ($reviewer === '' || gpOpenTaskCount(GP_TASK_REVIEW, $gpass['ID']) > 0) {
        return true;
    }
    return gpInsertTask(GP_TASK_REVIEW, $gpass, $createdBy, $reviewer, 'Review Outdoor Duty Post Remarks');
}

/* Mail to the manager about an Outdoor Duty request; $extraRows: label => text (escaped here). */
function gpMailManager(array $gpass, string $manager, string $empCode, string $intro, array $extraRows = [], string $status = 'Pending Approval')
{
    $h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');

    $rows = [
        'Employee'     => getEmpInfoByCode($gpass['EMP_CODE']),
        'Outdoor Date' => $gpass['GPASS_DATE'],
        'Out Type'     => masterDataLabel(MASTER_OUTDOOR_DUTY_TYPE, $gpass['OUT_TYPE']),
        'Remarks'      => $gpass['REMARKS'],
    ] + $extraRows;

    $body = $intro . '<br><br>';
    foreach ($rows as $label => $value) {
        // Post OD Document is a built link; Post OD Remarks is HTML already cleaned by gpCleanHtml().
        $raw = in_array($label, ['Post OD Document', 'Post OD Remarks'], true);
        $body .= '<b>' . $h($label) . ' :</b> ' . ($raw ? $value : $h($value)) . '<br><br>';
    }
    if ($status !== '') {
        $body .= '<b>Status :</b> <b>' . $h($status) . '</b><br><br>';
    }
    $body .= '<br>Regards<br>Admin';

    return queueEportalMail(
        'Outdoor Duty Request Of ' . getEmpInfoByCode($gpass['EMP_CODE']) . ' dated ' . $gpass['GPASS_DATE'],
        $body,
        gpOfficeEmail($manager),
        'attendance@sdlindia.com',
        'Outdoor Duty',
        $empCode
    );
}
