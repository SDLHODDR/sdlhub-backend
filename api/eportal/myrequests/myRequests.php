<?php
/*
 * My Requests: one list of the logged-in employee's own leave, outdoor duty, ticket booking
 * and conference room requests, with where each one stands:
 *   - status (pending / approved / rejected / cancelled, or "needs your action"),
 *   - who it is pending with (the open authorization task in EPT_USER_TASKS), since when,
 *   - who decided it, when, and their remark,
 *   - the request's history (each authorization task), for the details popup.
 *
 * GET ?months=3|6|12  -> requests made or falling in the last N months (default 3).
 *                        Open requests (pending / not sent) of the last 12 months are always included.
 *
 * Read only; only the employee's own requests, so no menu check beyond being logged in.
 *
 * Requests and their approval task (TRAN_CODE = the request ID):
 *   Leave         EPT_BCS_EMP_LEAVES_TEMP   task 109   T pending, A approved, R rejected, X cancelled
 *   Outdoor Duty  EPT_EMPLOYEE_GPASS        task 349   N not sent, T, A, R, X, C closed
 *                 (+ task 22 = the employee's post-visit remarks, 21 = the approver's review)
 *   Ticket        EPT_BCS_TRVLTKT_REQUEST   task 346   N not sent, T, A, R, X
 *   Conference    EPT_CONF_ROOM_TRAN        task 357   N planned (not sent), T, A confirmed, R, X
 * Oracle 11g: no FETCH FIRST, no outer-query alias inside a nested JOIN ... ON.
 */

require_once __DIR__ . "/../../config/session.php";
require_once __DIR__ . "/../../cors.php";
require_once __DIR__ . "/../../config/db.php";

$sql___func___con = db_eportal();

require_once __DIR__ . "/../../config/functions.php";
require_once __DIR__ . "/../../config/utils.php";
require_once __DIR__ . "/../common/masterData.php";
require_once __DIR__ . "/../common/richText.php";

header("Content-Type: application/json");

if ($_SERVER["REQUEST_METHOD"] !== "GET") {
    apiResponse(false, "Invalid request method", null, 405);
}
if (!isset($_SESSION["emp_code"])) {
    apiResponse(false, "Unauthorized Access", null, 401);
}
$me = trim((string)$_SESSION["emp_code"]);
// Read only: release the session lock so the page's other requests are not held up.
session_write_close();

const MR_PERIODS = [3, 6, 12];
const MR_OPEN_MONTHS = 12; // open requests this old are still listed, whatever the period

/* Module -> its approval task, page and labels per status code */
const MR_MODULES = [
    'LEAVE' => ['task' => 109, 'name' => 'Leave',          'route' => '/eportal/leave'],
    'OD'    => ['task' => 349, 'name' => 'Outdoor Duty',   'route' => '/eportal/gatepass'],
    'TKT'   => ['task' => 346, 'name' => 'Ticket Booking', 'route' => '/eportal/ticket-booking-req'],
    'CONF'  => ['task' => 357, 'name' => 'Conference Room','route' => '/eportal/conference-room'],
];
const MR_OD_POST_REMARKS_TASK = 22; // the employee's own task: write the post-visit remarks
const MR_OD_REVIEW_TASK = 21;       // the approver reads those remarks

/* status code -> [stage, label]; stage drives the tiles and colours */
const MR_STATUS = [
    'LEAVE' => ['T' => ['PENDING', 'Pending approval'], 'A' => ['APPROVED', 'Approved'],
                'R' => ['REJECTED', 'Rejected'], 'X' => ['CANCELLED', 'Cancelled']],
    'OD'    => ['N' => ['ACTION', 'Not sent for authorization'], 'T' => ['PENDING', 'Pending approval'],
                'A' => ['APPROVED', 'Approved'], 'R' => ['REJECTED', 'Rejected'],
                'X' => ['CANCELLED', 'Cancelled'], 'C' => ['CANCELLED', 'Closed']],
    'TKT'   => ['N' => ['ACTION', 'Not sent for authorization'], 'T' => ['PENDING', 'Pending authorization'],
                'A' => ['APPROVED', 'Authorized'], 'R' => ['REJECTED', 'Rejected'], 'X' => ['CANCELLED', 'Cancelled']],
    'CONF'  => ['N' => ['ACTION', 'Planned, not sent for confirmation'], 'T' => ['PENDING', 'Confirmation pending'],
                'A' => ['APPROVED', 'Confirmed'], 'R' => ['REJECTED', 'Rejected'], 'X' => ['CANCELLED', 'Cancelled']],
];

