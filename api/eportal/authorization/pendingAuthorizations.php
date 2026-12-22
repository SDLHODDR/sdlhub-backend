<?php
/*
 * Maintenance > Pending Authorizations (admin view, read only).
 * Every open authorization task (EPT_USER_TASKS.STATUS = 'O'), whoever it is assigned to,
 * so an admin can see what is pending with whom.
 *
 * GET                 -> JSON: { tasks: [...], generatedOn }
 * GET ?export=1       -> Excel: sheet "By Person" + sheet "All Tasks"
 *
 * Access: only users whose profile has the menu item eportal/pending-authorizations.
 *
 * The same tasks as the header's task counts (getAuthorization.php) are included:
 *   - Outdoor Duty 21 (review post remarks) only after the employee has submitted them,
 *   - Outdoor Duty 22 (post remarks) only while the employee still has something to do.
 * Tasks with no EMP_CODE_FOR go to every member of the profiles that have the task
 * (EPT_PROFILE_TASK): they are shown as assigned to that profile group.
 */
require_once __DIR__ . "/../masters/mastersCommon.php";

mastersRequireMenu('eportal/pending-authorizations', $empCode);

// Read only: release the session lock so other requests of this user are not held up.
session_write_close();

const PA_TASK_NAMES = [
    21 => 'Review Outdoor Duty Post Remarks',
    22 => 'Outdoor Duty Post Remarks',
];

/** "&amp;" etc. back to text (singRec / multiRec HTML-escape values). */
function paText($v): string
{
    return taskDescDates(trim(html_entity_decode(strip_tags((string)$v), ENT_QUOTES, 'UTF-8'))); // dates as 19-Dec-2026
}

