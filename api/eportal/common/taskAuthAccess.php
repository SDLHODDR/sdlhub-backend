<?php
/*
 * Who may decide an authorization task (EPT_USER_TASKS), in one place for every
 * authorization API (leave, outdoor duty, ticket booking, conference room):
 *   - the person it is assigned to (EMP_CODE_FOR), or
 *   - for an unassigned task, a member of a profile that has the task (EPT_PROFILE_TASK), or
 *   - an admin: a user with the menu item Maintenance > Pending Authorizations
 *     (eportal/pending-authorizations), who can decide any open task on behalf of anyone.
 * The decision is saved under the user's own code (AUTH_BY), so it shows who acted.
 *
 * Needs the sql helpers (functions.php) with $sql___func___con set up.
 */

const TASK_ADMIN_ROUTE = 'eportal/pending-authorizations';

/** True when the user has the Pending Authorizations menu (admin). */
function taskAuthIsAdmin(string $empCode): bool
{
    static $cache = [];
    if (!array_key_exists($empCode, $cache)) {
        $row = singRec("
            SELECT 1 AS Y FROM DUAL
             WHERE EXISTS (
                SELECT 1
                  FROM EPT_SUBMENU S
                  JOIN EPT_PROFILE_MENU P ON P.SUB_MENU_ID = S.ID
                  JOIN EPT_EMP_PROFILE EP ON EP.PROFILE_ID = P.PROFILE_ID
                 WHERE LOWER(TRIM(S.PROG_URL)) = :route
                   AND S.STATUS = 'A' AND EP.EMP_CODE = :emp_code)
        ", [':route' => TASK_ADMIN_ROUTE, ':emp_code' => $empCode]);
        $cache[$empCode] = !empty($row['Y']);
    }
    return $cache[$empCode];
}

/**
 * The open task (all columns) when this user may decide it, else [].
 * $userTaskId = EPT_USER_TASKS.ID, $taskType = TASK_ID (e.g. '109'),
 * $tranCode   = the request it must belong to ('' = do not check).
 */
function taskAuthCanAct(string $userTaskId, string $taskType, string $empCode, string $tranCode = ''): array
{
    if (!ctype_digit($userTaskId) || !ctype_digit($taskType)) {
        return [];
    }

    $task = singRec("
        SELECT eut.*,
               CASE WHEN eut.EMP_CODE_FOR = :emp_code THEN 'Y'
                    WHEN eut.EMP_CODE_FOR IS NULL AND EXISTS (
                         SELECT 1 FROM EPT_PROFILE_TASK ept
                          WHERE ept.TASK_ID = eut.TASK_ID
                            AND ept.PROFILE_ID IN (SELECT PROFILE_ID FROM EPT_EMP_PROFILE WHERE EMP_CODE = :emp_code))
                    THEN 'Y' ELSE 'N' END AS IS_MINE__
          FROM EPT_USER_TASKS eut
         WHERE eut.ID = :id AND eut.TASK_ID = :task_type AND eut.STATUS = 'O'
    ", [':id' => $userTaskId, ':task_type' => $taskType, ':emp_code' => $empCode]);

    if (empty($task['ID'])) {
        return [];
    }
    if ($tranCode !== '' && (string)$task['TRAN_CODE'] !== $tranCode) {
        return [];
    }
    if ($task['IS_MINE__'] !== 'Y' && !taskAuthIsAdmin($empCode)) {
        return [];
    }
    unset($task['IS_MINE__']);
    return $task;
}

/**
 * For an admin: the open tasks of this type for the given requests, whoever they are
 * with (TRAN_CODE => [EPT_USER_TASKS.ID, ...], oldest first). [] for anyone else.
 * Used by the bulk approve / reject APIs so an admin can decide on behalf of anyone.
 */
function taskAuthAdminOpenTasks(string $taskType, array $tranCodes, string $empCode): array
{
    $tranCodes = array_values(array_unique(array_filter(array_map('strval', $tranCodes), 'ctype_digit')));
    if (!$tranCodes || !ctype_digit($taskType) || !taskAuthIsAdmin($empCode)) {
        return [];
    }
    $rows = multiRec("
        SELECT eut.ID, eut.TRAN_CODE
          FROM EPT_USER_TASKS eut
         WHERE eut.TASK_ID = :task_type AND eut.STATUS = 'O'
           AND eut.TRAN_CODE IN ('" . implode("','", $tranCodes) . "')
         ORDER BY eut.ID
    ", [':task_type' => $taskType]);

    $tasks = [];
    foreach ($rows ?: [] as $row) {
        $tasks[(string)$row['TRAN_CODE']][] = (string)$row['ID'];
    }
    return $tasks;
}
