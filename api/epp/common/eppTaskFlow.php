<?php
/*
 * EPP maker-checker tasks (BCS_USER_TASKS), as the old EPP's generateTask() / taskUpdate():
 *
 *   eppTaskRaise()   a change was saved: the record's task (one per task type + record + site)
 *                    is opened again, or created, for the checkers to authorize.
 *   eppTaskLoad()    a task as the approval screen shows it, with whether this user may decide.
 *   eppTaskDecide()  authorize (task C, the record back to A) or reject (task X, with remarks;
 *                    the record stays pending until the maker saves it again, or goes back
 *                    to the 'reject' status when EPP_TASK_RECORDS names one).
 *   eppTaskWithdraw() the record was changed while awaiting authorization: its open tasks are
 *                    closed (X), so what wasn't sent can't be authorized.
 *
 * Every change of a task is also written to BCS_USER_TASKS_LOG, as before. Task types come
 * from BCS_TASK_MASTER (TASK_GRP, EXPIRY_DAYS, PROG_URL); who may authorize from
 * BCS_PROFILE_TASK. Only "task" types are raised here (notification types 'N' aren't used
 * by these screens).
 *
 * EPP_TASK_RECORDS: the record each task group approves (table, key column, status column:
 * STATUS unless 'status' names another; 'reject': the status a rejected record goes back to).
 * The old EPP's authorize step on reject also set the record Active: not any more.
 *
 * Callers run inside their own transaction (statements here don't commit).
 * Needs eppHead.php (connection, $empCode, session).
 */

/** Tax codes an environment's authorization covers (:p_code = the environment). */
const EPP_TASK_TAX_ENV_CODES = "SELECT S.TAX_CODE FROM BCS_TAX_ENV_SEQ S WHERE S.TAX_ENV = :p_code
    UNION SELECT B.TAX_CODE FROM BCS_TAX_BASED_SEQ B
           WHERE B.TAX_BASE IN (SELECT S2.TAX_CODE FROM BCS_TAX_ENV_SEQ S2 WHERE S2.TAX_ENV = :p_code)";

/**
 * Voucher tasks authorized (and posted, bcs_gentran.manual_gentran) in the old EPP only, for now:
 * the new Voucher screens raise them, decideEppTask.php refuses them.
 */
const EPP_TASK_OLD_EPP_ONLY = [
    'journal_voucher', 'misc_voucher_det', 'misc_voucher_adv', 'fund_tran', 'fund_tran_reverse', 'ibca_pay', 'ibca_rcp',
    'po_voucher', 'jv_netting', 'jv_netting_ac', 'expense_vouch', 'incentive_vouch', 'misc_pay', 'direct_pay',
    'misc_dr_note_pay', 'misc_cr_note_pay', 'payment_dishonor', 'sal_pay',
];
const EPP_TASK_RECORDS = [
    'customer' => ['table' => 'BCS_CUSTOMER', 'key' => 'CUST_CODE', 'label' => 'Customer', 'reject' => 'N'],
    // A site's item (item/siteItemCommon.php): one row per site, so the task's site is part of the key.
    'site_items' => ['table' => 'BCS_SITE_ITEMS', 'key' => 'ITEM_CODE', 'siteKey' => 'SITE_CODE', 'label' => 'Site Item'],
    // One request for a whole tax environment (tax/taxSetupCommon.php): authorizing it also
    // sets Active every pending tax code, base, set and rate used in its sequence (or in those
    // codes' base sequences). 'also': further statements, bound with :p_code = the record.
    'tax_environments' => [
        'table' => 'BCS_TAX_ENVIRONMENTS', 'key' => 'TAX_ENV', 'label' => 'Tax Environment',
        'also'  => [
            "UPDATE BCS_TAX_CODES SET STATUS = 'A' WHERE STATUS = 'T' AND TAX_CODE IN (" . EPP_TASK_TAX_ENV_CODES . ")",
            "UPDATE BCS_TAX_BASE SET STATUS = 'A' WHERE STATUS = 'T' AND TAX_BASE IN (" . EPP_TASK_TAX_ENV_CODES . ")",
            "UPDATE BCS_TAX_SET SET STATUS = 'A' WHERE STATUS = 'T' AND TAX_SET IN (" . EPP_TASK_TAX_ENV_CODES . ")",
            "UPDATE BCS_TAX_SET_RATE SET STATUS = 'A' WHERE STATUS = 'T' AND TAX_SET IN (" . EPP_TASK_TAX_ENV_CODES . ")",
        ],
    ],
    'supplier' => ['table' => 'BCS_SUPPLIER', 'key' => 'SUPP_CODE', 'label' => 'Supplier', 'reject' => 'N'],
    'transporter' => ['table' => 'BCS_TRANSPORTER', 'key' => 'TRAN_CODE', 'label' => 'Transporter', 'reject' => 'N'],
    'bank' => ['table' => 'BCS_BANK', 'key' => 'BANK_CODE', 'label' => 'Bank', 'reject' => 'N'],
    'salesperson' => ['table' => 'BCS_SALES_PERS', 'key' => 'SALES_PERS', 'label' => 'Sales Person', 'status' => 'ACTIVE', 'reject' => 'N'],
    // A customer's post-dated cheques at a site (accounts/pdcCommon.php): every pending one is decided.
    'pdc' => ['table' => 'BCS_CUST_PDC', 'key' => 'CUST_CODE', 'siteKey' => 'SITE_CODE', 'label' => 'PDC', 'reject' => 'N'],
];

