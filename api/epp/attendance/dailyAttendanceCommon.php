<?php
/*
 * Admin > Attendance > Daily Attendance (old emp_attendance_day.php).
 * One day's attendance of a site's payroll group, by department: in / out time, work hours,
 * on-desk / off-desk / terrace time, and the day's status worked out as the old page did:
 *
 *   A absent (default) | holiday type (H, W ...) | P present | L leave (authorized)
 *   N leave approved | T tour regularized | R regularized | O / TO outdoor duty
 *
 * The user may change a group's attendance only when the group is in BCS_USER_ATTD_ACCESS
 * for the user (the old page hid the actions otherwise): "Attendance" (in / out / shift) and
 * Delete (the whole day: attendance, regularization, tour, and leave, giving the leave back).
 */

require_once __DIR__ . "/attendanceCommon.php";

/** Employees of the group listed for the day (binds :p_grp, :p_site, :p_dt). */
const EPP_DA_EMPS = "SELECT E.EMP_CODE FROM BCS_EMPLOYEE E
     WHERE E.PROC_GROUP = :p_grp AND E.WORK_SITE = :p_site
       AND (E.STATUS = 'A' OR TO_DATE(:p_dt, 'YYYY-MM-DD') <= E.RELIEVE_DATE)
       AND NVL(E.DATE_JOIN, TRUNC(SYSDATE)) <= TO_DATE(:p_dt, 'YYYY-MM-DD')";

/** Row colours by status, as the old page. */
const EPP_DA_COLORS = [
    'A' => '#ffd1d5', 'T' => '#78E8BB', 'L' => '#c6dfff', 'W' => '#BFBFBF', 'H' => '#BFBFBF', 'R' => '#FFDB99',
    'N' => '#80BA9D', 'I' => '#FFFF99', 'O' => '#E2E297', 'TO' => '#66B3B3',
];

/** Payroll groups the user may change attendance of. */
function eppDaAccessGroups(string $empCode): array
{
    return array_map(fn($r) => trim((string)$r['PGRP_CODE']), multiRec(
        "SELECT DISTINCT PGRP_CODE FROM BCS_USER_ATTD_ACCESS WHERE TRIM(EMP_CODE) = :p_emp",
        [':p_emp' => $empCode]
    ) ?: []);
}

/** Groups of a site's employees on the day: [{value, label, access}]. */
function eppDaGroups(string $empCode, string $site, string $date): array
{
    if ($site === '' || $date === '') {
        return [];
    }
    $access = array_flip(eppDaAccessGroups($empCode));
    return array_map(fn($o) => $o + ['access' => isset($access[$o['value']])], eppItemOpts(multiRec(
        "SELECT DISTINCT E.PROC_GROUP AS V, P.PGRP_DESC AS D
           FROM BCS_EMPLOYEE E JOIN BCS_PAYROLL_GROUPS P ON P.PGRP_CODE = E.PROC_GROUP
          WHERE E.WORK_SITE = :p_site AND (E.STATUS = 'A' OR TO_DATE(:p_dt, 'YYYY-MM-DD') <= LAST_DAY(E.RELIEVE_DATE))
          ORDER BY 1",
        [':p_site' => $site, ':p_dt' => $date]
    )));
}

/** Shifts: [{value, label}]. */
function eppDaShifts(): array
{
    return array_map(fn($r) => ['value' => trim((string)$r['SHFT_CODE']), 'label' => trim((string)$r['SHFT_LABEL'])],
        multiRec("SELECT SHFT_CODE, SHFT_LABEL FROM BCS_ATTD_SHIFT ORDER BY FIN_ENTITY, SHFT_LABEL") ?: []);
}

/** Seconds -> "HH:MM" (as TO_CHAR(TO_DATE(n, 'SSSSS'), 'HH24:MI')); '' when none or out of a day. */
function eppDaHm($sec): string
{
    if ($sec === null || $sec === '' || !is_numeric($sec)) {
        return '';
    }
    $s = (int)floor((float)$sec);
    if ($s < 0 || $s >= 86400) {
        return '';
    }
    return sprintf('%02d:%02d', intdiv($s, 3600), intdiv($s % 3600, 60));
}

