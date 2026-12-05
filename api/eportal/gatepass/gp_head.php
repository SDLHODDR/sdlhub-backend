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

/* One Outdoor Duty request, or [] when the id is unknown. */
function gpRequest($id): array
{
    return singRec("SELECT * FROM EPT_EMPLOYEE_GPASS WHERE ID = :id", [':id' => (string)$id]);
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
 * Opens the manager's approval task (349) and the employee's post-remarks task for a
 * request; returns [approval task id, post-remarks task id].
 * $postTaskId / $postTaskType: the post-remarks task kept the values each caller used
 * before (22/'A' when saved with authorization, 349/'UR' when sent from the list).
 */
function gpCreateAuthTasks(array $gpass, string $manager, string $empCode, string $postTaskId, string $postTaskType): array
{
    $common = [
        ':created_by' => $empCode,
        ':tran_code'  => (string)$gpass['ID'],
        ':site_code'  => (string)($_SESSION['eptSiteCode'] ?? ''),
        ':emp_name'   => getEmpInfoByCode($gpass['EMP_CODE']),
    ];
    $sql = "
        INSERT INTO EPT_USER_TASKS (ID, TASK_ID, CREATED_ON, CREATED_BY, EXPIRE_ON, STATUS, AUTH_BY, AUTH_ON, REMARKS,
            TRAN_CODE, REF_TASK_ID, TASK_TYPE, UDF_1, TRAN_DESC, SITE_CODE, EMP_CODE_FOR, CHG_ON, UDF_2, TASK_GRP_DESC, IP_ADDR)
        VALUES (NULL, :task_id, SYSDATE, :created_by, SYSDATE + 2, 'O', :auth_by, NULL, NULL,
            :tran_code, NULL, :task_type, NULL, :tran_desc, :site_code, :emp_code_for, SYSDATE, NULL, :emp_name, NULL)
        RETURNING ID INTO :newId";

    $authTaskId = executeQry($sql, 'newId', '', $common + [
        ':task_id'      => '349',
        ':auth_by'      => null,
        ':task_type'    => 'A',
        ':tran_desc'    => 'Outdoor DATED ' . $gpass['GPASS_DATE'],
        ':emp_code_for' => $manager,
    ]);
    $postTaskIdNew = executeQry($sql, 'newId', '', $common + [
        ':task_id'      => $postTaskId,
        ':auth_by'      => 'null',          // stored as the text 'null', as before
        ':task_type'    => $postTaskType,
        ':tran_desc'    => 'Outdoor DATED ' . $gpass['GPASS_DATE'] . ' User task for Post Remarks',
        ':emp_code_for' => $empCode,
    ]);

    return [$authTaskId, $postTaskIdNew];
}

/* Mail to the manager about an Outdoor Duty request; $extraRows: label => text (escaped here). */
function gpMailManager(array $gpass, string $manager, string $empCode, string $intro, array $extraRows = [], string $status = 'Pending Approval')
{
    global $decodeOT;
    $h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');

    $rows = [
        'Employee'     => getEmpInfoByCode($gpass['EMP_CODE']),
        'Outdoor Date' => $gpass['GPASS_DATE'],
        'Out Type'     => $decodeOT[$gpass['OUT_TYPE']] ?? $gpass['OUT_TYPE'],
        'Remarks'      => $gpass['REMARKS'],
    ] + $extraRows;

    $body = $intro . '<br><br>';
    foreach ($rows as $label => $value) {
        $body .= '<b>' . $h($label) . ' :</b> ' . ($label === 'Post OD Document' ? $value : $h($value)) . '<br><br>';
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
