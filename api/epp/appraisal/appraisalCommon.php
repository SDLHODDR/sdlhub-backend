<?php
/*
 * EPP > Admin > Transaction > Annual Appraisal, Assessment Form and Annual Appraisal Form
 * (old increment_projection.php, assesmnt.php / assessment_form.php and annual_appraisal.php
 * with their _sv pages).
 *
 *  Annual Appraisal       per site / payroll group the user handles: each employee's CTC and
 *                         increment of the last three years; the HOD (02218) enters the
 *                         recommended increment, its date and a remark, the MD (00152) his
 *                         figure; Save keeps it open (1), Authorize locks it (2). Saved in
 *                         BCS_ANNUAL_APPRAISAL for the current accounting year.
 *  Assessment Form        site / group / department -> employees, each with the printable
 *                         assessment form (PDF).
 *  Annual Appraisal Form  the user's direct reports: information, history of increments and
 *                         the attendance figures (read-only, as before).
 *
 * The HOD / MD are fixed employee codes in the old pages and stay so here. The old
 * punctuality figure used fixed dates (01-Apr-2021 to 31-Mar-2022); it now uses the current
 * accounting year, as the holiday count beside it always did.
 */

require_once __DIR__ . "/../item/itemCommon.php";

const EPP_APR_INC_PROC = 'increment_projection';
const EPP_APR_INC_SCREEN = 'Annual Appraisal';
const EPP_APR_ASM_PROC = 'assesmnt';
const EPP_APR_ASM_SCREEN = 'Assessment Form';
const EPP_APR_FORM_PROC = 'annual_appraisal';
const EPP_APR_FORM_SCREEN = 'Annual Appraisal Form';
const EPP_APR_HOD = '02218';
const EPP_APR_MD = '00152';
const EPP_APR_ATTRIBUTES = [
    'Behavior with Subordinates', 'Behavior with Colleagues', 'Behavior with Superiors', 'Quality of Work', 'Initiative',
    'Preseverance', 'Reporting back', 'Application of Knowledge', 'Acquisition of Knowledge',
    'Potential for further development', 'Decision making', 'Leadership qualities', 'Willingness for add. Responsibility',
];

function eppAprStr($v): string
{
    return trim(html_entity_decode((string)($v ?? ''), ENT_QUOTES));
}

/** "JOHN DOE" -> "John Doe". */
function eppAprName($v): string
{
    return ucwords(strtolower(eppAprStr($v)));
}

/** Oracle date text (DD-MON-RR) or Y-m-d -> "05-Dec-2026" ('' stays ''). */
function eppAprShowDate($v): string
{
    $v = trim((string)$v);
    if ($v === '') {
        return '';
    }
    $t = strtotime($v);
    return $t ? date('d-M-Y', $t) : $v;
}

/** The current accounting year: {prd, from, to} (Y-m-d). */
function eppAprYear(): array
{
    static $y = null;
    if ($y === null) {
        $r = multiRec(
            "SELECT ACCT_PRD, TO_CHAR(MIN(FR_DATE), 'YYYY-MM-DD') AS F, TO_CHAR(MAX(TO_DATE), 'YYYY-MM-DD') AS T,
                    MIN(CODE) AS C1, MAX(CODE) AS C2
               FROM BCS_PERIOD
              WHERE ACCT_PRD = (SELECT MAX(ACCT_PRD) FROM BCS_PERIOD WHERE SYSDATE BETWEEN FR_DATE AND TO_DATE)
              GROUP BY ACCT_PRD"
        );
        $y = [
            'prd' => trim((string)($r[0]['ACCT_PRD'] ?? '')),
            'from' => (string)($r[0]['F'] ?? ''), 'to' => (string)($r[0]['T'] ?? ''),
            'codeFrom' => (string)($r[0]['C1'] ?? ''), 'codeTo' => (string)($r[0]['C2'] ?? ''),
        ];
    }
    return $y;
}