/** Runs one bound statement without committing; returns the rows changed. Throws on failure. */
function eppTaskExec(string $sql, array &$binds, array $out = []): int
{
    global $sql___func___con;

    $stmt = oci_parse($sql___func___con, $sql);
    if (!$stmt) {
        throw new RuntimeException(oci_error($sql___func___con)['message'] ?? 'Unable to prepare the query.');
    }
    foreach ($binds as $name => $value) {
        oci_bind_by_name($stmt, $name, $binds[$name], in_array($name, $out, true) ? 40 : -1);
    }
    if (!oci_execute($stmt, OCI_NO_AUTO_COMMIT)) {
        $error = oci_error($stmt);
        oci_free_statement($stmt);
        throw new RuntimeException($error['message'] ?? 'Unable to save.');
    }
    $count = oci_num_rows($stmt);
    oci_free_statement($stmt);

    return $count;
}

/** The EPP site chosen for this login ('' when none). */
function eppTaskSite(): string
{
    return (string)($_SESSION['epp_context']['site'] ?? '');
}

/** A task type by group: {ID, TASK_TYPE, EXPIRY_DAYS, PROG_URL, TASK_DESC} or null. */
function eppTaskMaster(string $group): ?array
{
    $rows = multiRec(
        "SELECT ID, TASK_TYPE, EXPIRY_DAYS, PROG_URL, TASK_DESC FROM BCS_TASK_MASTER WHERE LOWER(TRIM(TASK_GRP)) = :p_grp",
        [':p_grp' => strtolower($group)]
    );
    return $rows[0] ?? null;
}

/** Writes one line to BCS_USER_TASKS_LOG. */
function eppTaskLog(string $userTaskId, string $taskId, string $tranCode, string $site, string $status, ?string $remarks, string $empCode, ?string $empCodeFor = null): void
{
    $binds = [
        ':p_for' => $empCodeFor === null || $empCodeFor === '' ? null : mb_substr($empCodeFor, 0, 10),
        ':p_utid' => $userTaskId, ':p_tid' => $taskId, ':p_code' => $tranCode, ':p_site' => $site,
        ':p_status' => $status, ':p_rem' => $remarks, ':p_ip' => mb_substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 100),
        ':p_by' => mb_substr($empCode, 0, 10),
    ];
    eppTaskExec(
        "INSERT INTO BCS_USER_TASKS_LOG (USER_TASKID, TASK_ID, TRAN_CODE, SITE_CODE, STATUS, REMARKS, EMP_CODE_FOR, IP_ADDR, CHG_ON, CHG_BY)
         VALUES (TO_NUMBER(:p_utid), TO_NUMBER(:p_tid), :p_code, :p_site, :p_status, :p_rem, :p_for, :p_ip, SYSDATE, :p_by)",
        $binds
    );
}

