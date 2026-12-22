<?php
/*
 * EPP > System > Employee Master > Users (old users.php, "User Maintenance").
 *
 * An employee's EPP login (BCS_USERS: login id, password frequency, status) and what they may
 * use: sites (BCS_USER_SITE), profiles (BCS_USER_RIGHTS), departments (BCS_USER_DEPT_ACCESS),
 * payroll groups (BCS_USER_PAYROLL_ACCESS), attendance groups (BCS_USER_ATTD_ACCESS) and
 * financial years (BCS_USER_FY_ACCESS). Every access added / removed is logged in
 * BCS_USER_LOG, as before. No approval (as before).
 *
 * The access rows are keyed by the employee code (as the old save; the old page loaded sites and
 * profiles by login id, which is the employee code unless changed).
 *
 * Access: users with the Users screen (users.php) only.
 */

require_once __DIR__ . "/../vendor/vendorCommon.php";

const EPP_USR_FREQ = ['7' => '7 Days', '30' => '30 Days', '60' => '60 Days', '90' => '90 Days'];

/** Access lists: key => [table, employee column, value column, options key, label]. */
const EPP_USR_ACCESS = [
    'sites'      => ['BCS_USER_SITE', 'USER_ID', 'SITE_CODE', 'sites', 'Site Access'],
    'profiles'   => ['BCS_USER_RIGHTS', 'USER_CODE', 'PROFILE_ID', 'profiles', 'Profile Access'],
    'depts'      => ['BCS_USER_DEPT_ACCESS', 'EMP_CODE', 'DEPT_CODE', 'depts', 'Department Access'],
    'payroll'    => ['BCS_USER_PAYROLL_ACCESS', 'EMP_CODE', 'PGRP_CODE', 'payrollGroups', 'Payroll Access'],
    'attendance' => ['BCS_USER_ATTD_ACCESS', 'EMP_CODE', 'PGRP_CODE', 'payrollGroups', 'Attendance Access'],
    'fy'         => ['BCS_USER_FY_ACCESS', 'EMP_CODE', 'FY', 'years', 'FY Access'],
];

/** Only users with the Users screen. */
function eppUsrAccess(string $empCode): void
{
    eppVndAccess($empCode, 'users.php', 'users', 'users', true);
}

/** The old EPP's password encoding (its login checks this), for the first password. */
function eppUsrEncode(string $str): string
{
    for ($i = 0; $i < 5; $i++) {
        $str = strrev(base64_encode($str));
    }
    return $str;
}

/** The select lists of the page. */
function eppUsrOptions(): array
{
    return [
        'frequencies'   => eppVndFixed(EPP_USR_FREQ),
        'sites'         => eppVndOpts(multiRec("SELECT SITE_CODE AS V, NVL(SH_DESCR, DESCR) AS D FROM BCS_SITE WHERE STATUS = 'A' ORDER BY SITE_CODE")),
        'profiles'      => eppVndOpts(multiRec(
            "SELECT TO_CHAR(PROFILE_ID) AS V, PROFILE_DESC || ' - ' || PROFILE_DETAIL AS D FROM BCS_PROFILES ORDER BY PROFILE_DESC"
        ), true),
        'depts'         => eppVndOpts(multiRec("SELECT DEPT_CODE AS V, DEPT_DESC AS D FROM hrmslive.HR_DEPARTMENT ORDER BY DEPT_CODE")),
        'payrollGroups' => eppVndOpts(multiRec("SELECT PGRP_CODE AS V, PGRP_DESC AS D FROM BCS_PAYROLL_GROUPS ORDER BY PGRP_CODE")),
        'years'         => eppVndOpts(multiRec("SELECT CODE AS V, CODE AS D FROM BCS_ACCT_PERIOD WHERE STATUS = 'A' ORDER BY FR_DATE DESC")),
    ];
}