/** get_total_ctc(emp, date) / 12 for each Y-m-d date: [date => float]. */
function eppAprCtc(string $emp, array $dates): array
{
    $dates = array_values(array_unique($dates));
    if (!$dates) {
        return [];
    }
    $cols = [];
    $binds = [':p_emp' => $emp];
    foreach ($dates as $i => $d) {
        $cols[] = "NVL(GET_TOTAL_CTC(:p_emp, TO_DATE(:p_d{$i}, 'YYYY-MM-DD')), 0) / 12 AS C{$i}";
        $binds[":p_d{$i}"] = $d;
    }
    $r = multiRec("SELECT " . implode(', ', $cols) . " FROM DUAL", $binds);
    $out = [];
    foreach ($dates as $i => $d) {
        $out[$d] = (float)($r[0]["C{$i}"] ?? 0);
    }
    return $out;
}

/* ---------------- History of increments (Assessment Form PDF, Annual Appraisal Form) ---------------- */

/**
 * The salary heads (cost to company) on five dates (Y-m-d, newest first), as the old table:
 * {columns: [5 labels], heads: [{name, amounts[5]}], total[5], indirect[5] ({amount, pct}|null),
 *  ctc[5], increment[5]}  (null = blank cell).
 */
function eppAprHistory(string $emp, array $dates): array
{
    $dates = array_values($dates);
    $rows = multiRec(
        "SELECT A.AD_CODE, B.SH_DESCR, B.SEQ_NO, A.AMOUNT, TO_CHAR(A.EFF_DATE, 'YYYY-MM-DD') AS EF, TO_CHAR(A.EXP_DATE, 'YYYY-MM-DD') AS EX
           FROM BCS_EMPLOYEE_AD A JOIN BCS_ALLW_DEDN B ON B.AD_CODE = A.AD_CODE
          WHERE B.COST_COMPANY = 'Y' AND A.EMP_CODE = :p_emp
          ORDER BY B.SEQ_NO, A.AD_CODE",
        [':p_emp' => $emp]
    ) ?: [];
    $on = fn($r, $d) => $r['EF'] !== '' && $r['EF'] <= $d && ($r['EX'] === '' || $d <= $r['EX']);

    $heads = [];
    foreach ($rows as $r) {
        $code = trim((string)$r['AD_CODE']);
        $heads[$code] ??= ['name' => eppAprStr($r['SH_DESCR']), 'amounts' => array_fill(0, count($dates), null)];
        foreach ($dates as $i => $d) {
            if ($on($r, $d)) {
                $heads[$code]['amounts'][$i] = ($heads[$code]['amounts'][$i] ?? 0) + (float)$r['AMOUNT'];
            }
        }
    }
    $total = [];
    $mbas = [];
    foreach ($dates as $i => $d) {
        $sum = null;
        $basic = null;
        foreach ($rows as $r) {
            if ($on($r, $d)) {
                $sum = ($sum ?? 0) + (float)$r['AMOUNT'];
                if (trim((string)$r['AD_CODE']) === 'MBAS') {
                    $basic = ($basic ?? 0) + (float)$r['AMOUNT'];
                }
            }
        }
        $total[$i] = $sum;
        $mbas[$i] = $basic;
    }

    // The fifth column's increment compares with a year before its date.
    $last = $dates[count($dates) - 1] ?? '';
    $before = $last !== '' ? date('Y-m-d', strtotime($last . ' -1 year')) : '';
    $ctcOn = eppAprCtc($emp, array_merge($dates, $before !== '' ? [$before] : []));
    $ctc = [];
    $indirect = [];
    foreach ($dates as $i => $d) {
        $c = round($ctcOn[$d] ?? 0, 2);
        $ctc[$i] = $c != 0.0 ? $c : null;
        $diff = round($c - (float)($total[$i] ?? 0), 2);
        $indirect[$i] = $diff != 0.0
            ? ['amount' => $diff, 'pct' => !empty($mbas[$i]) ? round($diff * 100 / $mbas[$i], 2) : null]
            : null;
    }
    $increment = [null];
    for ($j = 1; $j < count($dates); $j++) {
        if ($j < count($dates) - 1) {
            $increment[$j] = ($ctcOn[$dates[$j]] ?? 0) != 0.0 ? round($ctcOn[$dates[$j - 1]] - $ctcOn[$dates[$j]], 2) : null;
        } else {
            $increment[$j] = ($ctcOn[$before] ?? 0) != 0.0 ? round($ctcOn[$dates[$j]] - $ctcOn[$before], 2) : null;
        }
    }

    $y = fn($d, $shift = '') => $d !== '' ? date('Y', strtotime($d . $shift)) : '';
    $columns = ['Present Emolument'];
    for ($k = 1; $k <= 3; $k++) {
        $columns[] = 'Year P.M. ' . $y($dates[$k + 1] ?? '') . '-' . $y($dates[$k] ?? '');
    }
    $columns[] = 'Year P.M. ' . $y($dates[4] ?? '', ' -1 year') . '-' . $y($dates[3] ?? '', ' -1 year');

    return [
        'columns'   => $columns,
        'heads'     => array_values($heads),
        'total'     => $total,
        'indirect'  => $indirect,
        'ctc'       => $ctc,
        'increment' => $increment,
    ];
}