/**
 * A change of a record was saved: opens its task again (the same task type, record and site),
 * or creates it. Returns the task's ID, or null when the task type isn't set up.
 * $empCodeFor: the one employee the task is for (EMP_CODE_FOR, as the old generateTask's
 * approver picked by amount); null = anyone whose profile holds the task.
 * $site: the site the task is raised at (default: the login site). $fresh: always a new task row, even when the record
 * already has one of this type (a record that comes back to the same task type at a later step, e.g. a claim's
 * "stk_claim_item_conf" for the store authorizer and then the HO).
 */
function eppTaskRaise(string $group, string $tranCode, string $tranDesc, string $empCode, ?string $empCodeFor = null,
                      ?string $site = null, bool $fresh = false): ?string
{
    $master = eppTaskMaster($group);
    if (!$master) {
        error_log("eppTaskRaise: no BCS_TASK_MASTER row for task group '{$group}'");
        return null;
    }
    $site = $site === null || trim($site) === '' ? eppTaskSite() : trim($site);
    $tranCode = mb_strtoupper(trim($tranCode));
    $desc = mb_substr(mb_strtoupper(trim($tranDesc)), 0, 120);
    $days = (int)($master['EXPIRY_DAYS'] ?? 0);
    $by = mb_substr(mb_strtoupper($empCode), 0, 10);
    $for = $empCodeFor === null || trim($empCodeFor) === '' ? null : mb_substr(trim($empCodeFor), 0, 10);

    $existing = multiRec(
        "SELECT MAX(ID) AS ID FROM BCS_USER_TASKS WHERE TASK_ID = :p_tid AND TRAN_CODE = :p_code AND SITE_CODE = :p_site",
        [':p_tid' => $master['ID'], ':p_code' => $tranCode, ':p_site' => $site]
    );
    $id = $fresh ? '' : (string)($existing[0]['ID'] ?? '');

    if ($id !== '') {
        $binds = [':p_by' => $by, ':p_days' => $days, ':p_desc' => $desc, ':p_for' => $for, ':p_id' => $id];
        eppTaskExec(
            "UPDATE BCS_USER_TASKS
                SET CREATED_ON = SYSDATE, CREATED_BY = :p_by, EXPIRE_ON = TRUNC(SYSDATE) + :p_days, STATUS = 'O',
                    TRAN_DESC = :p_desc, REF_TASK_ID = NULL, EMP_CODE_FOR = :p_for, REMARKS = NULL
              WHERE ID = TO_NUMBER(:p_id)",
            $binds
        );
    } else {
        $binds = [
            ':p_tid' => $master['ID'], ':p_by' => $by, ':p_days' => $days, ':p_code' => $tranCode,
            ':p_desc' => $desc, ':p_site' => $site, ':p_for' => $for, ':p_new' => '',
        ];
        eppTaskExec(
            "INSERT INTO BCS_USER_TASKS (TASK_ID, CREATED_ON, CREATED_BY, EXPIRE_ON, STATUS, TRAN_CODE, TASK_TYPE, TRAN_DESC, SITE_CODE, EMP_CODE_FOR)
             VALUES (:p_tid, SYSDATE, :p_by, TRUNC(SYSDATE) + :p_days, 'O', :p_code, 'A', :p_desc, :p_site, :p_for)
             RETURNING TO_CHAR(ID) INTO :p_new",
            $binds,
            [':p_new']
        );
        $id = (string)$binds[':p_new'];
    }
    eppTaskLog($id, (string)$master['ID'], $tranCode, $site, 'O', null, $empCode, $for);

    return $id;
}

/**
 * Closes the record's open tasks of a type (status X, any site) with a remark, as a re-opened
 * purchase order does. Sending the record again re-opens the task. Doesn't commit.
 */