try {
    $rows = multiRec("
        SELECT
            T.ID,
            T.TASK_ID,
            NVL(M.TASK_DESC, CASE T.TASK_ID WHEN 22 THEN 'Outdoor Duty Post Remarks'
                                            WHEN 21 THEN 'Review Outdoor Duty Post Remarks' END) AS TASK_NAME,
            T.TRAN_CODE,
            T.TRAN_DESC,
            TO_CHAR(NVL(T.CREATED_ON, T.CHG_ON), 'DD-Mon-YYYY') AS CREATED_ON,
            TO_CHAR(NVL(T.CREATED_ON, T.CHG_ON), 'YYYY-MM-DD') AS CREATED_YMD,
            TRUNC(SYSDATE) - TRUNC(NVL(T.CREATED_ON, T.CHG_ON)) AS AGE_DAYS,
            TO_CHAR(T.EXPIRE_ON, 'DD-Mon-YYYY') AS DUE_ON,
            CASE WHEN T.EXPIRE_ON < SYSDATE THEN 'Y' ELSE 'N' END AS OVERDUE,
            T.CREATED_BY,
            INITCAP(EPT_GET_EMP_NAME(T.CREATED_BY)) AS CREATED_BY_NAME,
            T.EMP_CODE_FOR,
            INITCAP(EPT_GET_EMP_NAME(T.EMP_CODE_FOR)) AS ASSIGNED_NAME,
            (SELECT EPT_GET_DEPT_NAME(HR_GET_DEPTCODE_ID(E.DEPT_CODE))
               FROM EPT_BCS_EMPLOYEE E WHERE E.EMP_CODE = T.EMP_CODE_FOR) AS ASSIGNED_DEPT,
            -- Purpose / subject typed on the request itself (TRAN_CODE = the request ID):
            -- outdoor duty = purpose of visit, leave = reason, ticket = remarks,
            -- conference = reason for the meeting.
            CASE
                WHEN NOT REGEXP_LIKE(T.TRAN_CODE, '^[0-9]+$') THEN NULL
                WHEN T.TASK_ID IN (349, 21, 22) THEN
                    (SELECT G.REMARKS FROM EPT_EMPLOYEE_GPASS G WHERE G.ID = TO_NUMBER(T.TRAN_CODE))
                WHEN T.TASK_ID = 109 THEN
                    (SELECT L.REASON FROM EPT_BCS_EMP_LEAVES_TEMP L WHERE L.ID = TO_NUMBER(T.TRAN_CODE))
                WHEN T.TASK_ID = 346 THEN
                    (SELECT K.REMARKS FROM EPT_BCS_TRVLTKT_REQUEST K WHERE K.ID = TO_NUMBER(T.TRAN_CODE))
                WHEN T.TASK_ID = 357 THEN
                    (SELECT C.REMARKS FROM EPT_CONF_ROOM_TRAN C WHERE C.ID = TO_NUMBER(T.TRAN_CODE))
            END AS PURPOSE
        FROM EPT_USER_TASKS T
        LEFT JOIN EPT_TASK_MASTER M ON M.ID = T.TASK_ID
        WHERE T.STATUS = 'O'
          AND (M.ID IS NOT NULL OR T.TASK_ID IN (21, 22))
          AND (T.TASK_ID NOT IN (21, 22)
               OR (T.TASK_ID = 21
                   AND EXISTS (SELECT 1 FROM EPT_EMPLOYEE_GPASS G
                               WHERE TO_CHAR(G.ID) = T.TRAN_CODE AND G.POST_REMARKS IS NOT NULL))
               OR (T.TASK_ID = 22
                   AND EXISTS (SELECT 1 FROM EPT_EMPLOYEE_GPASS G
                               WHERE TO_CHAR(G.ID) = T.TRAN_CODE AND G.STATUS = 'A'
                                 AND ((G.POST_REMARKS IS NULL AND G.GPASS_DATE < TRUNC(SYSDATE) + 1)
                                      OR (NOT EXISTS (SELECT 1 FROM EPT_USER_TASKS R WHERE R.TASK_ID = 21
                                                        AND R.TRAN_CODE = T.TRAN_CODE AND R.STATUS = 'O')
                                          AND EXISTS (SELECT 1 FROM EPT_USER_TASKS R WHERE R.TASK_ID = 21
                                                        AND R.TRAN_CODE = T.TRAN_CODE AND R.STATUS = 'C'))))))
        ORDER BY NVL(T.CREATED_ON, T.CHG_ON), T.ID
    ") ?: [];

    // Profile groups for tasks with no single assignee: task id -> "Profile A (3), Profile B (1)",
    // and the people in the small groups (up to 10 members) by name, so it is clear who can act.
    // Only current employees (STATUS 'A') count: people who left can still be in EPT_EMP_PROFILE.
    $groups = [];
    $groupPeople = [];
    foreach (multiRec("
        SELECT G.TASK_ID, G.PROFILE_DESC, G.MEMBERS, G.EMP_CODE,
               CASE WHEN G.MEMBERS <= 10 THEN INITCAP(EPT_GET_EMP_NAME(G.EMP_CODE)) END AS NAME
          FROM (SELECT PT.TASK_ID, PT.PROFILE_ID, P.PROFILE_DESC, M.EMP_CODE,
                       COUNT(M.EMP_CODE) OVER (PARTITION BY PT.TASK_ID, PT.PROFILE_ID) AS MEMBERS,
                       ROW_NUMBER() OVER (PARTITION BY PT.TASK_ID, PT.PROFILE_ID ORDER BY M.EMP_CODE) AS RN
                  FROM EPT_PROFILE_TASK PT
                  JOIN EPT_PROFILES P ON P.PROFILE_ID = PT.PROFILE_ID
                  LEFT JOIN (SELECT DISTINCT EP.PROFILE_ID, EP.EMP_CODE
                               FROM EPT_EMP_PROFILE EP
                               JOIN EPT_BCS_EMPLOYEE E ON E.EMP_CODE = EP.EMP_CODE
                              WHERE E.STATUS = 'A') M ON M.PROFILE_ID = PT.PROFILE_ID
                 WHERE PT.STATUS = 'A') G
         WHERE G.MEMBERS <= 10 OR G.RN = 1
         ORDER BY G.TASK_ID, G.PROFILE_DESC, G.PROFILE_ID, 5
    ") ?: [] as $g) {
        $taskId  = (int)$g['TASK_ID'];
        $members = (int)$g['MEMBERS'];
        $label   = paText($g['PROFILE_DESC']) . " ($members)";
        if (!in_array($label, $groups[$taskId] ?? [], true)) {
            $groups[$taskId][] = $label;
        }
        if ($members > 0 && $members <= 10) {
            $code = paText($g['EMP_CODE']);
            $groupPeople[$taskId][$code] = $code . ' - ' . paText($g['NAME']);
        }
    }

    $tasks = [];
    foreach ($rows as $r) {
        $taskId   = (int)$r['TASK_ID'];
        $assignee = trim((string)$r['EMP_CODE_FOR']);
        $tasks[] = [
            'id'           => (int)$r['ID'],
            'taskId'       => $taskId,
            'taskName'     => paText($r['TASK_NAME'] ?: (PA_TASK_NAMES[$taskId] ?? "Task $taskId")),
            'tranCode'     => paText($r['TRAN_CODE']),
            'details'      => paText($r['TRAN_DESC']),
            'purpose'      => paText($r['PURPOSE']),
            'createdOn'    => $r['CREATED_ON'] ?: '',
            'createdYmd'   => $r['CREATED_YMD'] ?: '',
            'ageDays'      => max(0, (int)$r['AGE_DAYS']),
            'dueOn'        => $r['DUE_ON'] ?: '',
            'overdue'      => $r['OVERDUE'] === 'Y',
            'raisedBy'     => paText($r['CREATED_BY']),
            'raisedByName' => paText($r['CREATED_BY_NAME']),
            // One person, or the profile group(s) that share the task
            'assignedTo'   => $assignee,
            'assignedName' => $assignee !== '' ? paText($r['ASSIGNED_NAME']) : '',
            'assignedDept' => $assignee !== '' ? paText($r['ASSIGNED_DEPT']) : '',
            'groupName'    => $assignee === '' ? implode(', ', $groups[$taskId] ?? ['Unassigned']) : '',
            'groupPeople'  => $assignee === '' ? array_values($groupPeople[$taskId] ?? []) : [],
        ];
    }

    if (empty($_GET['export'])) {
        header('Content-Type: application/json');
        apiResponse(true, "Pending authorizations loaded.", [
            'tasks'       => $tasks,
            // PHP on this server runs in UTC: show India time.
            'generatedOn' => (new DateTime('now', new DateTimeZone('Asia/Kolkata')))->format('d-M-Y H:i'),
        ]);
    }

    /* ---------------- Excel ---------------- */
    require_once __DIR__ . '/../../../vendor/autoload.php';

    $book = new \PhpOffice\PhpSpreadsheet\Spreadsheet();

    // Sheet 1: who has how many
    $byPerson = [];
    $taskNames = [];
    foreach ($tasks as $t) {
        $key = $t['assignedTo'] !== '' ? $t['assignedTo'] : 'G:' . $t['groupName'];
        $taskNames[$t['taskName']] = true;
        if (!isset($byPerson[$key])) {
            $byPerson[$key] = [
                'who'     => $t['assignedTo'] !== '' ? "{$t['assignedTo']} - {$t['assignedName']}" : "Group: {$t['groupName']}",
                'dept'    => $t['assignedDept'],
                'counts'  => [],
                'total'   => 0,
                'overdue' => 0,
                'oldest'  => 0,
            ];
        }
        $p = &$byPerson[$key];
        $p['counts'][$t['taskName']] = ($p['counts'][$t['taskName']] ?? 0) + 1;
        $p['total']++;
        $p['overdue'] += $t['overdue'] ? 1 : 0;
        $p['oldest'] = max($p['oldest'], $t['ageDays']);
        unset($p);
    }
    uasort($byPerson, fn($a, $b) => $b['total'] <=> $a['total'] ?: strcmp($a['who'], $b['who']));
    $taskNames = array_keys($taskNames);
    sort($taskNames);

    $sheet = $book->getActiveSheet();
    $sheet->setTitle('By Person');
    $head = array_merge(['Assigned To', 'Department'], $taskNames, ['Total', 'Overdue', 'Oldest (days)']);
    $sheet->fromArray($head, null, 'A1');
    $row = 2;
    foreach ($byPerson as $p) {
        $line = [$p['who'], $p['dept']];
        foreach ($taskNames as $n) {
            $line[] = $p['counts'][$n] ?? 0;
        }
        array_push($line, $p['total'], $p['overdue'], $p['oldest']);
        $sheet->fromArray($line, null, "A$row");
        $row++;
    }

    // Sheet 2: every task
    $sheet2 = $book->createSheet();
    $sheet2->setTitle('All Tasks');
    $sheet2->fromArray(['Task', 'Details', 'Purpose of Visit', 'Raised By', 'Assigned To', 'Department', 'Created On', 'Pending (days)', 'Due On', 'Overdue', 'Ref No'], null, 'A1');
    $row = 2;
    foreach ($tasks as $t) {
        $sheet2->fromArray([
            $t['taskName'],
            $t['details'],
            $t['purpose'],
            trim("{$t['raisedBy']} - {$t['raisedByName']}", ' -'),
            $t['assignedTo'] !== '' ? "{$t['assignedTo']} - {$t['assignedName']}"
                : "Group: {$t['groupName']}" . ($t['groupPeople'] ? ' - ' . implode(', ', $t['groupPeople']) : ''),
            $t['assignedDept'],
            $t['createdOn'],
            $t['ageDays'],
            $t['dueOn'],
            $t['overdue'] ? 'Yes' : 'No',
            $t['tranCode'],
        ], null, "A$row");
        $row++;
    }

    foreach ([$sheet, $sheet2] as $s) {
        $last = $s->getHighestColumn();
        $s->getStyle("A1:{$last}1")->getFont()->setBold(true);
        $s->getStyle("A1:{$last}1")->getFill()
          ->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)->getStartColor()->setRGB('FDE7CF');
        $s->freezePane('A2');
        $s->setAutoFilter("A1:{$last}1");
        foreach ($s->getColumnIterator() as $col) {
            $s->getColumnDimension($col->getColumnIndex())->setAutoSize(true);
        }
    }
    $book->setActiveSheetIndex(0);

    while (ob_get_level()) {
        ob_end_clean();
    }
    $file = 'Pending_Authorizations_' . date('d-M-Y') . '.xlsx';
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $file . '"');
    header('Cache-Control: max-age=0');
    (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($book))->save('php://output');
    exit;

} catch (Throwable $e) {
    logOracleError(['message' => $e->getMessage(), 'file' => $e->getFile(), 'line' => $e->getLine()], 'pendingAuthorizations.php');
    header('Content-Type: application/json');
    apiResponse(false, "Unable to load the pending authorizations.", null, 500);
}