/**
 * Attendance figures of the current accounting year:
 * {from, to, days, holidays, halfDays, punctuality (%), workDays, attendance (%)}.
 */
function eppAprAttendance(string $emp, string $holGroup): array
{
    $y = eppAprYear();
    $b = [':p_emp' => $emp, ':p_grp' => $holGroup, ':p_from' => $y['from'], ':p_to' => $y['to']];
    $r = multiRec(
        "SELECT (SELECT COUNT(H.HOL_DATE) FROM BCS_HOLIDAYS H
                  WHERE H.HOL_DATE BETWEEN TO_DATE(:p_from, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD') AND H.HOL_GRP = :p_grp) AS HOLF,
                (SELECT COUNT(R.ATTD_DATE) FROM BCS_ATTD_REG R
                  WHERE R.EMP_CODE = :p_emp AND R.WORK_DAYS = 0.5
                    AND R.ATTD_DATE BETWEEN TO_DATE(:p_from, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD')
                    AND R.ATTD_DATE NOT IN (SELECT H.HOL_DATE FROM BCS_HOLIDAYS H
                                             WHERE H.HOL_DATE BETWEEN TO_DATE(:p_from, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD')
                                               AND H.HOL_GRP = :p_grp)
                    AND R.ATTD_DATE NOT IN (SELECT G.ATTD_DATE FROM BCS_ATTD_REGULARIZE G
                                             WHERE G.EMP_CODE = :p_emp
                                               AND G.ATTD_DATE BETWEEN TO_DATE(:p_from, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD'))) AS HALF,
                (SELECT SUM(M.WORK_DAYS) FROM BCS_ATTENDANCE_MON M
                  WHERE M.EMP_CODE = :p_emp AND M.PRD_CODE BETWEEN :p_c1 AND :p_c2) AS WOD
           FROM DUAL",
        $b + [':p_c1' => $y['codeFrom'], ':p_c2' => $y['codeTo']]
    );
    $days = $y['from'] !== '' ? (int)abs((strtotime($y['to']) - strtotime($y['from'])) / 86400) : 0;
    $hol = (int)($r[0]['HOLF'] ?? 0);
    $half = (int)($r[0]['HALF'] ?? 0);
    $wod = (float)($r[0]['WOD'] ?? 0);
    $base = $days - $hol;

    return [
        'from'        => $y['from'],
        'to'          => $y['to'],
        'days'        => $days,
        'holidays'    => $hol,
        'halfDays'    => $half,
        'punctuality' => $base > 0 ? round(($base - $half) * 100 / $base, 2) : null,
        'workDays'    => $wod,
        'attendance'  => $base > 0 ? round($wod * 100 / $base, 2) : null,
    ];
}

/** Years and months since a date: "3 Years 4 months" (as the old 365 / 30-day count). */
function eppAprTenure(string $doj): string
{
    $t = strtotime($doj);
    if (!$t) {
        return '';
    }
    $diff = abs(strtotime(date('Y-m-d')) - $t);
    $years = (int)floor($diff / (365 * 86400));
    $months = (int)floor(($diff - $years * 365 * 86400) / (30 * 86400));
    return "{$years} Years {$months} months";
}

/* ---------------- Annual Appraisal (increment projection) ---------------- */

/** HOD / MD / view by the fixed codes of the old page. */
function eppAprRole(string $empCode): string
{
    return $empCode === EPP_APR_HOD ? 'hod' : ($empCode === EPP_APR_MD ? 'md' : 'view');
}

/** The site / payroll groups the user handles that have active staff / workers: [{site, group}]. */
function eppAprIncGroups(string $empCode): array
{
    return array_map(fn($r) => ['site' => eppAprStr($r['SITE_CODE']), 'group' => eppAprStr($r['PGRP_CODE'])], multiRec(
        "SELECT DISTINCT E.PAY_SITE AS SITE_CODE, E.PROC_GROUP AS PGRP_CODE
           FROM BCS_EMPLOYEE E
          WHERE E.PAY_SITE IN (SELECT SITE_CODE FROM BCS_USER_SITE WHERE USER_ID = :p_emp)
            AND E.PROC_GROUP IN (SELECT PGRP_CODE FROM BCS_USER_PAYROLL_ACCESS WHERE EMP_CODE = :p_emp)
            AND E.STATUS = 'A'
            AND E.EMP_CODE IN (SELECT EMP_CODE FROM HRMSLIVE.HR_EMPLOYEE_INFO WHERE STATUS = 'A' AND EMP_TYPE IN (1, 2))
          ORDER BY 1, 2",
        [':p_emp' => $empCode]
    ) ?: []);
}

/** The four 31-March dates of the CTC columns (oldest first) and their year labels. */
function eppAprIncDates(): array
{
    $y = (int)date('Y');
    $dates = [];
    for ($i = 3; $i >= 0; $i--) {
        $dates[] = sprintf('%04d-03-31', $y - $i);
    }
    // Labels as the old "F20 / F21 / F22": the year of each of the last three dates.
    $labels = array_map(fn($d) => 'F' . substr($d, 2, 2), array_slice($dates, 1));
    return ['dates' => $dates, 'labels' => $labels];
}

/**
 * Employees of a site / group with their CTC, increments and appraisal (current year):
 * [{emp, name, doj, doc, ctc[3], incr[3], hod: {amount, date, dateLocked, remark, flag, locked},
 *   md: {amount, flag, locked}}].
 */
function eppAprIncRows(string $site, string $group): array
{
    $d = eppAprIncDates()['dates'];
    $year = eppAprYear();
    $rows = multiRec(
        "SELECT E.EMP_CODE, E.EMP_FNAME, E.EMP_LNAME, TO_CHAR(E.DATE_JOIN, 'YYYY-MM-DD') AS DOJ, TO_CHAR(E.DATE_CONF, 'YYYY-MM-DD') AS DOC,
                NVL(GET_TOTAL_CTC(E.EMP_CODE, TO_DATE(:p_d0, 'YYYY-MM-DD')), 0) AS C0,
                NVL(GET_TOTAL_CTC(E.EMP_CODE, TO_DATE(:p_d1, 'YYYY-MM-DD')), 0) AS C1,
                NVL(GET_TOTAL_CTC(E.EMP_CODE, TO_DATE(:p_d2, 'YYYY-MM-DD')), 0) AS C2,
                NVL(GET_TOTAL_CTC(E.EMP_CODE, TO_DATE(:p_d3, 'YYYY-MM-DD')), 0) AS C3,
                A.HOD_RECO, TO_CHAR(A.INCREM_DATE, 'YYYY-MM-DD') AS INCREM_DATE, A.HOD_RMK, A.AUTHORIZE_HOD, A.MD_RECO, A.AUTHORIZE_MD
           FROM BCS_EMPLOYEE E
           LEFT JOIN BCS_ANNUAL_APPRAISAL A ON A.EMP_CODE = E.EMP_CODE AND A.PRD_CODE = :p_prd
          WHERE E.PAY_SITE = :p_site AND E.PROC_GROUP = :p_grp AND E.STATUS = 'A'
            AND E.EMP_CODE IN (SELECT EMP_CODE FROM HRMSLIVE.HR_EMPLOYEE_INFO WHERE STATUS = 'A' AND EMP_TYPE IN (1, 2))
          ORDER BY E.DEPT_CODE, E.EMP_CODE",
        [':p_d0' => $d[0], ':p_d1' => $d[1], ':p_d2' => $d[2], ':p_d3' => $d[3], ':p_prd' => $year['prd'], ':p_site' => $site, ':p_grp' => $group]
    ) ?: [];
    $aprilFirst = date('Y') . '-04-01';

    return array_map(function ($r) use ($aprilFirst) {
        // CTC in lakhs a year, 2 decimals (as shown); the increment is a month's, from those figures.
        $ctc = [];
        for ($i = 0; $i < 4; $i++) {
            $ctc[$i] = round((float)$r["C{$i}"] / 100000, 2);
        }
        $incr = [];
        for ($i = 1; $i < 4; $i++) {
            $incr[] = $ctc[$i - 1] == 0.0 ? 0 : (int)round(($ctc[$i] - $ctc[$i - 1]) * 100000 / 12);
        }
        $hodAmt = $r['HOD_RECO'] !== null && $r['HOD_RECO'] !== '' ? (string)(float)$r['HOD_RECO'] : '';
        $mdAmt = $r['MD_RECO'] !== null && $r['MD_RECO'] !== '' ? (string)(float)$r['MD_RECO'] : '';
        $doc = (string)($r['DOC'] ?? '');
        $date = $doc !== '' ? $aprilFirst : (string)($r['INCREM_DATE'] ?? '');

        return [
            'emp'  => trim((string)$r['EMP_CODE']),
            'name' => trim(eppAprStr($r['EMP_FNAME']) . ' ' . eppAprStr($r['EMP_LNAME'])),
            'doj'  => (string)($r['DOJ'] ?? ''),
            'doc'  => $doc,
            'ctc'  => array_slice($ctc, 1),
            'incr' => $incr,
            'hod'  => [
                'amount' => $hodAmt, 'date' => $date, 'dateLocked' => $date !== '',
                'remark' => eppAprStr($r['HOD_RMK'] ?? ''), 'flag' => trim((string)($r['AUTHORIZE_HOD'] ?? '')),
                'locked' => trim((string)($r['AUTHORIZE_HOD'] ?? '')) === '2',
            ],
            'md'   => [
                'amount' => $mdAmt, 'flag' => trim((string)($r['AUTHORIZE_MD'] ?? '')),
                // The old page let the MD enter a figure once (then read-only until authorized).
                'locked' => $mdAmt !== '',
            ],
        ];
    }, $rows);
}

/* ---------------- Assessment Form ---------------- */

/** Sites of the user (BCS_USER_SITE): [{value, label}]. */
function eppAprAsmSites(string $empCode): array
{
    return array_map(fn($r) => ['value' => eppAprStr($r['V']), 'label' => eppAprStr($r['V'])], multiRec(
        "SELECT DISTINCT SITE_CODE AS V FROM BCS_USER_SITE WHERE NVL(STATUS, 'A') = 'A' AND USER_ID = :p_emp ORDER BY 1",
        [':p_emp' => $empCode]
    ) ?: []);
}

/** Payroll groups of a site's active employees: [{value, label}]. */
function eppAprAsmGroups(string $site): array
{
    return array_map(fn($r) => ['value' => eppAprStr($r['V']), 'label' => eppAprStr($r['V']) . ' - ' . eppAprStr($r['D'])], multiRec(
        "SELECT DISTINCT E.PROC_GROUP AS V, P.PGRP_DESC AS D
           FROM BCS_EMPLOYEE E JOIN BCS_PAYROLL_GROUPS P ON P.PGRP_CODE = E.PROC_GROUP
          WHERE E.PAY_SITE = :p_site AND E.STATUS = 'A'
          ORDER BY 1",
        [':p_site' => $site]
    ) ?: []);
}

/** Departments (HRMS) of a site / group's active employees: [{value, label}]. */
function eppAprAsmDepts(string $site, string $group): array
{
    return array_map(fn($r) => ['value' => eppAprStr($r['V']), 'label' => eppAprStr($r['D'])], multiRec(
        "SELECT D.DEPT_CODE AS V, D.DEPT_DESC AS D
           FROM HRMSLIVE.HR_DEPARTMENT D
          WHERE D.DEPT_CODE IN (SELECT DISTINCT E.DEPT_CODE FROM BCS_EMPLOYEE E
                                 WHERE E.WORK_SITE = :p_site AND E.STATUS = 'A' AND E.PROC_GROUP = :p_grp)
          ORDER BY D.DEPT_CODE",
        [':p_site' => $site, ':p_grp' => $group]
    ) ?: []);
}

/**
 * Reporting head by the HRMS organogram (old findParentOrgEmp): walks up from the
 * employee's position to the first one held by someone today. Returns the name or ''.
 */
function eppAprOrgHead(string $emp): string
{
    static $byLoc = [];
    $loc = multiRec("SELECT MAX(ORG_LOC_ID) AS L FROM HRMSLIVE.HR_EMP_OFFICE_DET WHERE EMP_CODE = :p_emp", [':p_emp' => $emp]);
    $locId = (string)($loc[0]['L'] ?? '');
    for ($guard = 0; $locId !== '' && $guard < 30; $guard++) {
        $node = multiRec("SELECT PARENT_LOCID FROM HRMSLIVE.HR_ORGANOGRAM_LOC WHERE ID = :p_id", [':p_id' => $locId]);
        if (empty($node)) {
            break;
        }
        $parent = (string)($node[0]['PARENT_LOCID'] ?? '');
        if (!array_key_exists($parent, $byLoc)) {
            $h = $parent === '' ? [] : multiRec(
                "SELECT HO.FNAME, HO.LNAME FROM HRMSLIVE.HR_EMPLOYEE_INFO HO
                   JOIN HRMSLIVE.HR_EMP_OFFICE_DET HD ON HD.EMP_CODE = HO.EMP_CODE
                  WHERE HD.ORG_LOC_ID = :p_loc AND SYSDATE BETWEEN HD.EFFEC_FROM AND NVL(HD.EFFEC_TO, DATE '3000-03-01')
                    AND ROWNUM = 1",
                [':p_loc' => $parent]
            );
            $byLoc[$parent] = $h ? eppAprName(($h[0]['FNAME'] ?? '') . ' ' . ($h[0]['LNAME'] ?? '')) : null;
        }
        if ($byLoc[$parent] !== null) {
            return $byLoc[$parent];
        }
        $locId = $parent;
    }
    return '';
}

/** Employees of a site / group / department: [{emp, name, doj, doc, reportingTo}]. */
function eppAprAsmEmployees(string $site, string $group, string $dept): array
{
    return array_map(fn($r) => [
        'emp'         => trim((string)$r['EMP_CODE']),
        'name'        => eppAprName($r['NM']),
        'doj'         => (string)($r['DOJ'] ?? ''),
        'doc'         => (string)($r['DOC'] ?? ''),
        'reportingTo' => eppAprOrgHead(trim((string)$r['EMP_CODE'])),
    ], multiRec(
        "SELECT EMP_CODE, EMP_FNAME || ' ' || EMP_LNAME AS NM, TO_CHAR(DATE_JOIN, 'YYYY-MM-DD') AS DOJ, TO_CHAR(DATE_CONF, 'YYYY-MM-DD') AS DOC
           FROM BCS_EMPLOYEE
          WHERE WORK_SITE = :p_site AND STATUS = 'A' AND PROC_GROUP = :p_grp AND DEPT_CODE = :p_dept
          ORDER BY EMP_CODE",
        [':p_site' => $site, ':p_grp' => $group, ':p_dept' => $dept]
    ) ?: []);
}

/* ---------------- Annual Appraisal Form ---------------- */

/** The user's active direct reports: [{emp, name}]. */
function eppAprReports(string $empCode): array
{
    return array_map(fn($r) => ['emp' => trim((string)$r['EMP_CODE']), 'name' => trim(eppAprStr($r['NM']))], multiRec(
        "SELECT EMP_CODE, EMP_FNAME || ' ' || EMP_LNAME AS NM FROM BCS_EMPLOYEE
          WHERE REPORT_TO = :p_emp AND STATUS = 'A' ORDER BY EMP_FNAME, EMP_LNAME",
        [':p_emp' => $empCode]
    ) ?: []);
}

/** The employee header of the appraisal form (old annual_appraisal_sv.php), or null. */
function eppAprFormInfo(string $emp): ?array
{
    $r = multiRec(
        "SELECT E.EMP_FNAME || ' ' || E.EMP_LNAME AS NAME, UTILITY_PROC.GET_DESIG_NAME(E.DESIGNATION) AS DESIG,
                UTILITY_PROC.GET_EMP_NAME(E.REPORT_TO) AS REPTTO, TO_CHAR(E.DATE_JOIN, 'YYYY-MM-DD') AS DOJ,
                TO_CHAR(E.DATE_CONF, 'YYYY-MM-DD') AS DOC, E.WORK_SITE, E.HOL_TBLNO,
                (SELECT COUNT(1) FROM BCS_EMPLOYEE_AD A WHERE A.AD_CODE = 'MBAS' AND A.EMP_CODE = E.EMP_CODE) AS INCR_CNT,
                (SELECT TO_CHAR(MAX(A.EFF_DATE), 'YYYY-MM-DD') FROM BCS_EMPLOYEE_AD A WHERE A.AD_CODE = 'MBAS' AND A.EMP_CODE = E.EMP_CODE) AS PREV_INCR,
                (SELECT TO_CHAR(ADD_MONTHS(MAX(A.EXP_DATE), 12) + 1, 'YYYY-MM-DD') FROM BCS_EMPLOYEE_AD A
                  WHERE A.AD_CODE = 'MBAS' AND A.EMP_CODE = E.EMP_CODE) AS NEXT_INCR
           FROM BCS_EMPLOYEE E WHERE E.EMP_CODE = :p_emp",
        [':p_emp' => $emp]
    );
    if (empty($r)) {
        return null;
    }
    $r = $r[0];
    $doc = (string)($r['DOC'] ?? '');
    $many = (int)($r['INCR_CNT'] ?? 0) > 1;

    return [
        'emp'          => $emp,
        'name'         => eppAprName($r['NAME']),
        'designation'  => eppAprStr($r['DESIG'] ?? ''),
        'reportingTo'  => eppAprName($r['REPTTO'] ?? ''),
        'doj'          => (string)($r['DOJ'] ?? ''),
        'tenure'       => eppAprTenure((string)($r['DOJ'] ?? '')),
        'confTitle'    => $doc !== '' ? 'Date Of Confirmation' : 'Due date of Probation/Confirmation',
        'doc'          => $doc,
        'workSite'     => eppAprStr($r['WORK_SITE'] ?? ''),
        'lastIncrement' => $many ? (string)($r['PREV_INCR'] ?? '') : '',
        'nextIncrement' => $many ? (string)($r['NEXT_INCR'] ?? '') : '',
        'holGroup'     => eppAprStr($r['HOL_TBLNO'] ?? ''),
    ];
}

/** The five 31-March dates of the appraisal form's history (this year's first, going back). */
function eppAprFormDates(): array
{
    $y = (int)date('Y');
    $out = [];
    for ($i = 0; $i < 5; $i++) {
        $out[] = sprintf('%04d-03-31', $y - $i);
    }
    return $out;
}