/** Seconds as "HH:MM"; [offDesk, terrace, total minutes] from the desk functions (as the old pages). */
function eppDaDesk(array $d): array
{
    $ot = (float)($d['OT_S'] ?? 0);
    $offS = isset($d['OFF_S']) && $d['OFF_S'] !== null && $d['OFF_S'] !== '' ? (float)$d['OFF_S'] - $ot : null;
    $terS = isset($d['TER_S']) && $d['TER_S'] !== null && $d['TER_S'] !== '' ? (float)$d['TER_S'] + $ot : null;
    $offHm = eppDaHm($offS);
    $terHm = eppDaHm($terS);
    $min = 0;
    foreach ([$offHm, $terHm] as $hm) {
        if ($hm !== '') {
            [$hh, $mm] = explode(':', $hm);
            $min += (int)$hh * 60 + (int)$mm;
        }
    }
    return [$offHm, $terHm, $min];
}

/** Every ISO date from $fr to $to. */
function eppDaDates(string $fr, string $to): array
{
    $out = [];
    for ($t = strtotime($fr); $t <= strtotime($to); $t = strtotime('+1 day', $t)) {
        $out[] = date('Y-m-d', $t);
    }
    return $out;
}

/**
 * The day status of employee-days, as the old attendance pages worked it out.
 * $pairs: [[emp, isoDate], ...]. $monthMode: Employee Attendance's way of counting the
 * day (it starts from the attendance's work days). Returns {"emp|date": row}, row =
 * {shift, inTime, outTime, workHour, onDesk, offDesk, terrace, offDeskLong, status, color,
 *  days, desc, marks: {attd, regl, leave, tour}}.
 */
