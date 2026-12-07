<?php
/*
 * EPP > System > Data Process > Task Transfer (old user_task_trf.php / user_task_trf_sv.php).
 *
 * Moves pending tasks (status O) assigned to one employee (EMP_CODE_FOR) to other employees,
 * for either portal, as the old page:
 *   E  EPP      BCS_USER_TASKS
 *   M  ePortal  EPORTAL.EPT_USER_TASKS
 * Tasks created in the chosen EPP year are listed; task names and modules come from
 * BCS_TASK_MASTER / BCS_MODULES for both portals, as the old page. Each transfer is logged in
 * BCS_USRTSK_TRFLOG (TASK_ID, OLD_EMP_FOR, NEW_EMP_FOR, CHG_ON, CHG_BY, FLAG), as before.
 *
 * Differences from the old page: all transfers are saved together or not at all; a task
 * is moved only if it is still pending and still with the "from" employee (else nothing
 * is saved and the user reloads); the new employee must be active and not the same one;
 * tasks whose creator has no EPP user are listed too (the old list left them out).
 *
 * Access: users whose EPP profiles have the screen (user_task_trf.php).
 */

require_once __DIR__ . "/../item/itemCommon.php";

eppItemAccess($empCode, 'user_task_trf.php', 'Task Transfer');

const EPP_TT_PORTALS = [
    'E' => ['label' => 'EPP', 'table' => 'BCS_USER_TASKS', 'master' => 'BCS_TASK_MASTER'],
    'M' => ['label' => 'ePortal', 'table' => 'EPORTAL.EPT_USER_TASKS', 'master' => 'BCS_TASK_MASTER'],
];

/** The portal's config; stops with 400 when unknown. */
function eppTtPortal(string $flag): array
{
    if (!isset(EPP_TT_PORTALS[$flag])) {
        apiResponse(false, "Please select the portal.", null, 400, ['portal' => "Please select the portal."]);
    }
    return EPP_TT_PORTALS[$flag];
}

/** The EPP year's dates [fr, to] (YYYY-MM-DD); stops when not chosen. */
function eppTtYear(): array
{
    $ctx = $_SESSION['epp_context'] ?? [];
    if (empty($ctx['frDate']) || empty($ctx['toDate'])) {
        apiResponse(false, "Please choose your EPP year first.", null, 400);
    }
    return [(string)$ctx['frDate'], (string)$ctx['toDate']];
}

/** Employees with pending tasks of the portal in the year: [{value, label, count}]. */
function eppTtEmployees(string $flag): array
{
    $p = eppTtPortal($flag);
    [$fr, $to] = eppTtYear();
    return array_map(fn($r) => [
        'value' => trim((string)$r['EMP_CODE']),
        'label' => trim((string)$r['EMP_CODE']) . ' - ' . trim($r['EMP_FNAME'] . ' ' . $r['EMP_LNAME']),
        'count' => (int)$r['N'],
    ], multiRec(
        "SELECT E.EMP_CODE, E.EMP_FNAME, E.EMP_LNAME, COUNT(*) AS N
           FROM {$p['table']} T
           JOIN BCS_EMPLOYEE E ON E.EMP_CODE = T.EMP_CODE_FOR
          WHERE T.STATUS = 'O'
            AND TRUNC(T.CREATED_ON) BETWEEN TO_DATE(:p_fr, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD')
          GROUP BY E.EMP_CODE, E.EMP_FNAME, E.EMP_LNAME
          ORDER BY E.EMP_CODE",
        [':p_fr' => $fr, ':p_to' => $to]
    ) ?: []);
}

/** Active employees (whom tasks can be moved to): [{value, label}]. */
function eppTtActiveEmployees(): array
{
    return array_map(fn($r) => [
        'value' => trim((string)$r['EMP_CODE']),
        'label' => trim((string)$r['EMP_CODE']) . ' - ' . trim($r['EMP_FNAME'] . ' ' . $r['EMP_LNAME']),
    ], multiRec("SELECT EMP_CODE, EMP_FNAME, EMP_LNAME FROM BCS_EMPLOYEE WHERE STATUS = 'A' ORDER BY EMP_CODE") ?: []);
}

/**
 * The employee's pending tasks of the portal in the year, by module and task:
 * [{id, module, task, date, tranCode, descr, remarks, createdBy}].
 */
function eppTtTasks(string $flag, string $emp): array
{
    $p = eppTtPortal($flag);
    [$fr, $to] = eppTtYear();
    return array_map(fn($r) => [
        'id'        => (string)$r['ID'],
        'module'    => trim((string)($r['MOD_NAME'] ?? '')) ?: 'Other',
        'task'      => trim((string)($r['TASK_LABEL'] ?? '')) ?: ('Task ' . $r['TASK_ID']),
        'date'      => (string)$r['DT'],
        'tranCode'  => trim((string)($r['TRAN_CODE'] ?? '')),
        'descr'     => trim((string)($r['TRAN_DESC'] ?? '')),
        'remarks'   => trim((string)($r['REMARKS'] ?? '')),
        'createdBy' => trim((string)($r['NM'] ?? '')),
    ], multiRec(
        "SELECT T.ID, T.TASK_ID, TM.TASK_LABEL, BM.MOD_NAME, T.TRAN_CODE, T.TRAN_DESC, T.REMARKS,
                TO_CHAR(T.CREATED_ON, 'DD-Mon-YYYY') AS DT,
                NVL(GET_EMP_NAME(U.EMP_CODE), T.CREATED_BY) AS NM
           FROM {$p['table']} T
           LEFT JOIN {$p['master']} TM ON TM.ID = T.TASK_ID
           LEFT JOIN BCS_MODULES BM ON BM.ID = TM.MOD_ID
           LEFT JOIN BCS_USERS U ON U.CODE = T.CREATED_BY
          WHERE T.STATUS = 'O' AND T.EMP_CODE_FOR = :p_emp
            AND TRUNC(T.CREATED_ON) BETWEEN TO_DATE(:p_fr, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD')
          ORDER BY BM.MOD_NAME, TM.TASK_LABEL, T.CREATED_ON DESC, T.ID DESC",
        [':p_emp' => $emp, ':p_fr' => $fr, ':p_to' => $to]
    ) ?: []);
}
