<?php
/*
 * Guest users: ePortal logins for people outside the company (for example an outside IT vendor),
 * created by IT in Maintenance > Guest Users (eportal/guest/*). sql/eportal/2026-12-30_guest_users.sql.
 *
 *   SDL_USERS (login, code G00001 ...) + SDL_APP_ACCESS (Employee Portal only) + EPT_EMP_PROFILE (a Guest profile)
 *   EPT_GUEST: name, company, mobile, email, department, sponsor (the employee who asked for the login),
 *              purpose, valid from / to, status.
 *
 * Guests are not in EPT_BCS_EMPLOYEE / HR_EMPLOYEE_INFO, so the few places that need a person's
 * details ask here when the code is a guest code (guestIsCode). Every EPT_GUEST query is its own
 * query, run only for guest codes: employees are not affected if the table is missing.
 *
 * config/session.php calls guestGuardRequest() for a logged-in guest: only GUEST_ALLOWED_APIS and the
 * APIs of the GUEST_MODULES pages in their menu profile answer; the rest get 403.
 */

const GUEST_CODE_PATTERN = '/^G\d{5}$/';
// Guest menu profiles are the active EPT_PROFILES whose name starts with this (e.g. "Guest - Vendor",
// "Guest - On-site"); IT picks one per guest in Maintenance > Guest Users.
const GUEST_PROFILE_PREFIX = 'Guest';
const GUEST_APP_ID = 4;               // SDL_APPS: Employee Portal

/* APIs every guest may call, relative to the api folder. */
const GUEST_ALLOWED_APIS = [
    'session_check.php',
    'session_keepalive.php',
    'logout.php',
    'change_password.php',
    'getApps.php',
    'portalVisit.php',
    'eportal/getMenu.php',
    'eportal/getCalendar.php',
    'hrms/notifications/getNotifications.php',
    'hrms/notifications/markNotificationRead.php',
    'hrms/notifications/markAllNotificationsRead.php',
    'hrms/notifications/getNotificationHistory.php',
];

/*
 * ePortal pages a guest can be given (Profile Maintenance / Employee Access, like employees) and the APIs
 * each page needs. A guest gets only the pages of this list that their menu profile has; the rest of
 * their profile (e.g. Leave, which needs a leave balance and an HRMS manager) is not shown to them.
 *   route => ['aliases' => old EPT_SUBMENU.PROG_URL values (see eportal/getMenu.php), 'apis' => [...]]
 */
const GUEST_MODULES = [
    'eportal/helpdesk' => [
        'aliases' => [],
        'apis' => [
            'eportal/helpdesk/getHelpdesk.php',
            'eportal/helpdesk/getTicket.php',
            'eportal/helpdesk/saveTicket.php',
            'eportal/helpdesk/ticketAction.php',
            'eportal/helpdesk/viewTicketDoc.php',
        ],
    ],
    'eportal/timesheet' => [
        'aliases' => [],
        'apis' => [
            'eportal/timesheet/getTimesheetDay.php',
            'eportal/timesheet/getTimesheetMonth.php',
            'eportal/timesheet/getTimesheetManagers.php',
            'eportal/timesheet/saveTimesheetTask.php',
            'eportal/timesheet/deleteTimesheetTask.php',
            'eportal/timesheet/submitTimesheet.php',
            'eportal/timesheet/viewTimesheetDocument.php',
        ],
    ],
    'eportal/conference-room' => [
        'aliases' => ['conf_room_req.php'],
        'apis' => [
            'eportal/conference/getConferenceRooms.php',
            'eportal/conference/getBookingDropdownData.php',
            'eportal/conference/conferenceAction.php',
            'eportal/conference/getConferenceYearly.php',
            'eportal/conference/getConferenceDayBookings.php',
            'eportal/conference/getConferenceRoomAvailability.php',
            'eportal/conference/getConferenceSchedule.php',
        ],
    ],
    'eportal/holiday-calendar' => [
        'aliases' => ['holid_cal.php'],
        'apis' => [
            'eportal/holidays/getHolidays.php',
            'eportal/holidays/getHolidayRules.php',
        ],
    ],
];