function eppDaCompute(array $pairs, bool $monthMode = false): array
{
    if (!$pairs) {
        return [];
    }
    $emps = array_values(array_unique(array_column($pairs, 0)));
    $dates = array_column($pairs, 1);
    $b = [':p_fr' => min($dates), ':p_to' => max($dates)];
    $in = [];
    foreach ($emps as $i => $e) {
        $b[":p_e{$i}"] = $e;
        $in[] = ":p_e{$i}";
    }
    $in = 'IN (' . implode(', ', $in) . ')';
    $fr = "TO_DATE(:p_fr, 'YYYY-MM-DD')";
    $to = "TO_DATE(:p_to, 'YYYY-MM-DD')";
    $key = fn($r, $dateCol = 'DT') => trim((string)$r['EMP_CODE']) . '|' . $r[$dateCol];

    // One row per employee-day (the first, as the old singRec).
    $byDay = function (string $sql) use ($b, $key): array {
        $out = [];
        foreach (multiRec($sql, $b) ?: [] as $r) {
            $k = $key($r);
            if (!isset($out[$k])) {
                $out[$k] = $r;
            }
        }
        return $out;
    };
    // Ranges (FR..TO) spread on their days, first row per employee-day.
    $byRange = function (string $sql) use ($b, $key, $pairs): array {
        $want = [];
        foreach ($pairs as [$e, $d]) {
            $want["{$e}|{$d}"] = true;
        }
        $out = [];
        foreach (multiRec($sql, $b) ?: [] as $r) {
            foreach (eppDaDates(max($r['FR'], $b[':p_fr']), min($r['TOD'], $b[':p_to'])) as $d) {
                $k = trim((string)$r['EMP_CODE']) . "|{$d}";
                if (isset($want[$k]) && !isset($out[$k])) {
                    $out[$k] = $r;
                }
            }
        }
        return $out;
    };

    $att = $byDay(
        "SELECT EMP_CODE, TO_CHAR(ATTD_DATE, 'YYYY-MM-DD') AS DT, STATUS, SHIFT, NVL(WORK_DAYS, 0) AS WORK_DAYS, WORK_HOUR,
                TO_CHAR(IN_TIME, 'HH24:MI:SS') AS IN_TIME, TO_CHAR(OUT_TIME, 'HH24:MI:SS') AS OUT_TIME
           FROM BCS_ATTD_REG WHERE ATTD_DATE BETWEEN {$fr} AND {$to} AND EMP_CODE {$in}"
    );
    $hol = $byDay(
        "SELECT EMP.EMP_CODE, TO_CHAR(HOL.HOL_DATE, 'YYYY-MM-DD') AS DT, HOL.HOL_TYPE, HOL.DESCR
           FROM BCS_HOLIDAYS HOL JOIN BCS_EMPLOYEE EMP ON HOL.HOL_GRP = EMP.HOL_TBLNO
          WHERE HOL.STATUS = 'A' AND HOL.HOL_TYPE <> 'O' AND HOL.HOL_DATE BETWEEN {$fr} AND {$to} AND EMP.EMP_CODE {$in}"
    );
    $lve = $byRange(
        "SELECT EMP_CODE, LVE_CODE, NO_DAYS, STATUS, TO_CHAR(LVE_DATE_FR, 'YYYY-MM-DD') AS FR, TO_CHAR(LVE_DATE_TO, 'YYYY-MM-DD') AS TOD
           FROM BCS_EMP_LEAVES
          WHERE STATUS <> 'X' AND LVE_DATE_FR <= {$to} AND LVE_DATE_TO >= {$fr} AND EMP_CODE {$in} ORDER BY ID"
    );
    $tmp = $byRange(
        "SELECT EMP_CODE, TRIM(LVE_CODE) AS LVE_CODE, STATUS, TO_CHAR(LVE_DATE_FR, 'YYYY-MM-DD') AS FR, TO_CHAR(LVE_DATE_TO, 'YYYY-MM-DD') AS TOD
           FROM BCS_EMP_LEAVES_TEMP
          WHERE NVL(STATUS, 'T') <> 'A' AND LVE_DATE_FR <= {$to} AND LVE_DATE_TO >= {$fr} AND EMP_CODE {$in} ORDER BY ID DESC"
    );
    $tour = $byRange(
        "SELECT EMP_CODE, ID, TO_CHAR(FROM_DATE, 'YYYY-MM-DD') AS FR, TO_CHAR(TO_DATE, 'YYYY-MM-DD') AS TOD
           FROM BCS_ATTD_REGULARIZE_TOUR WHERE FROM_DATE <= {$to} AND TO_DATE >= {$fr} AND EMP_CODE {$in} ORDER BY ID"
    );
    $regl = $byDay(
        "SELECT R.EMP_CODE, TO_CHAR(R.ATTD_DATE, 'YYYY-MM-DD') AS DT, R.ID,
                (SELECT MAX(T.REG_DESC) FROM BCS_ATTD_REG_TYPE T WHERE T.REG_CODE = R.REG_TYPE) AS REG_DESC
           FROM BCS_ATTD_REGULARIZE R WHERE R.ATTD_DATE BETWEEN {$fr} AND {$to} AND R.EMP_CODE {$in} ORDER BY R.ID"
    );
    $gpass = $byDay(
        "SELECT EMP_CODE, TO_CHAR(GPASS_DATE, 'YYYY-MM-DD') AS DT, ID, STATUS,
                DECODE(OUT_TYPE, 'FW', 'Field Work', 'OI', 'In Out', 'FO', 'First Half', 'SO', 'Second Half', 'OD', 'Full Day', 'TO', 'Tour') AS OUT_TYPE
           FROM EPORTAL.EPT_EMPLOYEE_GPASS
          WHERE GPASS_DATE BETWEEN {$fr} AND {$to} AND STATUS IN ('T', 'A') AND EMP_CODE {$in} ORDER BY ID"
    );

    // Desk times: one row per employee-day asked.
    $db = [];
    $dual = [];
    foreach (array_values($pairs) as $i => [$e, $d]) {
        $db[":q_e{$i}"] = $e;
        $db[":q_d{$i}"] = $d;
        $dual[] = "SELECT :q_e{$i} AS EMP_CODE, TO_DATE(:q_d{$i}, 'YYYY-MM-DD') AS DTV FROM DUAL";
    }
    $desk = [];
    foreach (array_chunk($dual, 200, true) as $chunk) {
        $cb = [];
        foreach (array_keys($chunk) as $i) {
            $cb[":q_e{$i}"] = $db[":q_e{$i}"];
            $cb[":q_d{$i}"] = $db[":q_d{$i}"];
        }
        foreach (multiRec(
            "SELECT P.EMP_CODE, TO_CHAR(P.DTV, 'YYYY-MM-DD') AS DT,
                    (SELECT SUM(D.TIME_DIFF_SEC) FROM BCS_ATTD_DAILY D
                      WHERE D.MACHINE_NO IN (5, 6, 11) AND D.ASON_DATE = P.DTV AND D.EMP_CODE = P.EMP_CODE) AS ON_S,
                    GET_OFFDESK_TIME(P.EMP_CODE, P.DTV) AS OFF_S,
                    GET_TERRACE_TIME(P.EMP_CODE, P.DTV) AS TER_S,
                    GET_OFFDESKTERRACE_TIME(P.EMP_CODE, P.DTV) AS OT_S
               FROM (" . implode(' UNION ALL ', $chunk) . ") P",
            $cb
        ) ?: [] as $r) {
            $desk[$key($r)] = $r;
        }
    }
    $gpassText = ['T' => 'Requested', 'A' => 'Confirmed', 'X' => 'Canceled'];

    $out = [];
    foreach ($pairs as [$code, $date]) {
        $k = "{$code}|{$date}";
        $a = $att[$k] ?? null;
        $h = $hol[$k] ?? null;
        $l = $lve[$k] ?? null;
        $status = 'A';
        $desc = '';
        $days = $monthMode ? ($a ? (float)$a['WORK_DAYS'] : 0.0) : null;
        $marks = ['attd' => false, 'regl' => false, 'leave' => false, 'tour' => false];

        if ($h && trim((string)$h['HOL_TYPE']) !== '') {
            $status = trim((string)$h['HOL_TYPE']);
            $desc = ucwords(strtolower(trim((string)$h['DESCR'])));
        }
        if ($a && (trim((string)$a['STATUS']) === 'P' || (string)$a['IN_TIME'] !== '')) {
            $status = 'P';
            $wd = (float)$a['WORK_DAYS'];
            $desc .= $wd == 1 ? ' Present' : ($wd == 0.5 ? ' Half Day Present' : ' ');
            $days = $wd;
            $marks['attd'] = (string)$a['IN_TIME'] !== '';
        }
        $lStatus = $l ? trim((string)$l['STATUS']) : '';
        $lDays = $l ? (float)$l['NO_DAYS'] : 0;
        if ($lDays > 0 && $lStatus === 'A') {
            $status = 'L';
            $desc .= ' ' . trim((string)$l['LVE_CODE']);
            if ($lDays == 1) {
                $days = 1.0;
            } elseif ($lDays == 0.5) {
                $desc .= ' Half Day';
                $days = (float)$days + 0.5;
            }
            $marks['leave'] = true;
        }
        if ($lDays > 0 && $lStatus === 'N') {
            $status = 'N';
            $desc .= ' ' . trim((string)$l['LVE_CODE']) . ' Approved';
        }
        if ((float)$days < 1 && ($lStatus === 'N' || $lStatus === '')) {
            $t = $tmp[$k] ?? null;
            if ($t && trim((string)$t['LVE_CODE']) !== '' && trim((string)$t['STATUS']) === 'T') {
                $desc = ' ' . trim((string)$t['LVE_CODE']) . ' Requested';
            }
        }
        $hasTour = isset($tour[$k]);
        if ($hasTour) {
            $status = 'T';
            $desc = 'Tour Regularized';
            $marks['tour'] = true;
        }
        $r = $regl[$k] ?? null;
        if ($r && !$hasTour) {
            $status = 'R';
            $desc = ucwords(strtolower(trim((string)$r['REG_DESC']))) . ' Regularized';
            $marks['regl'] = true;
        }
        $g = $gpass[$k] ?? null;
        if ($g && !$r) {
            // The old pages' test was always true here: a Tour pass shows TO, any other O.
            $type = trim((string)$g['OUT_TYPE']);
            $status = $type === 'Tour' ? 'TO' : 'O';
            $marks['regl'] = $type !== 'Tour';
            $desc = 'Outdoor Duty ' . ($gpassText[trim((string)$g['STATUS'])] ?? '') . ' For ' . $type;
        }

        [$offHm, $terHm, $offMin] = eppDaDesk($desk[$k] ?? []);
        $out[$k] = [
            'shift'       => trim((string)($a['SHIFT'] ?? '')),
            'inTime'      => (string)($a['IN_TIME'] ?? ''),
            'outTime'     => (string)($a['OUT_TIME'] ?? ''),
            'workHour'    => $a ? eppAttDays($a['WORK_HOUR']) : '',
            'onDesk'      => eppDaHm($desk[$k]['ON_S'] ?? null),
            'offDesk'     => $offHm,
            'terrace'     => $terHm,
            'offDeskLong' => $offMin > 40,
            'status'      => $status,
            'color'       => EPP_DA_COLORS[$status] ?? '',
            'days'        => $days === null ? '' : eppAttDays($days),
            'desc'        => trim($desc),
            'marks'       => $marks,
        ];
    }
    return $out;
}