/** Employees (and users who aren't employees) for the picker: [{code, label, status}]. */
function eppUsrList(): array
{
    return array_map(fn($r) => [
        'code'   => trim((string)$r['EMP_CODE']),
        'label'  => trim((string)$r['EMP_CODE']) . ' - ' . trim(preg_replace('/\s+/', ' ', (string)$r['NAME'])),
        'status' => trim((string)$r['USR_STATUS']),
    ], multiRec(
        // One row per employee: some have two BCS_USERS rows (the login is active when any of them is).
        "SELECT E.EMP_CODE, E.EMP_FNAME || ' ' || E.EMP_LNAME AS NAME, U.USR_STATUS
           FROM BCS_EMPLOYEE E
           LEFT JOIN (SELECT EMP_CODE, NVL(MAX(DECODE(STATUS, 'A', 'A')), MAX(STATUS)) AS USR_STATUS
                        FROM BCS_USERS WHERE EMP_CODE IS NOT NULL GROUP BY EMP_CODE) U ON U.EMP_CODE = E.EMP_CODE
         UNION ALL
         SELECT U.EMP_CODE, MAX(U.NAME), NVL(MAX(DECODE(U.STATUS, 'A', 'A')), MAX(U.STATUS)) FROM BCS_USERS U
          WHERE U.EMP_CODE IS NOT NULL AND NOT EXISTS (SELECT 1 FROM BCS_EMPLOYEE E WHERE E.EMP_CODE = U.EMP_CODE)
          GROUP BY U.EMP_CODE
          ORDER BY 1"
    ) ?: []);
}

/** The employee's name ('' when not an employee). */
function eppUsrEmpName(string $code): string
{
    $rows = multiRec(
        "SELECT TRIM(EMP_FNAME || ' ' || EMP_MNAME || ' ' || EMP_LNAME) AS N FROM BCS_EMPLOYEE WHERE EMP_CODE = :p_code",
        [':p_code' => $code]
    );
    return trim(preg_replace('/\s+/', ' ', (string)($rows[0]['N'] ?? '')));
}

/** The employee's access values of one list. */
function eppUsrValues(string $key, string $code): array
{
    [$table, $empCol, $col] = EPP_USR_ACCESS[$key];
    return array_values(array_unique(array_map(
        fn($r) => trim((string)$r['V']),
        multiRec("SELECT TO_CHAR({$col}) AS V FROM {$table} WHERE TRIM({$empCol}) = :p_code", [':p_code' => $code]) ?: []
    )));
}

/**
 * An employee's user; null when the code is neither a user nor an employee.
 * { code, isNew (no login yet), name, status, changedOn, changedBy, basic: {EMP_CODE, CODE, PASSWD_FREQ, STATUS, <access keys>: [...]} }
 * (The password is never sent.)
 */
function eppUsrGet(string $code): ?array
{
    // Of two login rows (e.g. 00575 and 99999, 01423 and FRN06): the login named by the employee code, whose sites
    // and profiles this page edits; else the active / latest one.
    $user = multiRec(
        "SELECT EMP_CODE, CODE, NAME, PASSWD_FREQ, STATUS, TO_CHAR(CHG_DATE, 'DD-Mon-YYYY') AS CHG_TXT, CHG_USER
           FROM BCS_USERS WHERE EMP_CODE = :p_code
          ORDER BY DECODE(TRIM(CODE), TRIM(EMP_CODE), 0, 1), DECODE(STATUS, 'A', 0, 1), CHG_DATE DESC NULLS LAST",
        [':p_code' => $code]
    )[0] ?? null;
    $name = eppUsrEmpName($code);
    if (!$user && $name === '') {
        return null;
    }
    $u = array_map(fn($v) => trim((string)($v ?? '')), $user ?: []);
    $basic = [
        'EMP_CODE'    => $code,
        'CODE'        => $user ? $u['CODE'] : $code,
        'PASSWD_FREQ' => $user ? $u['PASSWD_FREQ'] : '',
        'STATUS'      => $user && $u['STATUS'] === 'A' ? 'Y' : 'N',
    ];
    foreach (array_keys(EPP_USR_ACCESS) as $key) {
        $basic[$key] = eppUsrValues($key, $code);
    }
    return [
        'code'      => $code,
        'isNew'     => !$user,
        'name'      => $name !== '' ? $name : ($u['NAME'] ?? ''),
        'status'    => $user ? $u['STATUS'] : '',
        'changedOn' => $u['CHG_TXT'] ?? '',
        'changedBy' => $u['CHG_USER'] ?? '',
        'basic'     => $basic,
    ];
}