function eppTaskWithdraw(string $group, string $tranCode, string $remarks, string $empCode): void
{
    $master = eppTaskMaster($group);
    if (!$master) {
        return;
    }
    $by = mb_substr(mb_strtoupper($empCode), 0, 10);
    foreach (multiRec(
        "SELECT TO_CHAR(ID) AS ID, SITE_CODE FROM BCS_USER_TASKS WHERE TASK_ID = :p_tid AND TRAN_CODE = :p_code AND STATUS = 'O'",
        [':p_tid' => $master['ID'], ':p_code' => mb_strtoupper(trim($tranCode))]
    ) ?: [] as $t) {
        $binds = [':p_rem' => $remarks, ':p_by' => $by, ':p_id' => (string)$t['ID']];
        $closed = eppTaskExec(
            "UPDATE BCS_USER_TASKS SET STATUS = 'X', REMARKS = :p_rem, AUTH_BY = :p_by, AUTH_ON = SYSDATE
              WHERE ID = TO_NUMBER(:p_id) AND STATUS = 'O'",
            $binds
        );
        if ($closed) {
            eppTaskLog((string)$t['ID'], (string)$master['ID'], mb_strtoupper(trim($tranCode)), trim((string)($t['SITE_CODE'] ?? '')), 'X', $remarks, $empCode);
        }
    }
}

/** Whether the user's profiles hold the task type (may authorize it). */
function eppTaskHasProfile(string $taskTypeId, string $empCode): bool
{
    return !empty(multiRec(
        "SELECT 1 AS OK FROM BCS_PROFILE_TASK PT
           JOIN BCS_USER_RIGHTS UR ON UR.PROFILE_ID = PT.PROFILE_ID AND NVL(UR.STATUS, 'A') = 'A'
          WHERE PT.TASK_ID = :p_tid AND TRIM(UR.USER_CODE) = :p_user AND ROWNUM = 1",
        [':p_tid' => $taskTypeId, ':p_user' => $empCode]
    ));
}

/**
 * A task for the approval screen, or null:
 * {id, group, proc, tranCode, description, status, createdBy, createdByName, createdOn,
 *  authBy, authOn, remarks, canDecide}.
 * canDecide: open, the user's profiles hold the task type, and it is assigned to the user or
 * unassigned and raised by someone else (as the task list's "for authorization").
 */
function eppTaskLoad(string $taskId, string $empCode): ?array
{
    if (!ctype_digit($taskId)) {
        return null;
    }
    $rows = multiRec(
        "SELECT T.ID, T.TASK_ID, LOWER(TRIM(M.TASK_GRP)) AS GRP, M.PROG_URL, M.TASK_DESC, T.TRAN_CODE, T.TRAN_DESC,
                T.STATUS, T.CREATED_BY, NVL(GET_EMP_NAME(T.CREATED_BY), T.CREATED_BY) AS CREATED_NAME,
                TO_CHAR(T.CREATED_ON, 'DD-Mon-YYYY HH:MI AM') AS CREATED_TXT, T.EMP_CODE_FOR,
                NVL(GET_EMP_NAME(T.AUTH_BY), T.AUTH_BY) AS AUTH_NAME, TO_CHAR(T.AUTH_ON, 'DD-Mon-YYYY HH:MI AM') AS AUTH_TXT,
                T.REMARKS, T.SITE_CODE
           FROM BCS_USER_TASKS T JOIN BCS_TASK_MASTER M ON M.ID = T.TASK_ID
          WHERE T.ID = TO_NUMBER(:p_id)",
        [':p_id' => $taskId]
    );
    if (empty($rows)) {
        return null;
    }
    $r = $rows[0];
    $me = mb_strtoupper(trim($empCode));
    $for = trim((string)($r['EMP_CODE_FOR'] ?? ''));
    $mine = $for !== '' ? mb_strtoupper($for) === $me : mb_strtoupper(trim((string)$r['CREATED_BY'])) !== $me;
    $open = trim((string)$r['STATUS']) === 'O';

    return [
        'id'            => (string)$r['ID'],
        'taskTypeId'    => (string)$r['TASK_ID'],
        'group'         => (string)$r['GRP'],
        'name'          => trim((string)$r['TASK_DESC']),
        'proc'          => trim((string)($r['PROG_URL'] ?? '')),
        'tranCode'      => trim((string)$r['TRAN_CODE']),
        'site'          => trim((string)($r['SITE_CODE'] ?? '')),
        'description'   => trim((string)($r['TRAN_DESC'] ?? '')),
        'status'        => trim((string)$r['STATUS']),
        'createdBy'     => trim((string)($r['CREATED_BY'] ?? '')),
        'createdByName' => trim((string)($r['CREATED_NAME'] ?? '')),
        'createdOn'     => (string)($r['CREATED_TXT'] ?? ''),
        'authByName'    => trim((string)($r['AUTH_NAME'] ?? '')),
        'authOn'        => (string)($r['AUTH_TXT'] ?? ''),
        'remarks'       => trim((string)($r['REMARKS'] ?? '')),
        'canDecide'     => $open && $mine && eppTaskHasProfile((string)$r['TASK_ID'], $empCode),
    ];
}