/** The day's grid of a group: [{dept, deptName, rows: [{emp, name, workShift, ...eppDaCompute row}]}]. */
function eppDaGrid(string $site, string $date, string $grp): array
{
    $emps = multiRec(
        "SELECT E.EMP_CODE, TRIM(E.EMP_FNAME || ' ' || E.EMP_LNAME) AS NM, E.DEPT_CODE, E.WORK_SHIFT,
                (SELECT MAX(D.DEPT_DESC) FROM HRMSLIVE.HR_DEPARTMENT D WHERE D.DEPT_CODE = E.DEPT_CODE) AS DEPT_DESC
           FROM BCS_EMPLOYEE E WHERE E.EMP_CODE IN (" . EPP_DA_EMPS . ")
          ORDER BY E.DEPT_CODE, E.EMP_CODE",
        [':p_grp' => $grp, ':p_site' => $site, ':p_dt' => $date]
    ) ?: [];
    $days = eppDaCompute(array_map(fn($e) => [trim((string)$e['EMP_CODE']), $date], $emps));

    $groups = [];
    foreach ($emps as $e) {
        $code = trim((string)$e['EMP_CODE']);
        $dept = trim((string)($e['DEPT_CODE'] ?? ''));
        if (!isset($groups[$dept])) {
            $groups[$dept] = ['dept' => $dept, 'deptName' => trim((string)($e['DEPT_DESC'] ?? '')), 'rows' => []];
        }
        $groups[$dept]['rows'][] = [
            'emp' => $code, 'name' => trim((string)$e['NM']), 'workShift' => trim((string)($e['WORK_SHIFT'] ?? '')),
        ] + ($days["{$code}|{$date}"] ?? []);
    }
    return array_values($groups);
}