/** The GUEST_MODULES route of an EPT_SUBMENU.PROG_URL, or '' when guests can't use that page. */
function guestModuleRoute($progUrl): string
{
    $url = strtolower(trim((string)$progUrl));
    foreach (GUEST_MODULES as $route => $module) {
        if ($url === $route || in_array($url, $module['aliases'], true)) {
            return $route;
        }
    }
    return '';
}

/** Pages of GUEST_MODULES the guest's menu profile has (routes), on the ePortal connection $conn. */
function guestMenuRoutes($conn, string $code): array
{
    $sql = "SELECT DISTINCT S.PROG_URL
              FROM EPT_EMP_PROFILE EP
              JOIN EPT_PROFILE_MENU PM ON PM.PROFILE_ID = EP.PROFILE_ID
              JOIN EPT_SUBMENU S ON S.ID = PM.SUB_MENU_ID AND S.STATUS = 'A'
              JOIN EPT_MENU M ON M.ID = S.MENU_ID AND M.STATUS = 'A'
             WHERE EP.EMP_CODE = :code";
    $stmt = $conn ? oci_parse($conn, $sql) : false;
    if ($stmt) {
        oci_bind_by_name($stmt, ':code', $code);
    }
    if (!$stmt || !oci_execute($stmt, OCI_NO_AUTO_COMMIT)) {
        if (function_exists('logOracleError')) {
            logOracleError(oci_error($stmt ?: ($conn ?: null)) ?: ['message' => 'ePortal connection failed'], $sql);
        }
        return [];
    }
    $routes = [];
    while ($row = oci_fetch_assoc($stmt)) {
        $route = guestModuleRoute($row['PROG_URL'] ?? '');
        if ($route !== '') {
            $routes[$route] = true;
        }
    }
    oci_free_statement($stmt);
    // In GUEST_MODULES order, so the first one is the guest's home page.
    return array_values(array_filter(array_keys(GUEST_MODULES), fn($r) => isset($routes[$r])));
}

/** APIs the logged-in guest may call: GUEST_ALLOWED_APIS + those of their pages ($_SESSION['guest_routes']). */
function guestAllowedApis(array $routes): array
{
    $apis = GUEST_ALLOWED_APIS;
    foreach ($routes as $route) {
        $apis = array_merge($apis, GUEST_MODULES[$route]['apis'] ?? []);
    }
    return $apis;
}

function guestIsCode($code): bool
{
    return is_string($code) && preg_match(GUEST_CODE_PATTERN, trim($code)) === 1;
}

/**
 * The EPT_GUEST row of a guest code (plain text), with SPONSOR_HOL_GRP (the sponsor's holiday group)
 * and SPONSOR_DEPT_ID (the sponsor's current HRMS department, as Helpdesk desks use). [] for
 * anything else. Uses the request's ePortal connection (multiRec).
 */
function guestRow($code): array
{
    static $cache = [];
    $code = trim((string)$code);
    if (!guestIsCode($code) || !function_exists('multiRec')) {
        return [];
    }
    if (!array_key_exists($code, $cache)) {
        $rows = multiRec(
            "SELECT G.GUEST_CODE, G.NAME, G.ORGANISATION, G.MOBILE_NO, G.EMAIL, G.DEPT_CODE, G.SPONSOR_CODE,
                    G.PURPOSE, G.STATUS,
                    TO_CHAR(G.VALID_FROM, 'YYYY-MM-DD') AS VALID_FROM, TO_CHAR(G.VALID_TO, 'YYYY-MM-DD') AS VALID_TO,
                    (SELECT E.HOL_TBLNO FROM EPT_BCS_EMPLOYEE E WHERE E.EMP_CODE = G.SPONSOR_CODE) AS SPONSOR_HOL_GRP,
                    (SELECT MAX(O.DEPT_ID) FROM EPT_HR_EMP_OFFICE_DET O
                      WHERE O.EMP_CODE = G.SPONSOR_CODE
                        AND O.EFFEC_FROM = (SELECT MAX(O2.EFFEC_FROM) FROM EPT_HR_EMP_OFFICE_DET O2
                                             WHERE O2.EMP_CODE = O.EMP_CODE AND O2.EFFEC_FROM <= SYSDATE)) AS SPONSOR_DEPT_ID
               FROM EPT_GUEST G
              WHERE G.GUEST_CODE = :code",
            [':code' => $code]
        );
        $cache[$code] = $rows[0] ?? [];
    }
    return $cache[$code];
}

