<?php
/*
 * Monthly Attendance Summary of the manager's team (dashboard card "teamattd"),
 * as in the old ePortal dashboard.php.
 *
 * Team = active employees whose org / location sits under the logged-in
 * employee's org / location in HR_ORG_LOC_PARENT.
 *
 * Request:  GET ?month=YYYY-MM   (previous, current or next month; default current)
 * Response: { month, label, days: [{day, dow}], canPrev, canNext,
 *             employees: [{code, name, status: {"1": "P", ...}}] }
 * Status per day: P present, H holiday, WO weekly off, a leave code (CL, PL ...), "" nothing.
 */

require_once __DIR__ . "/../../config/session.php";
require_once __DIR__ . "/../../cors.php";
require_once __DIR__ . "/../../config/db.php";

$sql___func___con = db_eportal();

require_once __DIR__ . "/../../config/functions.php";
require_once __DIR__ . "/../../config/utils.php";

header("Content-Type: application/json");

try {
    $empCode = $_SESSION['emp_code'] ?? null;
    if (!$empCode) {
        apiResponse(false, "Unauthorized Access", null, 401);
    }
    session_write_close();

    /* ---------- access: the "teamattd" dashboard card ---------- */

    $access = singRec("
        SELECT COUNT(*) AS N
          FROM EPT_EMP_PROFILE EEP
          JOIN EPT_PROFILE_DASH EPD ON EPD.PROFILE_ID = EEP.PROFILE_ID
          JOIN EPT_DASH_MASTER EDM ON EDM.ID = EPD.DASH_ID
         WHERE EEP.EMP_CODE = :EMP_CODE
           AND EDM.DASH_GRP = 'teamattd'
           AND EDM.STATUS = 'A'
    ", [':EMP_CODE' => $empCode]);

    if ((int)($access['N'] ?? 0) === 0) {
        apiResponse(false, "You do not have access to the team attendance summary.", null, 403);
    }

    /* ---------- month: previous, current or next (as the old page) ---------- */

    $tz = new DateTimeZone('Asia/Kolkata');
    $current = new DateTime('first day of this month', $tz);
    $min = (clone $current)->modify('-1 month')->format('Y-m');
    $max = (clone $current)->modify('+1 month')->format('Y-m');

    $month = (string)($_GET['month'] ?? $current->format('Y-m'));
    if (!preg_match('/^\d{4}-\d{2}$/', $month) || $month < $min || $month > $max) {
        $month = $current->format('Y-m');
    }

    $first = DateTime::createFromFormat('!Y-m-d', $month . '-01', $tz);
    $daysInMonth = (int)$first->format('t');
    $firstDay = $first->format('Y-m-d');
    $lastDay = $first->format('Y-m-') . $daysInMonth;

    $days = [];
    for ($d = 1; $d <= $daysInMonth; $d++) {
        $days[] = [
            'day' => $d,
            'dow' => strtoupper(DateTime::createFromFormat('!Y-m-d', sprintf('%s-%02d', $month, $d), $tz)->format('D')),
        ];
    }

    $base = [
        'month'   => $month,
        'label'   => $first->format('F Y'),
        'days'    => $days,
        'today'   => (new DateTime('now', $tz))->format('Y-m-d'),
        'canPrev' => $month > $min,
        'canNext' => $month < $max,
    ];

    /* ---------- the team ---------- */

    $team = multiRec("
        SELECT DISTINCT HO.EMP_CODE,
               NVL(GET_EMP_NAME(HO.EMP_CODE), TRIM(HO.FNAME || ' ' || HO.LNAME)) AS NAME
          FROM EPT_HR_EMP_OFFICE_DET ME
          JOIN HRMSLIVE.HR_ORG_LOC_PARENT P
            ON P.PARENT_ORGID = ME.ORG_ID
           AND P.PARENT_LOCID = ME.ORG_LOC_ID
           AND SYSDATE BETWEEN P.EFFEC_FROM AND NVL(P.EFFEC_TO, DATE '3000-01-01')
          JOIN EPT_HR_EMP_OFFICE_DET HD
            ON HD.ORG_ID = P.ORG_ID
           AND HD.ORG_LOC_ID = P.ORG_LOC_ID
           AND SYSDATE BETWEEN HD.EFFEC_FROM AND NVL(HD.EFFEC_TO, DATE '3000-01-01')
          JOIN EPT_HR_EMPLOYEE_INFO HO
            ON HO.EMP_CODE = HD.EMP_CODE
           AND HO.STATUS = 'A'
          JOIN EPT_BCS_EMPLOYEE BE
            ON BE.EMP_CODE = HO.EMP_CODE
           AND BE.STATUS = 'A'
         WHERE ME.EMP_CODE = :EMP_CODE
           AND SYSDATE BETWEEN ME.EFFEC_FROM AND NVL(ME.EFFEC_TO, DATE '3000-01-01')
           AND HO.EMP_CODE <> :EMP_CODE
         ORDER BY 2
    ", [':EMP_CODE' => $empCode]);

    if (!$team) {
        apiResponse(true, "No team members found.", $base + ['employees' => []]);
    }

    /* ---------- day-wise status ---------- */

    $binds = [':MONTH_START' => $firstDay, ':MONTH_END' => $lastDay];
    $codeBinds = [];
    foreach (array_values($team) as $i => $t) {
        $codeBinds[] = ":E{$i}";
        $binds[":E{$i}"] = $t['EMP_CODE'];
    }
    $codesIn = implode(',', $codeBinds);

    $rows = multiRec("
        WITH month_dates AS (
            SELECT TO_DATE(:MONTH_START, 'YYYY-MM-DD') + LEVEL - 1 AS DT
              FROM DUAL
           CONNECT BY LEVEL <= TO_DATE(:MONTH_END, 'YYYY-MM-DD') - TO_DATE(:MONTH_START, 'YYYY-MM-DD') + 1
        ),
        emps AS (
            SELECT EMP_CODE, HOL_TBLNO FROM EPT_BCS_EMPLOYEE WHERE EMP_CODE IN ($codesIn)
        ),
        attd AS (
            SELECT DISTINCT EMP_CODE, TRUNC(ATTD_DATE) AS DT
              FROM EPT_BCS_ATTD_REG
             WHERE ATTD_DATE BETWEEN TO_DATE(:MONTH_START, 'YYYY-MM-DD') AND TO_DATE(:MONTH_END, 'YYYY-MM-DD')
               AND EMP_CODE IN ($codesIn)
        ),
        hol AS (
            SELECT HOL_GRP, TRUNC(HOL_DATE) AS DT, MIN(HOL_TYPE) AS HOL_TYPE
              FROM EPT_BCS_HOLIDAYS
             WHERE HOL_DATE BETWEEN TO_DATE(:MONTH_START, 'YYYY-MM-DD') AND TO_DATE(:MONTH_END, 'YYYY-MM-DD')
               AND HOL_TYPE <> 'O'
             GROUP BY HOL_GRP, TRUNC(HOL_DATE)
        ),
        lve AS (
            SELECT EMP_CODE, TRUNC(LVE_DATE_FR) AS FR, TRUNC(NVL(LVE_DATE_TO, LVE_DATE_FR)) AS TO_DT, LVE_CODE
              FROM EPT_BCS_EMP_LEAVES
             WHERE LVE_DATE_FR <= TO_DATE(:MONTH_END, 'YYYY-MM-DD')
               AND NVL(LVE_DATE_TO, LVE_DATE_FR) >= TO_DATE(:MONTH_START, 'YYYY-MM-DD')
               AND EMP_CODE IN ($codesIn)
        )
        SELECT E.EMP_CODE,
               TO_CHAR(D.DT, 'DD') AS DAY_NO,
               -- Present wins; then a holiday; a weekly off inside a leave's dates counts as that leave.
               CASE
                 WHEN A.DT IS NOT NULL THEN 'P'
                 WHEN H.DT IS NOT NULL AND H.HOL_TYPE <> 'W' THEN 'H'
                 ELSE NVL((SELECT MAX(L.LVE_CODE) FROM lve L
                            WHERE L.EMP_CODE = E.EMP_CODE AND D.DT BETWEEN L.FR AND L.TO_DT),
                          CASE WHEN H.DT IS NOT NULL THEN 'WO' END)
               END AS STATUS
          FROM emps E
         CROSS JOIN month_dates D
          LEFT JOIN attd A ON A.EMP_CODE = E.EMP_CODE AND A.DT = D.DT
          LEFT JOIN hol H ON H.HOL_GRP = E.HOL_TBLNO AND H.DT = D.DT
    ", $binds);

    $statusByEmp = [];
    foreach ($rows as $r) {
        $status = trim((string)($r['STATUS'] ?? ''));
        if ($status !== '') {
            $statusByEmp[$r['EMP_CODE']][(string)(int)$r['DAY_NO']] = $status;
        }
    }

    // Sandwich rule: weekly offs between two days of the same leave (e.g. PL on Friday and
    // PL on Monday, applied separately) are counted as that leave, not as weekly offs.
    foreach ($statusByEmp as $code => $days) {
        $d = 1;
        while ($d <= $daysInMonth) {
            if (($days[(string)$d] ?? '') !== 'WO') { $d++; continue; }
            $start = $d;
            while ($d <= $daysInMonth && ($days[(string)$d] ?? '') === 'WO') $d++;
            $before = $days[(string)($start - 1)] ?? '';
            $after  = $days[(string)$d] ?? '';
            if ($before !== '' && $before === $after && !in_array($before, ['P', 'H', 'WO', 'A'], true)) {
                for ($x = $start; $x < $d; $x++) $days[(string)$x] = $before;
            }
        }
        $statusByEmp[$code] = $days;
    }

    $employees = array_map(fn($t) => [
        'code'   => $t['EMP_CODE'],
        'name'   => ucwords(strtolower(trim((string)$t['NAME']))),
        'status' => (object)($statusByEmp[$t['EMP_CODE']] ?? []),
    ], $team);

    apiResponse(true, "Team attendance loaded.", $base + ['employees' => $employees]);
} catch (Throwable $e) {
    if (function_exists('logOracleError')) {
        logOracleError(['message' => $e->getMessage(), 'file' => $e->getFile(), 'line' => $e->getLine()], 'teamAttendance.php');
    }
    apiResponse(false, "Unable to load the team attendance.", null, 500);
}