// Written by ePortal itself when a request is cancelled, not by an authoriser.
const MR_SYSTEM_REMARKS = ['Auto Closed , Cancelled Ticket'];

function mrText($v): string
{
    return trim(preg_replace('/\s+/u', ' ', gpHtmlText((string)$v)));
}

function mrRows(string $sql, array $binds): array
{
    return multiRec($sql, $binds, ["encodeHtml" => false]) ?: [];
}

/** "3 days" / "1 day" */
function mrDays(float $n): string
{
    if ($n == 0.5) return 'Half day';
    $s = rtrim(rtrim(number_format($n, 1, '.', ''), '0'), '.');
    return $s . ($n == 1 ? ' day' : ' days');
}

/** Digits-only IDs as a SQL IN list of strings (TRAN_CODE is VARCHAR2), in chunks under 1000. */
function mrInChunks(array $ids): array
{
    $ids = array_values(array_unique(array_filter(array_map('strval', $ids), 'ctype_digit')));
    return array_map(fn($part) => "'" . implode("','", $part) . "'", array_chunk($ids, 900));
}

try {
    $months = (int)($_GET['months'] ?? 3);
    if (!in_array($months, MR_PERIODS, true)) $months = 3;

    $b = [':me' => $me, ':months' => $months, ':openm' => MR_OPEN_MONTHS];
    // "In the period", or still open and not older than MR_OPEN_MONTHS.
    $inRange = fn(string $reqCol, string $eventCol, string $openCond) => "
        ($reqCol >= ADD_MONTHS(TRUNC(SYSDATE), -:months) OR $eventCol >= ADD_MONTHS(TRUNC(SYSDATE), -:months)
         OR ($openCond AND $reqCol >= ADD_MONTHS(TRUNC(SYSDATE), -:openm)))";

    $requests = []; // key "MOD:ID" => request

    /* ---------- Leave ---------- */
    foreach (mrRows("
        SELECT L.ID, TRIM(L.LVE_CODE) LVE_CODE, L.TOTAL_DAYS, L.REASON, L.STATUS,
               (SELECT MAX(B.LVE_DESC) FROM EPT_BCS_LEAVES B WHERE TRIM(B.LVE_CODE) = TRIM(L.LVE_CODE)) LVE_DESC,
               TO_CHAR(L.LVE_DATE_FR, 'DD-Mon-YYYY') FR, TO_CHAR(L.LVE_DATE_TO, 'DD-Mon-YYYY') TOD,
               TO_CHAR(L.LVE_DATE_FR, 'YYYY-MM-DD') EVENT_YMD,
               TO_CHAR(NVL(L.CHG_ON, L.LVE_DATE_FR), 'DD-Mon-YYYY') REQ_ON,
               TO_CHAR(NVL(L.CHG_ON, L.LVE_DATE_FR), 'YYYY-MM-DD') REQ_YMD,
               TRUNC(SYSDATE) - TRUNC(NVL(L.CHG_ON, L.LVE_DATE_FR)) REQ_AGE,
               CASE WHEN L.APRVR_ID IS NOT NULL THEN LPAD(TO_CHAR(L.APRVR_ID), 5, '0') END APRVR,
               CASE WHEN L.APRVR_ID IS NOT NULL AND L.STATUS = 'T'
                    THEN INITCAP(EPT_GET_EMP_NAME(LPAD(TO_CHAR(L.APRVR_ID), 5, '0'))) END APRVR_NAME
          FROM EPT_BCS_EMP_LEAVES_TEMP L
         WHERE L.EMP_CODE = :me
           AND " . $inRange('NVL(L.CHG_ON, L.LVE_DATE_FR)', 'L.LVE_DATE_TO', "L.STATUS = 'T'") . "
    ", $b) as $r) {
        $desc = ucwords(strtolower(mrText($r['LVE_DESC']))) ?: $r['LVE_CODE'];
        $dates = $r['FR'] === $r['TOD'] ? $r['FR'] : "{$r['FR']} to {$r['TOD']}";
        $requests["LEAVE:{$r['ID']}"] = [
            'module' => 'LEAVE', 'id' => (string)$r['ID'], 'status' => $r['STATUS'],
            'title' => $desc . ($r['LVE_CODE'] && $desc !== $r['LVE_CODE'] ? " ({$r['LVE_CODE']})" : ''),
            'detail' => $dates . ' · ' . mrDays((float)$r['TOTAL_DAYS']),
            'purpose' => mrText($r['REASON']),
            'eventYmd' => $r['EVENT_YMD'], 'reqOn' => $r['REQ_ON'], 'reqYmd' => $r['REQ_YMD'], 'reqAge' => (int)$r['REQ_AGE'],
            'fallbackWith' => $r['APRVR'] ? ['code' => $r['APRVR'], 'name' => mrText($r['APRVR_NAME'])] : null,
        ];
    }

    /* ---------- Outdoor Duty ---------- */
    foreach (mrRows("
        SELECT G.ID, G.STATUS, G.REMARKS,
               " . masterDataLabelSql(MASTER_OUTDOOR_DUTY_TYPE, 'G.OUT_TYPE') . " OUT_TYPE,
               TO_CHAR(G.GPASS_DATE, 'DD-Mon-YYYY') OD_DATE, TO_CHAR(G.GPASS_DATE, 'YYYY-MM-DD') EVENT_YMD,
               TO_CHAR(NVL(G.CHG_ON, G.GPASS_DATE), 'DD-Mon-YYYY') REQ_ON,
               TO_CHAR(NVL(G.CHG_ON, G.GPASS_DATE), 'YYYY-MM-DD') REQ_YMD,
               TRUNC(SYSDATE) - TRUNC(NVL(G.CHG_ON, G.GPASS_DATE)) REQ_AGE,
               CASE WHEN G.POST_REMARKS IS NULL THEN 'N' ELSE 'Y' END HAS_POST,
               CASE WHEN G.GPASS_DATE < TRUNC(SYSDATE) + 1 THEN 'Y' ELSE 'N' END STARTED
          FROM EPT_EMPLOYEE_GPASS G
         WHERE (G.EMP_CODE = :me OR G.CHG_BY = :me)
           AND " . $inRange('NVL(G.CHG_ON, G.GPASS_DATE)', 'G.GPASS_DATE', "G.STATUS IN ('N', 'T')") . "
    ", $b) as $r) {
        $requests["OD:{$r['ID']}"] = [
            'module' => 'OD', 'id' => (string)$r['ID'], 'status' => $r['STATUS'],
            'title' => mrText($r['OUT_TYPE']) ?: 'Outdoor Duty',
            'detail' => $r['OD_DATE'],
            'purpose' => mrText($r['REMARKS']),
            'eventYmd' => $r['EVENT_YMD'], 'reqOn' => $r['REQ_ON'], 'reqYmd' => $r['REQ_YMD'], 'reqAge' => (int)$r['REQ_AGE'],
            'hasPostRemarks' => $r['HAS_POST'] === 'Y', 'started' => $r['STARTED'] === 'Y',
        ];
    }

    /* ---------- Ticket booking ---------- */
    foreach (mrRows("
        SELECT K.ID, K.STATUS, K.REMARKS, K.PERSON_NAME, K.EMP_CODE, K.TRVL_FROM_LOC, K.TRVL_TO_LOC,
               " . masterDataLabelSql(MASTER_TRAVEL_MODE, 'K.TRVL_MODE') . " TRVL_MODE,
               TO_CHAR(K.TRVL_DATE, 'DD-Mon-YYYY') TRVL_DATE, TO_CHAR(K.TRVL_DATE, 'YYYY-MM-DD') EVENT_YMD,
               TO_CHAR(NVL(K.REQ_DATE, K.TRVL_DATE), 'DD-Mon-YYYY') REQ_ON,
               TO_CHAR(NVL(K.REQ_DATE, K.TRVL_DATE), 'YYYY-MM-DD') REQ_YMD,
               TRUNC(SYSDATE) - TRUNC(NVL(K.REQ_DATE, K.TRVL_DATE)) REQ_AGE
          FROM EPT_BCS_TRVLTKT_REQUEST K
         WHERE (K.REQ_BY = :me OR K.EMP_CODE = :me)
           AND " . $inRange('NVL(K.REQ_DATE, K.TRVL_DATE)', 'K.TRVL_DATE', "K.STATUS IN ('N', 'T')") . "
    ", $b) as $r) {
        $route = trim(mrText($r['TRVL_FROM_LOC']) . ' → ' . mrText($r['TRVL_TO_LOC']), ' →');
        $who = mrText($r['PERSON_NAME']);
        $requests["TKT:{$r['ID']}"] = [
            'module' => 'TKT', 'id' => (string)$r['ID'], 'status' => $r['STATUS'],
            'title' => trim((mrText($r['TRVL_MODE']) ?: 'Ticket') . ($route ? " · $route" : '')),
            'detail' => $r['TRVL_DATE'] . ($who && trim((string)$r['EMP_CODE']) !== $me ? " · for " . ucwords(strtolower($who)) : ''),
            'purpose' => mrText($r['REMARKS']),
            'eventYmd' => $r['EVENT_YMD'], 'reqOn' => $r['REQ_ON'], 'reqYmd' => $r['REQ_YMD'], 'reqAge' => (int)$r['REQ_AGE'],
        ];
    }

    /* ---------- Conference room ---------- */
    foreach (mrRows("
        SELECT C.ID, C.STATUS, C.REMARKS, C.NOOF_ATTD,
               (SELECT R.ROOM_LABEL FROM EPT_CONF_ROOMS R WHERE R.ID = C.ROOM_ID) ROOM,
               TO_CHAR(C.START_TIME, 'DD-Mon-YYYY') MEET_DATE,
               TO_CHAR(C.START_TIME, 'HH24:MI') T_FROM, TO_CHAR(C.END_TIME, 'HH24:MI') T_TO,
               TO_CHAR(C.START_TIME, 'YYYY-MM-DD') EVENT_YMD,
               TO_CHAR(NVL(C.CHG_ON, C.START_TIME), 'DD-Mon-YYYY') REQ_ON,
               TO_CHAR(NVL(C.CHG_ON, C.START_TIME), 'YYYY-MM-DD') REQ_YMD,
               TRUNC(SYSDATE) - TRUNC(NVL(C.CHG_ON, C.START_TIME)) REQ_AGE,
               CASE WHEN C.END_TIME <= SYSDATE THEN 'Y' ELSE 'N' END IS_OVER
          FROM EPT_CONF_ROOM_TRAN C
         WHERE (C.BOOK_BY_EMP = :me OR C.CHG_BY = :me)
           AND C.STATUS IN ('A', 'X', 'N', 'T', 'R')
           AND " . $inRange('NVL(C.CHG_ON, C.START_TIME)', 'C.START_TIME', "C.STATUS IN ('N', 'T') AND C.END_TIME > SYSDATE") . "
    ", $b) as $r) {
        $requests["CONF:{$r['ID']}"] = [
            'module' => 'CONF', 'id' => (string)$r['ID'], 'status' => $r['STATUS'],
            'title' => mrText($r['ROOM']) ?: 'Conference Room',
            'detail' => "{$r['MEET_DATE']} · {$r['T_FROM']}–{$r['T_TO']}",
            'purpose' => mrText($r['REMARKS']),
            'eventYmd' => $r['EVENT_YMD'], 'reqOn' => $r['REQ_ON'], 'reqYmd' => $r['REQ_YMD'], 'reqAge' => (int)$r['REQ_AGE'],
            'isOver' => $r['IS_OVER'] === 'Y',
        ];
    }

    /* ---------- Their authorization tasks ---------- */
    $idsBy = [];
    foreach ($requests as $q) $idsBy[$q['module']][] = $q['id'];
    $taskIdsOf = ['LEAVE' => [109], 'OD' => [349, MR_OD_POST_REMARKS_TASK, MR_OD_REVIEW_TASK], 'TKT' => [346], 'CONF' => [357]];
    $moduleOfTask = [109 => 'LEAVE', 349 => 'OD', 21 => 'OD', 22 => 'OD', 346 => 'TKT', 357 => 'CONF'];

    $tasksOf = []; // "MOD:ID" => [task, ...] (oldest first)
    foreach ($idsBy as $mod => $ids) {
        foreach (mrInChunks($ids) as $in) {
            foreach (mrRows("
                SELECT T.ID, T.TASK_ID, T.TRAN_CODE, T.STATUS, T.EMP_CODE_FOR, T.REMARKS,
                       CASE WHEN T.EMP_CODE_FOR IS NOT NULL THEN INITCAP(EPT_GET_EMP_NAME(T.EMP_CODE_FOR)) END FOR_NAME,
                       CASE WHEN T.STATUS = 'O' AND T.EMP_CODE_FOR IS NOT NULL THEN
                            (SELECT EPT_GET_DEPT_NAME(HR_GET_DEPTCODE_ID(E.DEPT_CODE))
                               FROM EPT_BCS_EMPLOYEE E WHERE E.EMP_CODE = T.EMP_CODE_FOR) END FOR_DEPT,
                       TO_CHAR(NVL(T.CREATED_ON, T.CHG_ON), 'DD-Mon-YYYY') SINCE,
                       TRUNC(SYSDATE) - TRUNC(NVL(T.CREATED_ON, T.CHG_ON)) AGE,
                       CASE WHEN T.EXPIRE_ON < SYSDATE THEN 'Y' ELSE 'N' END OVERDUE,
                       T.AUTH_BY,
                       CASE WHEN T.STATUS = 'C' AND T.AUTH_BY IS NOT NULL THEN INITCAP(EPT_GET_EMP_NAME(T.AUTH_BY)) END AUTH_NAME,
                       TO_CHAR(T.AUTH_ON, 'DD-Mon-YYYY HH:MI AM') AUTH_ON
                  FROM EPT_USER_TASKS T
                 WHERE T.TASK_ID IN (" . implode(',', $taskIdsOf[$mod]) . ")
                   AND T.TRAN_CODE IN ($in)
                   AND T.STATUS IN ('O', 'C')
                 ORDER BY T.ID
            ", []) as $t) {
                $taskId = (int)$t['TASK_ID'];
                $key = ($moduleOfTask[$taskId] ?? $mod) . ':' . $t['TRAN_CODE'];
                $for = trim((string)$t['EMP_CODE_FOR']);
                // The approval tasks are the approver's; a copy for the employee themself is not "pending with" anyone.
                if ($taskId !== MR_OD_POST_REMARKS_TASK && $for === $me) continue;
                $tasksOf[$key][] = [
                    'taskId' => $taskId, 'open' => $t['STATUS'] === 'O',
                    'forCode' => $for, 'forName' => mrText($t['FOR_NAME']), 'forDept' => mrText($t['FOR_DEPT']),
                    'since' => $t['SINCE'] ?: '', 'age' => max(0, (int)$t['AGE']), 'overdue' => $t['OVERDUE'] === 'Y',
                    'authBy' => trim((string)$t['AUTH_BY']), 'authName' => mrText($t['AUTH_NAME']),
                    'authOn' => $t['AUTH_ON'] ?: '', 'remarks' => mrText($t['REMARKS']),
                ];
            }
        }
    }

    /* ---------- Profile groups, for tasks with no single assignee ---------- */
    $groups = []; // task id -> ['label' => "...", 'people' => [names]]
    $groupRows = mrRows("
        SELECT G.TASK_ID, G.PROFILE_ID, G.PROFILE_DESC, G.MEMBERS,
               CASE WHEN G.MEMBERS <= 5 THEN INITCAP(EPT_GET_EMP_NAME(G.EMP_CODE)) END NAME
          FROM (SELECT PT.TASK_ID, PT.PROFILE_ID, P.PROFILE_DESC, M.EMP_CODE,
                       COUNT(M.EMP_CODE) OVER (PARTITION BY PT.TASK_ID, PT.PROFILE_ID) MEMBERS,
                       ROW_NUMBER() OVER (PARTITION BY PT.TASK_ID, PT.PROFILE_ID ORDER BY M.EMP_CODE) RN
                  FROM EPT_PROFILE_TASK PT
                  JOIN EPT_PROFILES P ON P.PROFILE_ID = PT.PROFILE_ID
                  LEFT JOIN (SELECT DISTINCT EP.PROFILE_ID, EP.EMP_CODE
                               FROM EPT_EMP_PROFILE EP
                               JOIN EPT_BCS_EMPLOYEE E ON E.EMP_CODE = EP.EMP_CODE
                              WHERE E.STATUS = 'A') M ON M.PROFILE_ID = PT.PROFILE_ID
                 WHERE PT.STATUS = 'A' AND PT.TASK_ID IN (109, 346, 349, 357)) G
         WHERE G.MEMBERS <= 5 OR G.RN = 1
         ORDER BY G.TASK_ID, G.PROFILE_ID, G.EMP_CODE
    ", []);
    // The Admin profile (1) can act on everything: name the task's own team when there is one.
    $byTask = [];
    foreach ($groupRows as $g) $byTask[(int)$g['TASK_ID']][(int)$g['PROFILE_ID']][] = $g;
    foreach ($byTask as $taskId => $profiles) {
        if (count($profiles) > 1) unset($profiles[1]);
        $labels = [];
        $people = [];
        foreach ($profiles as $rows) {
            $labels[] = mrText($rows[0]['PROFILE_DESC']);
            foreach ($rows as $g) if ($g['NAME']) $people[] = mrText($g['NAME']);
        }
        $groups[$taskId] = ['label' => implode(', ', $labels), 'people' => array_values(array_unique($people))];
    }

    /* ---------- Put each request together ---------- */
    $out = [];
    foreach ($requests as $key => $q) {
        $mod = $q['module'];
        $cfg = MR_MODULES[$mod];
        [$stage, $label] = MR_STATUS[$mod][$q['status']] ?? ['OTHER', $q['status']];
        $tasks = $tasksOf[$key] ?? [];
        $main = array_values(array_filter($tasks, fn($t) => $t['taskId'] === $cfg['task']));

        $pendingWith = null;
        $action = '';
        $note = '';

        // A booking never confirmed before the meeting ended is not waiting for anyone any more.
        if ($mod === 'CONF' && $stage === 'PENDING' && !empty($q['isOver'])) {
            [$stage, $label] = ['CANCELLED', 'Not confirmed (meeting time over)'];
        }

        if ($stage === 'PENDING') {
            $open = array_values(array_filter($main, fn($t) => $t['open']));
            $t = $open[0] ?? null;
            if ($t && $t['forCode'] !== '') {
                $pendingWith = ['type' => 'person', 'code' => $t['forCode'], 'name' => $t['forName'], 'dept' => $t['forDept'],
                                'since' => $t['since'], 'days' => $t['age'], 'overdue' => $t['overdue']];
            } elseif ($t) {
                $grp = $groups[$cfg['task']] ?? ['label' => 'the approvers', 'people' => []];
                $pendingWith = ['type' => 'group', 'name' => $grp['label'], 'people' => $grp['people'],
                                'since' => $t['since'], 'days' => $t['age'], 'overdue' => $t['overdue']];
            } elseif (!empty($q['fallbackWith'])) {
                // Old leave requests with no open task: the approver saved on the request.
                $pendingWith = ['type' => 'person', 'code' => $q['fallbackWith']['code'], 'name' => $q['fallbackWith']['name'],
                                'dept' => '', 'since' => $q['reqOn'], 'days' => $q['reqAge'], 'overdue' => false];
            } else {
                $note = 'No approver task found. Please check with HR / Admin.';
            }
        }

        if ($stage === 'ACTION') {
            if ($mod === 'CONF' && !empty($q['isOver'])) {
                [$stage, $label] = ['CANCELLED', 'Planned, never sent (meeting time over)'];
            } else {
                $action = $mod === 'CONF' ? 'Send it for confirmation' : 'Send it for authorization';
            }
        }

        // Outdoor duty after approval: the employee's post-visit remarks, then the approver's review.
        if ($mod === 'OD' && $q['status'] === 'A') {
            $postOpen = array_filter($tasks, fn($t) => $t['taskId'] === MR_OD_POST_REMARKS_TASK && $t['open']);
            $review = array_values(array_filter($tasks, fn($t) => $t['taskId'] === MR_OD_REVIEW_TASK && $t['open']));
            if ($postOpen && !$q['hasPostRemarks'] && $q['started']) {
                $stage = 'ACTION';
                $action = 'Add your post-visit remarks';
            } elseif ($review && $q['hasPostRemarks']) {
                $r = $review[0];
                $note = 'Post-visit remarks waiting to be read by '
                      . ($r['forName'] ?: ($groups[349]['label'] ?? 'the approver')) . " since {$r['since']}";
            }
        }

        // Who decided it: the latest closed approval task.
        $decision = null;
        if (in_array($stage, ['APPROVED', 'REJECTED', 'ACTION'], true) && $q['status'] !== 'N') {
            $closed = array_values(array_filter($main, fn($t) => !$t['open'] && $t['authBy'] !== ''));
            $last = $closed ? end($closed) : null;
            if ($last) {
                $remarks = in_array($last['remarks'], MR_SYSTEM_REMARKS, true) ? '' : $last['remarks'];
                $decision = ['code' => $last['authBy'], 'name' => $last['authName'], 'on' => $last['authOn'], 'remarks' => $remarks];
            }
        }

        // History for the details popup.
        $history = [['what' => 'Requested', 'who' => '', 'on' => $q['reqOn'], 'remarks' => '']];
        foreach ($tasks as $t) {
            $what = [MR_OD_POST_REMARKS_TASK => 'Post-visit remarks (your task)',
                     MR_OD_REVIEW_TASK => 'Post-visit remarks review'][$t['taskId']] ?? 'Sent for authorization';
            $who = $t['forCode'] !== '' ? ($t['forName'] ?: $t['forCode'])
                 : ($groups[$t['taskId']]['label'] ?? ($groups[$cfg['task']]['label'] ?? ''));
            $history[] = ['what' => $what, 'who' => $t['taskId'] === MR_OD_POST_REMARKS_TASK ? 'You' : $who,
                          'on' => $t['since'], 'remarks' => '', 'open' => $t['open'], 'days' => $t['age']];
            if (!$t['open'] && $t['authOn'] !== '') {
                $remarks = in_array($t['remarks'], MR_SYSTEM_REMARKS, true) ? '' : $t['remarks'];
                $history[] = ['what' => $t['taskId'] === MR_OD_POST_REMARKS_TASK ? 'Remarks submitted'
                                      : ($t['taskId'] === MR_OD_REVIEW_TASK ? 'Remarks read' : 'Acted on'),
                              'who' => $t['authName'] ?: $t['authBy'], 'on' => $t['authOn'], 'remarks' => $remarks];
            }
        }

        $out[] = [
            'key'         => $key,
            'module'      => $mod,
            'moduleName'  => $cfg['name'],
            'route'       => $cfg['route'],
            'id'          => $q['id'],
            'title'       => $q['title'],
            'detail'      => $q['detail'],
            'purpose'     => $q['purpose'],
            'eventYmd'    => $q['eventYmd'],
            'reqOn'       => $q['reqOn'],
            'reqYmd'      => $q['reqYmd'],
            'status'      => $q['status'],
            'stage'       => $stage,
            'statusLabel' => $label,
            'pendingWith' => $pendingWith,
            'decision'    => $decision,
            'action'      => $action,
            'note'        => $note,
            'history'     => $history,
        ];
    }

    // Needs your action, then pending (oldest first), then the rest (newest first).
    $rank = ['ACTION' => 0, 'PENDING' => 1];
    usort($out, function ($a, $b) use ($rank) {
        $ra = $rank[$a['stage']] ?? 2;
        $rb = $rank[$b['stage']] ?? 2;
        if ($ra !== $rb) return $ra <=> $rb;
        if ($ra === 1) return strcmp($a['reqYmd'], $b['reqYmd']);
        return strcmp($b['reqYmd'], $a['reqYmd']) ?: ((int)$b['id'] <=> (int)$a['id']);
    });

    apiResponse(true, "Requests loaded.", [
        'requests'    => $out,
        'months'      => $months,
        'periods'     => MR_PERIODS,
        // PHP on this server runs in UTC: show India time.
        'generatedOn' => (new DateTime('now', new DateTimeZone('Asia/Kolkata')))->format('d-M-Y h:i A'),
    ]);
} catch (Throwable $e) {
    logOracleError(['message' => $e->getMessage(), 'file' => $e->getFile(), 'line' => $e->getLine()], 'myRequests.php');
    apiResponse(false, "Unable to load your requests.", null, 500);
}