/**
 * Authorize ('C') or reject ('X') an open task; authorizing also sets the record Active
 * (from pending 'T'), rejecting sets it to its 'reject' status when it has one. Returns the
 * reloaded task. Stops with a 4xx response when the task can't be decided by this user.
 * Doesn't commit.
 */
function eppTaskDecide(string $taskId, string $decision, string $remarks, string $empCode): array
{
    $task = eppTaskLoad($taskId, $empCode);
    if (!$task) {
        apiResponse(false, "This task no longer exists.", null, 404);
    }
    if ($task['status'] !== 'O') {
        $what = $task['status'] === 'C' ? 'authorized' : ($task['status'] === 'X' ? 'rejected' : 'closed');
        $by = $task['authByName'] !== '' ? " by {$task['authByName']}" . ($task['authOn'] !== '' ? " on {$task['authOn']}" : '') : '';
        apiResponse(false, "This task was already {$what}{$by}.", null, 409);
    }
    if (!$task['canDecide']) {
        apiResponse(false, "You can't authorize this task.", null, 403);
    }

    // Lock the task so two checkers can't decide it at once.
    $lock = [':p_id' => $taskId];
    $still = eppTaskExec("UPDATE BCS_USER_TASKS SET STATUS = STATUS WHERE ID = TO_NUMBER(:p_id) AND STATUS = 'O'", $lock);
    if ($still !== 1) {
        apiResponse(false, "This task was just decided by someone else. Please reload.", null, 409);
    }

    $binds = [
        ':p_status' => $decision, ':p_by' => mb_substr(mb_strtoupper($empCode), 0, 20),
        ':p_rem' => $remarks === '' ? null : mb_substr(mb_strtoupper($remarks), 0, 200),
        ':p_ip' => mb_substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 100), ':p_id' => $taskId,
    ];
    eppTaskExec(
        "UPDATE BCS_USER_TASKS SET STATUS = :p_status, AUTH_BY = :p_by, AUTH_ON = SYSDATE, REMARKS = :p_rem, IP_ADDR = :p_ip
          WHERE ID = TO_NUMBER(:p_id)",
        $binds
    );
    eppTaskLog($taskId, $task['taskTypeId'], $task['tranCode'], eppTaskSite(), $decision, $binds[':p_rem'], $empCode);

    $record = EPP_TASK_RECORDS[$task['group']] ?? null;
    if ($record && ($decision === 'C' || !empty($record['reject']))) {
        $rb = [':p_code' => $task['tranCode']];
        $siteSql = '';
        if (!empty($record['siteKey'])) {
            $rb[':p_site'] = $task['site'];
            $siteSql = " AND {$record['siteKey']} = :p_site";
        }
        // One update: the record's own status column and, for a site's item, its site.
        $st = $record['status'] ?? 'STATUS';
        $to = $decision === 'C' ? 'A' : $record['reject'];
        eppTaskExec("UPDATE {$record['table']} SET {$st} = '{$to}' WHERE {$record['key']} = :p_code{$siteSql} AND {$st} = 'T'", $rb);
        foreach ($decision === 'C' ? ($record['also'] ?? []) : [] as $sql) {
            $ab = [':p_code' => $task['tranCode']];
            eppTaskExec($sql, $ab);
        }
    }

    return $task;
}
