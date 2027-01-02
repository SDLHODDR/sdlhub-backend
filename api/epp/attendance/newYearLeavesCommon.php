<?php
/*
 * Admin > Attendance > New Year Leaves (old new_year_leaves.php and
 * monthly_process_sv.php?newLve): opens a year's leave balances (1-Jan .. 31-Dec) for a
 * payroll group, from the previous year's balance, the company's yearly leaves and what is
 * encashed. Helpers shared by getNewYearLeaves.php and processNewYearLeaves.php.
 *
 * Per leave code (company leaves with EARN_NEW = 'Y'), as the old page worked it out:
 *   accumulate   = previous balance + new leaves (accumulating leave) or new leaves
 *   max encash   = accumulate - min encash balance (encashable leave), not below 0
 *   available    = accumulate - encash day, capped at the accumulation limit (if any);
 *                  what is over the limit lapses.
 */

require_once __DIR__ . "/attendanceCommon.php";

/** Years of the accounting periods, newest first: [{value, label}]. */
function eppNyYears(): array
{
    return array_map(fn($r) => ['value' => (string)$r['YR'], 'label' => (string)$r['YR']], multiRec(
        "SELECT DISTINCT TO_CHAR(TO_DATE, 'YYYY') AS YR FROM BCS_ACCT_PERIOD WHERE TO_DATE IS NOT NULL ORDER BY 1 DESC"
    ) ?: []);
}

/** Payroll groups of the active employees paid at the site: [{value, label}]. */
function eppNyGroups(string $site): array
{
    if ($site === '') {
        return [];
    }
    return eppItemOpts(multiRec(
        "SELECT DISTINCT E.PROC_GROUP AS V, P.PGRP_DESC AS D
           FROM BCS_EMPLOYEE E JOIN BCS_PAYROLL_GROUPS P ON P.PGRP_CODE = E.PROC_GROUP
          WHERE E.PAY_SITE = :p_site AND E.STATUS = 'A'
          ORDER BY 1",
        [':p_site' => $site]
    ));
}

/** Departments of the site's active employees in the payroll group: [{value, label}]. */
function eppNyDepts(string $site, string $group): array
{
    if ($site === '' || $group === '') {
        return [];
    }
    return eppItemOpts(multiRec(
        "SELECT D.DEPT_CODE AS V, D.DEPT_DESC AS D FROM HRMSLIVE.HR_DEPARTMENT D
          WHERE D.DEPT_CODE IN (SELECT E.DEPT_CODE FROM BCS_EMPLOYEE E
                                 WHERE E.PAY_SITE = :p_site AND E.PROC_GROUP = :p_grp AND E.STATUS = 'A')
          ORDER BY 1",
        [':p_site' => $site, ':p_grp' => $group]
    ));
}

/** Number from text: '' / null -> 0. */
function eppNyNum($v): float
{
    return is_numeric($v) ? (float)$v : 0.0;
}

/** One decimal, as text ("12.5", "0"). */
function eppNyText(float $v): string
{
    $t = rtrim(rtrim(number_format(round($v, 1), 1, '.', ''), '0'), '.');
    return $t === '-0' ? '0' : $t;
}

/**
 * The year's figures of a leave: $lv = {accumulate, encashable, maxAccum, minEncash}.
 * Returns {accum, maxEnc, avail, laps}.
 */
function eppNyCalc(array $lv, float $prev, float $new, float $enc): array
{
    $accum = $lv['accumulate'] === 'Y' ? $prev + $new : $new;
    $maxEnc = ($lv['encashable'] === 'Y' && $accum - $lv['minEncash'] > 0) ? $accum - $lv['minEncash'] : 0.0;
    $left = $accum - $enc;
    $cap = $lv['maxAccum'];
    if ($cap > 0 && $left > $cap) {
        return ['accum' => $accum, 'maxEnc' => $maxEnc, 'avail' => $cap, 'laps' => $left - $cap];
    }
    return ['accum' => $accum, 'maxEnc' => $maxEnc, 'avail' => $left, 'laps' => 0.0];
}

