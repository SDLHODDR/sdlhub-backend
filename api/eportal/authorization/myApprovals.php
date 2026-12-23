<?php
/*
 * Dashboard > Approvals inbox (read only).
 * Every open task waiting for the logged-in employee, one row per request, oldest first,
 * across all task types (leave, outdoor duty, ticket booking, conference room ...).
 *
 * GET -> JSON: { tasks: [...], total, overdue, generatedOn }
 *
 * The tasks are exactly the ones counted by the header's task icon (getAuthorization.php):
 *   - assigned to me (EMP_CODE_FOR), or unassigned and given to one of my profiles
 *     (EPT_PROFILE_TASK),
 *   - Outdoor Duty 21 (review post remarks) only after the employee has submitted them,
 *   - Outdoor Duty 22 (my post remarks) only while I still have something to do.
 * Keep the two queries in step.
 */
require_once __DIR__ . "/../gatepass/gp_head.php";

// Always the current list: it changes as soon as a task is authorized or rejected.
header("Cache-Control: no-store");

// Most requests shown; the header count and the task pages show the rest.
const MA_MAX_ROWS = 200;

const MA_TASK_NAMES = [
    21 => 'Review Outdoor Duty Post Remarks',
    22 => 'Outdoor Duty Post Remarks',
];

/** "&amp;" etc. back to text (TRAN_DESC is stored HTML-escaped in places). */
function maText($v): string
{
    return taskDescDates(trim(html_entity_decode(strip_tags((string)$v), ENT_QUOTES, 'UTF-8'))); // dates as 19-Dec-2026
}

try {
    $rows = multiRec("
        SELECT * FROM (
            SELECT
                T.ID,
                T.TASK_ID,
                NVL(M.TASK_DESC, CASE T.TASK_ID WHEN 22 THEN 'Outdoor Duty Post Remarks'
                                                WHEN 21 THEN 'Review Outdoor Duty Post Remarks' END) AS TASK_NAME,
                T.TRAN_CODE,
                T.TRAN_DESC,
                TO_CHAR(NVL(T.CREATED_ON, T.CHG_ON), 'DD-Mon-YYYY') AS CREATED_ON,
                TRUNC(SYSDATE) - TRUNC(NVL(T.CREATED_ON, T.CHG_ON)) AS AGE_DAYS,
                TO_CHAR(T.EXPIRE_ON, 'DD-Mon-YYYY') AS DUE_ON,
                CASE WHEN T.EXPIRE_ON < SYSDATE THEN 'Y' ELSE 'N' END AS OVERDUE,
                T.CREATED_BY,
                INITCAP(EPT_GET_EMP_NAME(T.CREATED_BY)) AS CREATED_BY_NAME
            FROM EPT_USER_TASKS T
            LEFT JOIN EPT_TASK_MASTER M ON M.ID = T.TASK_ID
            WHERE T.STATUS = 'O'
              AND (M.ID IS NOT NULL OR T.TASK_ID IN (21, 22))
              AND (T.EMP_CODE_FOR = :emp_code
                   OR (T.EMP_CODE_FOR IS NULL
                       AND T.TASK_ID IN (SELECT PT.TASK_ID
                                           FROM EPT_PROFILE_TASK PT
                                           JOIN EPT_EMP_PROFILE EP ON EP.PROFILE_ID = PT.PROFILE_ID
                                          WHERE EP.EMP_CODE = :emp_code)))
              AND (T.TASK_ID NOT IN (21, 22)
                   OR (T.EMP_CODE_FOR = :emp_code
                       AND ((T.TASK_ID = 21
                             AND EXISTS (SELECT 1 FROM EPT_EMPLOYEE_GPASS G
                                         WHERE TO_CHAR(G.ID) = T.TRAN_CODE AND G.POST_REMARKS IS NOT NULL))
                            OR (T.TASK_ID = 22
                                AND EXISTS (SELECT 1 FROM EPT_EMPLOYEE_GPASS G
                                            WHERE TO_CHAR(G.ID) = T.TRAN_CODE AND G.STATUS = 'A'
                                              AND ((G.POST_REMARKS IS NULL AND G.GPASS_DATE < TRUNC(SYSDATE) + 1)
                                                   OR (NOT EXISTS (SELECT 1 FROM EPT_USER_TASKS R WHERE R.TASK_ID = 21
                                                                     AND R.TRAN_CODE = T.TRAN_CODE AND R.STATUS = 'O')
                                                       AND EXISTS (SELECT 1 FROM EPT_USER_TASKS R WHERE R.TASK_ID = 21
                                                                     AND R.TRAN_CODE = T.TRAN_CODE AND R.STATUS = 'C'))))))))
            ORDER BY NVL(T.CREATED_ON, T.CHG_ON), T.ID
        ) WHERE ROWNUM <= " . MA_MAX_ROWS . "
    ", [':emp_code' => (string)$empCode]) ?: [];

    $tasks = [];
    $overdue = 0;
    foreach ($rows as $r) {
        $taskId = (int)$r['TASK_ID'];
        // 22 is my own outdoor duty (created by the approver): no "raised by".
        $raisedBy = $taskId === 22 ? '' : maText($r['CREATED_BY']);
        $isOverdue = $r['OVERDUE'] === 'Y';
        $overdue += $isOverdue ? 1 : 0;
        $tasks[] = [
            'id'           => (int)$r['ID'],
            'taskId'       => $taskId,
            'taskName'     => maText($r['TASK_NAME'] ?: (MA_TASK_NAMES[$taskId] ?? "Task $taskId")),
            'tranCode'     => maText($r['TRAN_CODE']),
            'details'      => maText($r['TRAN_DESC']),
            'createdOn'    => $r['CREATED_ON'] ?: '',
            'ageDays'      => max(0, (int)$r['AGE_DAYS']),
            'dueOn'        => $r['DUE_ON'] ?: '',
            'overdue'      => $isOverdue,
            'raisedBy'     => $raisedBy,
            'raisedByName' => $raisedBy !== '' ? maText($r['CREATED_BY_NAME']) : '',
        ];
    }

    apiResponse(true, "Approvals inbox loaded.", [
        'tasks'       => $tasks,
        'total'       => count($tasks),
        'overdue'     => $overdue,
        // PHP on this server runs in UTC: show India time.
        'generatedOn' => (new DateTime('now', new DateTimeZone('Asia/Kolkata')))->format('d-M-Y H:i'),
    ]);
} catch (Throwable $e) {
    logOracleError(['message' => $e->getMessage(), 'file' => $e->getFile(), 'line' => $e->getLine()], 'myApprovals.php');
    apiResponse(false, "Unable to load your approvals.", null, 500);
}
