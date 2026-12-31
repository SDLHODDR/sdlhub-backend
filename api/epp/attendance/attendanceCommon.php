<?php
/*
 * EPP > Admin > Attendance: Leave Balance (old leave_balance.php), Credit Comp Off
 * (attd_compoff.php) and Daily Attendance (emp_attendance_day.php). Helpers shared by the
 * attendance/ endpoints.
 *
 * Access is by the user's EPP profile menus (BCS_SUBMENU.PROC), as the other EPP screens.
 * Employees are limited to the sites the user has (BCS_USER_SITE.USER_ID = emp code), as
 * the old pages listed them. Dates go in and out as ISO (YYYY-MM-DD).
 */

require_once __DIR__ . "/../item/itemCommon.php";

const EPP_ATT_LEAVE_TASK = 'emp_leaves';  // BCS_TASK_MASTER 373: "Update Employees Leaves"
const EPP_ATT_LEAVE_TASK_ID = '373';
const EPP_ATT_CO_DAYS = ['0.5', '1', '1.5'];

/** ISO date (YYYY-MM-DD) that exists, or ''. */
function eppAttDate($value): string
{
    $value = trim((string)$value);
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
        return '';
    }
    return $value;
}

/** Sites the user has: [{value, label}]. $all: also inactive links (the old Leave Balance listed them). */
function eppAttUserSites(string $empCode, bool $all = false): array
{
    return eppItemOpts(multiRec(
        "SELECT U.SITE_CODE AS V, NVL(S.DESCR, S.SH_DESCR) AS D FROM BCS_USER_SITE U LEFT JOIN BCS_SITE S ON S.SITE_CODE = U.SITE_CODE
          WHERE TRIM(U.USER_ID) = :p_emp" . ($all ? '' : " AND NVL(U.STATUS, 'A') = 'A'") . "
          ORDER BY U.SITE_CODE",
        [':p_emp' => $empCode]
    ));
}

/** Whether the user has the site. */
function eppAttHasSite(string $empCode, string $site, bool $all = false): bool
{
    foreach (eppAttUserSites($empCode, $all) as $s) {
        if ($s['value'] === $site) {
            return true;
        }
    }
    return false;
}

/** Active employees paid at a site: [{value, label}]. */
function eppAttSiteEmployees(string $site): array
{
    if ($site === '') {
        return [];
    }
    return eppItemOpts(multiRec(
        "SELECT EMP_CODE AS V, TRIM(EMP_FNAME || ' ' || EMP_MNAME || ' ' || EMP_LNAME) AS D
           FROM BCS_EMPLOYEE WHERE PAY_SITE = :p_site AND STATUS = 'A' ORDER BY EMP_CODE",
        [':p_site' => $site]
    ));
}

/**
 * An employee the user may work on (paid at one of the user's sites):
 * {code, name, site, status} or null.
 */
function eppAttEmployee(string $empCode, string $emp, bool $allSites = false): ?array
{
    if ($emp === '') {
        return null;
    }
    $rows = multiRec(
        "SELECT E.EMP_CODE, TRIM(E.EMP_FNAME || ' ' || E.EMP_LNAME) AS NM, E.PAY_SITE, E.STATUS
           FROM BCS_EMPLOYEE E
          WHERE E.EMP_CODE = :p_code
            AND EXISTS (SELECT 1 FROM BCS_USER_SITE U WHERE U.SITE_CODE = E.PAY_SITE AND TRIM(U.USER_ID) = :p_emp"
            . ($allSites ? '' : " AND NVL(U.STATUS, 'A') = 'A'") . ")",
        [':p_code' => $emp, ':p_emp' => $empCode]
    );
    if (empty($rows)) {
        return null;
    }
    $r = $rows[0];
    return [
        'code'   => trim((string)$r['EMP_CODE']),
        'name'   => trim((string)$r['NM']),
        'site'   => trim((string)$r['PAY_SITE']),
        'status' => trim((string)$r['STATUS']),
    ];
}

/** Company (FIN_ENTITY) of the EPP site chosen at login ('' when none). */
function eppAttFinEntity(): string
{
    $site = (string)($_SESSION['epp_context']['site'] ?? '');
    if ($site === '') {
        return '';
    }
    $rows = multiRec("SELECT FIN_ENTITY FROM BCS_SITE WHERE SITE_CODE = :p_site", [':p_site' => $site]);
    return trim((string)($rows[0]['FIN_ENTITY'] ?? ''));
}

/** Days as text: "1.5", "0.5", "2" ('' for none). */
function eppAttDays($value): string
{
    if ($value === null || $value === '') {
        return '';
    }
    $text = rtrim(rtrim(number_format((float)str_replace(',', '.', (string)$value), 3, '.', ''), '0'), '.');
    return $text === '-0' ? '0' : $text;
}

/** Rolls back and answers with field errors (400). */
function eppAttFail(string $message, array $errors = [], int $code = 400): void
{
    global $sql___func___con;
    oci_rollback($sql___func___con);
    apiResponse(false, $message, null, $code, $errors);
}

/** The screens: request key -> [old page (BCS_SUBMENU.PROC), name]. */
const EPP_ATT_SCREENS = [
    'leave_balance' => ['leave_balance.php', 'Leave Balance'],
    'compoff'       => ['attd_compoff.php', 'Credit Comp Off'],
    'day'           => ['emp_attendance_day.php', 'Daily Attendance'],
    'emp'           => ['emp_attendance.php', 'Employee Attendance'],
    'fieldleave'    => ['emp_attendance_leave.php', 'Field Leave'],
    'regularize'    => ['attendance_regularize.php', 'Attendance Regularize'],
    'newyear'       => ['new_year_leaves.php', 'New Year Leaves'],
    'fieldupload'   => ['attendance.php', 'Field Upload'],
];

/**
 * The attendance popups (Attendance, Regularize, Leave, Tour) serve Daily Attendance,
 * Employee Attendance and Field Leave: the request names its screen ('day' | 'emp' |
 * 'fieldleave'), checked like the screen. Returns the screen.
 */
function eppAttPopupScreen(string $empCode, array $data): string
{
    $screen = (string)($data['screen'] ?? ($_GET['screen'] ?? 'day'));
    if (!in_array($screen, ['day', 'emp', 'fieldleave'], true)) {
        apiResponse(false, "Invalid request.", null, 400);
    }
    eppAttAccess($empCode, $screen);
    return $screen;
}

/** Stops with 403 unless the user's profiles have the screen. */
function eppAttAccess(string $empCode, string $screen): void
{
    [$proc, $name] = EPP_ATT_SCREENS[$screen] ?? EPP_ATT_SCREENS['day'];
    eppItemAccess($empCode, $proc, $name, null, true);
}