/**
 * The page's rows for a site, group and year:
 * {leaves: [{code, maxDays, accumulate, encashable, maxAccum, minEncash}],
 *  employees: [{code, name, dept, doj, lastYearDays, done,
 *               rows: [{code, prev, newLeaves, accum, minEncash, maxEnc, laps, avail, encashable, done}]}]}
 * A row is done when the employee already has a balance of that leave for the year (only its
 * available days are shown); the employee is done when every row is.
 * Changed from the old page: it took any balance of the year (e.g. an April - March PLC
 * balance) as done for all leaves, though its Process went leave by leave.
 */
function eppNyData(string $site, string $group, int $year, string $dept = ''): array
{
    $start = sprintf('%04d-01-01', $year);
    $end = sprintf('%04d-12-31', $year);
    $prevEnd = sprintf('%04d-12-31', $year - 1);
    $prevStart = sprintf('%04d-01-01', $year - 1);

    $leaves = [];
    foreach (multiRec(
        "SELECT LV.LVE_CODE, LV.MAX_DAYS, LV.ENCASHABLE, LV.ACCUMULATE, LV.ACCUMULATE_MONTHS, LV.MIN_ENCHBAL
           FROM BCS_SITE S JOIN BCS_FINENT_LEAVES LV ON LV.FIN_ENTITY = S.FIN_ENTITY
          WHERE S.SITE_CODE = :p_site AND LV.EARN_NEW = 'Y'
          ORDER BY LV.LVE_CODE",
        [':p_site' => $site]
    ) ?: [] as $r) {
        $code = trim((string)$r['LVE_CODE']);
        $leaves[$code] = [
            'code' => $code,
            'maxDays' => eppNyNum($r['MAX_DAYS']),
            'accumulate' => trim((string)$r['ACCUMULATE']) === 'Y' ? 'Y' : 'N',
            'encashable' => trim((string)$r['ENCASHABLE']) === 'Y' ? 'Y' : 'N',
            'maxAccum' => eppNyNum($r['ACCUMULATE_MONTHS']),
            'minEncash' => eppNyNum($r['MIN_ENCHBAL']),
        ];
    }

    // Department: optional ('' = all of the group)
    $grp = [':p_site' => $site, ':p_grp' => $group] + ($dept !== '' ? [':p_dept' => $dept] : []);
    $deptSql = $dept !== '' ? " AND DEPT_CODE = :p_dept" : "";
    $emps = multiRec(
        "SELECT E.EMP_CODE, TRIM(REGEXP_REPLACE(E.EMP_FNAME || ' ' || E.EMP_MNAME || ' ' || E.EMP_LNAME, ' +', ' ')) AS NM,
                E.DEPT_CODE, TO_CHAR(E.DATE_JOIN, 'YYYY-MM-DD') AS DOJ
           FROM BCS_EMPLOYEE E
          WHERE E.STATUS = 'A' AND E.PAY_SITE = :p_site AND E.PROC_GROUP = :p_grp{$deptSql}
          ORDER BY E.DEPT_CODE, E.EMP_CODE",
        $grp
    ) ?: [];
    if (!$emps || !$leaves) {
        return ['leaves' => array_values($leaves), 'employees' => []];
    }

    $sub = "SELECT EMP_CODE FROM BCS_EMPLOYEE WHERE STATUS = 'A' AND PAY_SITE = :p_site AND PROC_GROUP = :p_grp{$deptSql}";
    $prev = [];
    foreach (multiRec(
        "SELECT EMP_CODE, LVE_CODE, BAL_DAYS FROM BCS_LEAVE_BALANCE
          WHERE EMP_CODE IN ({$sub}) AND TO_DATE(:p_dt, 'YYYY-MM-DD') BETWEEN EFF_DATE AND UPTO_DATE",
        $grp + [':p_dt' => $prevEnd]
    ) ?: [] as $r) {
        $prev[trim((string)$r['EMP_CODE'])][trim((string)$r['LVE_CODE'])] = $r['BAL_DAYS'];
    }
    $curr = [];
    foreach (multiRec(
        "SELECT EMP_CODE, LVE_CODE, AVAIL_DAYS FROM BCS_LEAVE_BALANCE
          WHERE EMP_CODE IN ({$sub})
            AND (TO_DATE(:p_st, 'YYYY-MM-DD') BETWEEN EFF_DATE AND UPTO_DATE OR TO_DATE(:p_en, 'YYYY-MM-DD') BETWEEN EFF_DATE AND UPTO_DATE)",
        $grp + [':p_st' => $start, ':p_en' => $end]
    ) ?: [] as $r) {
        $curr[trim((string)$r['EMP_CODE'])][trim((string)$r['LVE_CODE'])] = $r['AVAIL_DAYS'];
    }
    $attd = [];
    foreach (multiRec(
        "SELECT EMP_CODE, SUM(WORK_DAYS) AS TOT FROM BCS_ATTD_REG
          WHERE EMP_CODE IN ({$sub}) AND ATTD_DATE BETWEEN TO_DATE(:p_fr, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD')
          GROUP BY EMP_CODE",
        $grp + [':p_fr' => $prevStart, ':p_to' => $prevEnd]
    ) ?: [] as $r) {
        $attd[trim((string)$r['EMP_CODE'])] = $r['TOT'];
    }

    // Monthly basic (MBAS) at the end of last month, as the old page (and the encashment on Process)
    $basic = [];
    foreach (multiRec(
        "SELECT EMP_CODE, MAX(AMOUNT) AS AMT FROM BCS_EMPLOYEE_AD
          WHERE EMP_CODE IN ({$sub}) AND AD_CODE = 'MBAS'
            AND TRUNC(LAST_DAY(ADD_MONTHS(SYSDATE, -1))) BETWEEN EFF_DATE AND EXP_DATE
          GROUP BY EMP_CODE",
        $grp
    ) ?: [] as $r) {
        $basic[trim((string)$r['EMP_CODE'])] = $r['AMT'];
    }

    $out = [];
    foreach ($emps as $e) {
        $code = trim((string)$e['EMP_CODE']);
        $rows = [];
        foreach ($leaves as $lc => $lv) {
            $done = isset($curr[$code][$lc]);
            $p = $prev[$code][$lc] ?? null;
            $c = eppNyCalc($lv, eppNyNum($p), $lv['maxDays'], 0.0);
            $rows[] = [
                'code' => $lc,
                'prev' => $p === null ? '' : eppNyText(eppNyNum($p)),
                'newLeaves' => $done ? '' : eppNyText($lv['maxDays']),
                'accum' => $done ? '' : eppNyText($c['accum']),
                'minEncash' => $done ? '' : eppNyText($lv['minEncash']),
                'maxEnc' => $done ? '' : eppNyText($c['maxEnc']),
                'laps' => $done || $c['laps'] <= 0 ? '' : eppNyText($c['laps']),
                'avail' => $done ? eppNyText(eppNyNum($curr[$code][$lc])) : eppNyText($c['avail']),
                'encashable' => $lv['encashable'] === 'Y',
                'done' => $done,
            ];
        }
        $out[] = [
            'code' => $code,
            'name' => trim((string)$e['NM']),
            'dept' => trim((string)($e['DEPT_CODE'] ?? '')),
            'doj' => (string)($e['DOJ'] ?? ''),
            'lastYearDays' => isset($attd[$code]) ? eppNyText(eppNyNum($attd[$code])) : '',
            'basic' => isset($basic[$code]) ? eppNyText(eppNyNum($basic[$code])) : '',
            'done' => !in_array(false, array_column($rows, 'done'), true),
            'rows' => $rows,
        ];
    }
    return ['leaves' => array_values($leaves), 'employees' => $out];
}

/** Checks site / group / year; returns [site, group, year, dept] (dept '' = all) or answers 400. */
function eppNyFilters(string $empCode, array $in): array
{
    $site = trim((string)($in['site'] ?? ''));
    $group = trim((string)($in['group'] ?? ''));
    $year = trim((string)($in['year'] ?? ''));
    $errors = [];
    if (!preg_match('/^\d{4}$/', $year) || !in_array($year, array_column(eppNyYears(), 'value'), true)) {
        $errors['year'] = "Please select the year.";
    }
    if ($site === '') {
        $errors['site'] = "Please select the site.";
    } elseif (!eppAttHasSite($empCode, $site)) {
        $errors['site'] = "Please select one of your sites.";
    }
    if ($group === '') {
        $errors['group'] = "Please select the process group.";
    }
    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }
    $dept = trim((string)($in['dept'] ?? ''));
    if ($dept !== '' && !preg_match('/^[A-Za-z0-9]{1,10}$/', $dept)) {
        apiResponse(false, "Please select the department.", null, 400, ['dept' => "Please select the department."]);
    }
    return [$site, $group, (int)$year, $dept];
}