/* "Name (Company)" of a guest code, '' for anything else. */
function guestName($code): string
{
    $g = guestRow($code);
    if (!$g) {
        return '';
    }
    $org = trim((string)($g['ORGANISATION'] ?? ''));
    return trim((string)$g['NAME']) . ($org !== '' ? " ({$org})" : '');
}

/* Holiday group (EPT_BCS_HOLIDAYS.HOL_GRP) for a person: an employee's own, a guest's sponsor's. */
function personHolidayGroup($code): string
{
    $code = trim((string)$code);
    if (guestIsCode($code)) {
        return trim((string)(guestRow($code)['SPONSOR_HOL_GRP'] ?? ''));
    }
    $row = singRec("SELECT HOL_TBLNO FROM EPT_BCS_EMPLOYEE WHERE EMP_CODE = :code", [':code' => $code]);
    return trim((string)($row['HOL_TBLNO'] ?? ''));
}

/**
 * Active guests (code => "Name (Company)") among $codes: for lists that read EPT_BCS_EMPLOYEE and
 * would leave guests out. Codes that aren't guest codes are ignored.
 */
function guestActiveNames(array $codes): array
{
    $codes = array_values(array_unique(array_filter(array_map('trim', $codes), 'guestIsCode')));
    if (!$codes || !function_exists('multiRec')) {
        return [];
    }
    $binds = [];
    foreach ($codes as $i => $c) {
        $binds[":g{$i}"] = $c;
    }
    $rows = multiRec(
        "SELECT GUEST_CODE, NAME, ORGANISATION FROM EPT_GUEST
          WHERE GUEST_CODE IN (" . implode(', ', array_keys($binds)) . ")
            AND STATUS = 'A' AND TRUNC(SYSDATE) BETWEEN VALID_FROM AND VALID_TO",
        $binds
    );
    $out = [];
    foreach ($rows as $r) {
        $org = trim((string)$r['ORGANISATION']);
        $out[$r['GUEST_CODE']] = trim((string)$r['NAME']) . ($org !== '' ? " ({$org})" : '');
    }
    return $out;
}

/* Every guest who can log in today: [['code', 'name']] by name (Helpdesk Setup's people list). */
function guestActiveList(): array
{
    if (!function_exists('multiRec')) {
        return [];
    }
    $rows = multiRec(
        "SELECT GUEST_CODE, NAME, ORGANISATION FROM EPT_GUEST
          WHERE STATUS = 'A' AND TRUNC(SYSDATE) BETWEEN VALID_FROM AND VALID_TO
          ORDER BY UPPER(NAME)"
    );
    return array_map(function ($r) {
        $org = trim((string)$r['ORGANISATION']);
        return ['code' => $r['GUEST_CODE'], 'name' => trim((string)$r['NAME']) . ($org !== '' ? " ({$org})" : '')];
    }, $rows);
}

/**
 * Login check for a guest code (auth.php, remoteLogin.php), on the ePortal connection $conn:
 * null when the guest may log in, otherwise the message to show. Fills $validTo (YYYY-MM-DD).
 */