/**
 * An employee whose days the user may change: works at one of the user's sites, in a payroll
 * group the user has attendance access to (BCS_USER_ATTD_ACCESS; with $payroll also payroll
 * access, BCS_USER_PAYROLL_ACCESS, as Field Leave lists by it). {code, name, site, group,
 * workShift, otFlag} or stops with 403.
 */
function eppDaEditableEmployee(string $empCode, string $emp, bool $payroll = false): array
{
    $rows = multiRec(
        "SELECT E.EMP_CODE, TRIM(E.EMP_FNAME || ' ' || E.EMP_LNAME) AS NM, E.WORK_SITE, E.PROC_GROUP, E.WORK_SHIFT, E.COFF_OT_FLAG
           FROM BCS_EMPLOYEE E
          WHERE E.EMP_CODE = :p_code
            AND EXISTS (SELECT 1 FROM BCS_USER_SITE U WHERE U.SITE_CODE = E.WORK_SITE AND TRIM(U.USER_ID) = :p_emp AND NVL(U.STATUS, 'A') = 'A')
            AND (EXISTS (SELECT 1 FROM BCS_USER_ATTD_ACCESS A WHERE A.PGRP_CODE = E.PROC_GROUP AND TRIM(A.EMP_CODE) = :p_emp)"
            . ($payroll ? " OR EXISTS (SELECT 1 FROM BCS_USER_PAYROLL_ACCESS P WHERE P.PGRP_CODE = E.PROC_GROUP AND TRIM(P.EMP_CODE) = :p_emp)" : '') . ")",
        [':p_code' => $emp, ':p_emp' => $empCode]
    );
    if (empty($rows)) {
        apiResponse(false, "You can't change this employee's attendance.", null, 403);
    }
    $r = $rows[0];
    return [
        'code'      => trim((string)$r['EMP_CODE']),
        'name'      => trim((string)$r['NM']),
        'site'      => trim((string)$r['WORK_SITE']),
        'group'     => trim((string)$r['PROC_GROUP']),
        'workShift' => trim((string)($r['WORK_SHIFT'] ?? '')),
        'otFlag'    => trim((string)($r['COFF_OT_FLAG'] ?? '')),
    ];
}

/** Months of the EPP year, latest first: [{value: "202612", label: "Dec-2026", fr, to}], and the current one. */
function eppDaMonths(): array
{
    $rows = multiRec(
        "SELECT CODE, TO_CHAR(TO_DATE(CODE, 'YYYYMM'), 'Mon-YYYY') AS MON,
                TO_CHAR(FR_DATE, 'YYYY-MM-DD') AS FR, TO_CHAR(TO_DATE, 'YYYY-MM-DD') AS TOD
           FROM BCS_PERIOD WHERE ACCT_PRD = :p_yr ORDER BY CODE DESC",
        [':p_yr' => (string)($_SESSION['epp_context']['year'] ?? '')]
    ) ?: [];
    $months = array_map(fn($r) => [
        'value' => trim((string)$r['CODE']), 'label' => (string)$r['MON'],
        'fr' => $r['FR'] ?: substr($r['CODE'], 0, 4) . '-' . substr($r['CODE'], 4, 2) . '-01',
        'to' => $r['TOD'] ?: date('Y-m-t', strtotime(substr($r['CODE'], 0, 4) . '-' . substr($r['CODE'], 4, 2) . '-01')),
    ], $rows);
    $now = date('Ym');
    $current = in_array($now, array_column($months, 'value'), true) ? $now : ($months[0]['value'] ?? '');
    return [$months, $current];
}

/** A month code (YYYYMM) -> [first, last] ISO day, or null. */
function eppDaMonthRange(string $prd): ?array
{
    if (!preg_match('/^(\d{4})(\d{2})$/', $prd, $m) || (int)$m[2] < 1 || (int)$m[2] > 12) {
        return null;
    }
    $fr = "{$m[1]}-{$m[2]}-01";
    return [$fr, date('Y-m-t', strtotime($fr))];
}

/** "202612" -> "202611" / "202701". */
function eppDaShiftMonth(string $prd, int $step): string
{
    return date('Ym', strtotime(substr($prd, 0, 4) . '-' . substr($prd, 4, 2) . "-01 {$step} month"));
}
