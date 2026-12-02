<?php
/*
 * EPP tasks (BCS_USER_TASKS) for the chosen company and year, as the old EPP's task panels
 * (utility.php ?getTask) and task_list.php:
 *   auth     - waiting for my authorization: open tasks of task types in my profiles,
 *              unassigned and raised by someone else, or assigned to me
 *   rejected - my transactions that were rejected (STATUS X)
 *   mine     - my transactions still waiting for authorization (STATUS O)
 * Task types marked TASK_TYPE 'M' are left out of "auth", as before.
 */

require_once __DIR__ . "/../common/eppHead.php";

const EPP_TASK_KINDS = ['auth', 'rejected', 'mine'];

$eppContext = $_SESSION['epp_context'] ?? null;
if (!$eppContext) {
    apiResponse(false, "Please select the EPP year and company first.", null, 409);
}

/** WHERE conditions + binds for one kind of task (table alias t = BCS_USER_TASKS, tm = BCS_TASK_MASTER). */
function eppTaskFilter(string $kind, string $empCode, array $context): array
{
    $binds = [
        ':p_site'    => $context['site'],
        ':p_fr_date' => $context['frDate'],
        ':p_to_date' => $context['toDate'],
    ];
    $where = "t.SITE_CODE = :p_site
          AND TRUNC(t.CREATED_ON) BETWEEN TO_DATE(:p_fr_date, 'YYYY-MM-DD') AND TO_DATE(:p_to_date, 'YYYY-MM-DD')";
    $joins = "";

    if ($kind === 'auth') {
        $joins = "JOIN BCS_PROFILE_TASK pt ON pt.TASK_ID = tm.ID
                  JOIN BCS_USER_RIGHTS ur ON ur.PROFILE_ID = pt.PROFILE_ID AND ur.USER_CODE = :p_user
                  JOIN BCS_USERS u ON u.CODE = t.CREATED_BY";
        $where .= " AND t.STATUS = 'O' AND NVL(tm.TASK_TYPE, 'T') <> 'M'
                    AND ((t.EMP_CODE_FOR IS NULL AND t.CREATED_BY <> :p_user2) OR t.EMP_CODE_FOR = :p_emp)";
        $binds += [':p_user' => $empCode, ':p_user2' => $empCode, ':p_emp' => $empCode];
    } else {
        $where .= " AND t.CREATED_BY = :p_user AND t.STATUS = :p_status";
        $binds += [':p_user' => $empCode, ':p_status' => $kind === 'rejected' ? 'X' : 'O'];
    }

    return [$joins, $where, $binds];
}

/** Counts by module and task type: [{id, name, total, tasks: [{id, name, count}]}]. */
function eppTaskSummary(string $kind, string $empCode, array $context): array
{
    [$joins, $where, $binds] = eppTaskFilter($kind, $empCode, $context);
    $rows = multiRec(
        "SELECT m.ID AS MOD_ID, m.MOD_NAME, tm.ID AS TASK_ID, tm.TASK_DESC, COUNT(DISTINCT t.ID) AS CNT
           FROM BCS_USER_TASKS t
           JOIN BCS_TASK_MASTER tm ON tm.ID = t.TASK_ID
           JOIN BCS_MODULES m ON m.ID = tm.MOD_ID AND m.STATUS = 'A'
           {$joins}
          WHERE {$where}
          GROUP BY m.ID, m.MOD_NAME, m.SEQ, tm.ID, tm.TASK_DESC, tm.SEQ
          ORDER BY m.SEQ, tm.SEQ, tm.TASK_DESC",
        $binds
    ) ?: [];

    $modules = [];
    foreach ($rows as $r) {
        $id = (string)$r['MOD_ID'];
        if (!isset($modules[$id])) {
            $modules[$id] = ['id' => $id, 'name' => $r['MOD_NAME'], 'total' => 0, 'tasks' => []];
        }
        $modules[$id]['tasks'][] = ['id' => (string)$r['TASK_ID'], 'name' => $r['TASK_DESC'], 'count' => (int)$r['CNT']];
        $modules[$id]['total'] += (int)$r['CNT'];
    }
    return array_values($modules);
}

/** The tasks of one task type, for the task list page. */
function eppTaskRows(string $kind, string $taskId, string $empCode, array $context): array
{
    [$joins, $where, $binds] = eppTaskFilter($kind, $empCode, $context);
    $binds[':p_task_id'] = $taskId;

    // Who to show: auth -> raised by; rejected -> rejected by; mine -> pending with.
    $person = [
        'auth'     => "NVL(GET_EMP_NAME(u.EMP_CODE), t.CREATED_BY)",
        'rejected' => "NVL(GET_EMP_NAME(t.AUTH_BY), t.AUTH_BY)",
        'mine'     => "GET_EMP_NAME(t.EMP_CODE_FOR)",
    ][$kind];

    return array_map(fn($r) => [
        'id'          => (string)$r['ID'],
        'tranCode'    => $r['TRAN_CODE'],
        'description' => $r['TRAN_DESC'],
        'group'       => $r['TASK_GRP_DESC'],
        'remarks'     => $r['REMARKS'],
        'date'        => $r['DT'],
        'person'      => $r['PERSON'],
    ], multiRec(
        "SELECT DISTINCT t.ID, t.TRAN_CODE, t.TRAN_DESC, t.TASK_GRP_DESC, t.REMARKS, t.CREATED_ON,
                TO_CHAR(t.CREATED_ON, 'DD-Mon-YYYY') AS DT, {$person} AS PERSON
           FROM BCS_USER_TASKS t
           JOIN BCS_TASK_MASTER tm ON tm.ID = t.TASK_ID
           " . ($kind === 'auth' ? '' : 'LEFT JOIN BCS_USERS u ON u.CODE = t.CREATED_BY') . "
           {$joins}
          WHERE t.TASK_ID = :p_task_id AND {$where}
          ORDER BY t.TASK_GRP_DESC, t.CREATED_ON, t.TRAN_CODE",
        $binds
    ) ?: []);
}