function guestLoginRefusal($conn, string $code, ?string &$validTo = null): ?string
{
    $sql = "SELECT STATUS, TO_CHAR(VALID_TO, 'YYYY-MM-DD') AS VALID_TO,
                   CASE WHEN TRUNC(SYSDATE) < VALID_FROM THEN 'EARLY'
                        WHEN TRUNC(SYSDATE) > VALID_TO THEN 'EXPIRED' ELSE 'OK' END AS PERIOD
              FROM EPT_GUEST WHERE GUEST_CODE = :code";
    $stmt = $conn ? oci_parse($conn, $sql) : false;
    if ($stmt) {
        oci_bind_by_name($stmt, ':code', $code);
    }
    if (!$stmt || !oci_execute($stmt, OCI_NO_AUTO_COMMIT)) {
        if (function_exists('logOracleError')) {
            logOracleError(oci_error($stmt ?: ($conn ?: null)) ?: ['message' => 'ePortal connection failed'], $sql);
        }
        return 'Unable to verify your login right now. Please try again.';
    }
    $row = oci_fetch_assoc($stmt) ?: [];
    oci_free_statement($stmt);

    $validTo = $row['VALID_TO'] ?? null;
    if (!$row || ($row['STATUS'] ?? '') !== 'A') {
        return 'Your guest login is inactive. Please contact IT.';
    }
    if ($row['PERIOD'] === 'EARLY') {
        return 'Your guest login is not active yet. Please contact IT.';
    }
    if ($row['PERIOD'] === 'EXPIRED') {
        return 'Your guest login has expired. Please contact IT.';
    }
    return null;
}

/* Today's date in India (PHP on the server runs in UTC). */
function guestToday(): string
{
    return (new DateTime('now', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
}

const GUEST_RECHECK_SECONDS = 300;   // a guest disabled or shortened by IT is logged out within 5 minutes

/*
 * For a logged-in guest (config/session.php): past the last valid day, or once IT has disabled the
 * login (checked again every GUEST_RECHECK_SECONDS), the session ends; an API that is not in
 * guestAllowedApis() answers 403.
 */
function guestGuardRequest(): void
{
    $code = (string)($_SESSION['emp_code'] ?? '');
    $ended = false;
    if (!isset($_SESSION['guest_routes']) || time() - (int)($_SESSION['guest_checked_at'] ?? 0) >= GUEST_RECHECK_SECONDS) {
        require_once __DIR__ . '/db.php';
        require_once __DIR__ . '/functions.php';   // logOracleError()
        $validTo = null;
        $refusal = guestLoginRefusal(db_eportal(), $code, $validTo);
        if ($refusal === null) {
            $_SESSION['guest_valid_to'] = (string)$validTo;
            $_SESSION['guest_routes'] = guestMenuRoutes(db_eportal(), $code);   // IT may have changed their menus
            $_SESSION['guest_checked_at'] = time();
        } elseif ($validTo !== null || strpos($refusal, 'inactive') !== false) {
            $ended = true;   // a real answer; a database error leaves the session alone
        }
    }
    $validTo = (string)($_SESSION['guest_valid_to'] ?? '');
    if ($ended || ($validTo !== '' && guestToday() > $validTo)) {
        $_SESSION = [];
        session_destroy();
        session_id(session_create_id());
        session_start();
        return;   // the endpoint sees "not logged in"
    }

    $apiDir = realpath(dirname(__DIR__));
    $script = realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? ''));
    $relative = ($apiDir && $script && strpos($script, $apiDir . DIRECTORY_SEPARATOR) === 0)
        ? str_replace(DIRECTORY_SEPARATOR, '/', substr($script, strlen($apiDir) + 1))
        : '';

    if (in_array($relative, guestAllowedApis((array)($_SESSION['guest_routes'] ?? [])), true)) {
        return;
    }
    session_write_close();
    if (!headers_sent()) {
        http_response_code(403);
        header('Content-Type: application/json');
    }
    echo json_encode(['status' => false, 'message' => 'This is not available for guest users.', 'data' => null]);
    exit;
}
