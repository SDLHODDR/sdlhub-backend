<?php
/*
 * Reports > User Login Report (read only), from SDLUSERS.SDL_USER_LOGIN_LOG (written by
 * config/logger.php recordUserAuthLog()).
 *
 * GET ?options=1      -> { statuses, portals, maxDays, hubStart }
 * GET ?online=1       -> who is logged in now: { asOf, count, activeNow, byPortal, users } (lrOnlineNow)
 * GET ?from=YYYY-MM-DD&to=YYYY-MM-DD[&status=CODE|ALL][&emp=TEXT]
 *      -> { from, to, hubStart, beforeHub, totals, sessions, sessionsTotal, sessionsCut,
 *           employees, attempts, attemptsTotal, attemptsCut, notLoggedIn | null, activeCount }
 *
 * SDL Hub only. The old EPP / SFM / HRMS apps (APP_ID 1, 2, 3) and the old ePortal write to
 * the same table; the old ePortal even with the same APP_ID 4 as SDL Hub. So the report reads
 * APP_ID 4 rows (and the S rows, which carry the portal's APP_ID) from SDL Hub's first entry
 * on ("hubStart"): the first logout (O) or wrong captcha (C) with APP_ID 4, which only SDL
 * Hub writes. Read from the data, so each server (test, live) finds its own date.
 * GET ... &export=1   -> Excel: Sessions, By Employee, Entries, Not Logged In
 *
 *   sessions     one row per SDL Hub login in the range (latest first): login time and IP,
 *                when and how it ended, the time used, and the time in each portal
 *   employees    one row per employee with an entry in the range: logins, failed attempts,
 *                resets, days, last login and IP, time used and time per portal
 *   attempts     every entry, latest first; the status filter applies here only
 *   notLoggedIn  active employees with no SDL Hub login in the range, with their last SDL Hub
 *                login (without an employee filter)
 *   emp          an employee code, or part of a name (matched in EPT_BCS_EMPLOYEE)
 *
 * Sessions. SDL Hub allows one session per user (config/session.php), so one user's rows in
 * time order are: Y (login, APP_ID 4), S (portal opened, APP_ID of the portal: 4 ePortal,
 * 1 EPP, 2 SFM, 3 HRMS; api/portalVisit.php) ..., then O (logout) or T (timed out, dated at
 * the last activity). A portal's time runs from its S row to the next S row or the end.
 * Logins before the S / T rows existed have no portal split ("not recorded"), and their
 * idle logouts were written as O dated 15 minutes after the last activity.
 * A session with no end yet is "open": still in use, or the browser was closed (its T row
 * is written at the user's next login).
 *
 * The log is in the SDLUSERS schema (db_login()); names and departments come from the
 * ePortal schema and are joined here (there is no grant between the two).
 *
 * Access: users whose profile has the menu item eportal/login-report.
 */
require_once __DIR__ . "/../masters/mastersCommon.php"; // session, ePortal DB, $empCode, menu access check

const LR_ROUTE = 'eportal/login-report';
const LR_MAX_DAYS = 92;
const LR_MAX_ROWS = 3000;          // sessions / entries on screen
const LR_MAX_ROWS_EXPORT = 60000;  // in Excel
const LR_MAX_NAME_MATCHES = 300;
const LR_DEFAULT_APP = '4';        // Employee Portal = SDL Hub (SDL_APPS)
const LR_SESSION_TAIL_DAYS = 3;    // rows read after "to", for the end of the last sessions

const LR_STATUS = [
    'Y' => 'Login',
    'N' => 'Wrong code / password',
    'C' => 'Wrong captcha',
    'S' => 'Portal opened',
    'O' => 'Logout',
    'T' => 'Timed out',
    'R' => 'Password reset',
    'E' => 'Old ePortal entry',
];
// Status filter choices: one code, or a group.
const LR_STATUS_FILTER = [
    'Y'      => ['Y'],
    'FAILED' => ['N', 'C'],
    'S'      => ['S'],
    'END'    => ['O', 'T'],
    'R'      => ['R'],
];
// SDL_APPS id -> portal key in SDL Hub
const LR_APP_PORTAL = ['4' => 'eportal', '1' => 'epp', '2' => 'sfm', '3' => 'hrms'];
const LR_PORTALS = ['eportal' => 'ePortal', 'epp' => 'EPP', 'sfm' => 'SFM', 'hrms' => 'HRMS', 'none' => 'Not recorded'];

mastersRequireMenu(LR_ROUTE, $empCode);

/** "&amp;" etc. back to text. */
function lrText($v): string
{
    return trim(html_entity_decode(strip_tags((string)$v), ENT_QUOTES, 'UTF-8'));
}

/** IP address as stored, "::ffff:1.2.3.4" (IPv4 written the IPv6 way, older rows) as "1.2.3.4". */
function lrIp($v): string
{
    $ip = lrText($v);
    return stripos($ip, '::ffff:') === 0 && filter_var(substr($ip, 7), FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ? substr($ip, 7) : $ip;
}

/** Rows of a query on the given connection. Throws when it fails (never "no rows"). */
function lrRows($con, string $sql, array $binds = []): array
{
    $stmt = $con ? @oci_parse($con, $sql) : false;
    if (!$stmt) {
        throw new RuntimeException("Unable to prepare the login report query.");
    }
    oci_set_prefetch($stmt, 2000);
    foreach ($binds as $name => $value) {
        oci_bind_by_name($stmt, $name, $binds[$name]);
    }
    if (!@oci_execute($stmt, OCI_NO_AUTO_COMMIT)) {
        throw new RuntimeException(oci_error($stmt)['message'] ?? "The login report query failed.");
    }
    $rows = [];
    while ($row = oci_fetch_array($stmt, OCI_ASSOC | OCI_RETURN_NULLS)) {
        $rows[] = $row;
    }
    oci_free_statement($stmt);
    return $rows;
}

/** YYYY-MM-DD that is a real date, or null. */
function lrDate(string $v): ?DateTimeImmutable
{
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $v);
    return ($d && $d->format('Y-m-d') === $v) ? $d : null;
}

/** [":p0, :p1", binds] for an IN list of strings. */
function lrInList(array $values, string $prefix): array
{
    $names = [];
    $binds = [];
    foreach (array_values($values) as $i => $v) {
        $names[] = ":{$prefix}{$i}";
        $binds[":{$prefix}{$i}"] = (string)$v;
    }
    return [implode(', ', $names), $binds];
}

/** "YYYY-MM-DD HH24:MI:SS" (DB time) -> seconds; the DB's own clock, so only differences count. */
function lrTs(string $ts): int
{
    return (int)strtotime($ts . ' UTC');
}

/**
 * Device type, operating system and browser from a User-Agent text:
 * ['device' => 'Desktop', 'os' => 'Windows 10/11', 'browser' => 'Chrome 131', 'text' => 'Desktop · Windows 10/11 · Chrome 131'].
 * Only what browsers say about themselves (Windows 11 reports itself as Windows 10).
 */
function lrDevice(string $ua): array
{
    $ua = trim($ua);
    if ($ua === '') {
        return ['device' => '', 'os' => '', 'browser' => '', 'text' => ''];
    }
    $v = fn(string $re) => preg_match($re, $ua, $m) ? $m[1] : '';

    // Device
    if (preg_match('/iPad|Tablet|PlayBook|Silk|Kindle/i', $ua) || (stripos($ua, 'Android') !== false && stripos($ua, 'Mobile') === false)) {
        $device = 'Tablet';
    } elseif (preg_match('/Mobi|iPhone|iPod|Android|Windows Phone/i', $ua)) {
        $device = 'Mobile';
    } else {
        $device = 'Desktop';
    }

    // Operating system
    $nt = ['10.0' => '10/11', '6.3' => '8.1', '6.2' => '8', '6.1' => '7', '6.0' => 'Vista', '5.1' => 'XP'];
    if (($w = $v('/Windows NT (\d+\.\d+)/')) !== '') {
        $os = 'Windows ' . ($nt[$w] ?? $w);
    } elseif (($a = $v('/Android (\d+(?:\.\d+)?)/')) !== '' || stripos($ua, 'Android') !== false) {
        $os = trim('Android ' . $a);
    } elseif (($i = $v('/(?:iPhone|CPU) OS (\d+)[_.]/')) !== '') {
        $os = (stripos($ua, 'iPad') !== false ? 'iPadOS ' : 'iOS ') . $i;
    } elseif (($mac = $v('/Mac OS X (\d+[._]\d+)/')) !== '') {
        $os = 'macOS ' . str_replace('_', '.', $mac);
    } elseif (stripos($ua, 'CrOS') !== false) {
        $os = 'ChromeOS';
    } elseif (stripos($ua, 'Linux') !== false) {
        $os = 'Linux';
    } else {
        $os = 'Other';
    }

    // Browser (the order matters: Edge, Opera and Samsung Internet also say "Chrome")
    $browsers = [
        ['/Edg(?:e|A|iOS)?\/(\d+)/', 'Edge'],
        ['/(?:OPR|Opera)\/(\d+)/', 'Opera'],
        ['/SamsungBrowser\/(\d+)/', 'Samsung Internet'],
        ['/(?:Firefox|FxiOS)\/(\d+)/', 'Firefox'],
        ['/CriOS\/(\d+)/', 'Chrome'],
        ['/Chrome\/(\d+)/', 'Chrome'],
        ['/Version\/(\d+)[.\d]* .*Safari\//', 'Safari'],
    ];
    $browser = 'Other';
    foreach ($browsers as [$re, $name]) {
        if (($ver = $v($re)) !== '') {
            $browser = "$name $ver";
            break;
        }
    }
    if (preg_match('/; wv\)/', $ua)) {
        $browser .= ' (in an app)';
    }

    return ['device' => $device, 'os' => $os, 'browser' => $browser, 'text' => "$device · $os · $browser"];
}

/**
 * log id => lrDevice() for the given SDL_USER_LOGIN_LOG ids (SDL_USER_LOGIN_DEVICE).
 * null when that table does not exist yet (sql/sdlusers/2026-12-20_login_log_device.sql).
 */
function lrDevices($con, array $ids): ?array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
    $out = [];
    foreach (array_chunk($ids, 900) as $chunk) {
        [$in, $binds] = lrInList($chunk, 'd');
        $stmt = @oci_parse($con, "SELECT LOG_ID, USER_AGENT FROM SDLUSERS.SDL_USER_LOGIN_DEVICE WHERE LOG_ID IN ($in)");
        foreach ($binds as $name => $value) {
            oci_bind_by_name($stmt, $name, $binds[$name]);
        }
        if (!@oci_execute($stmt, OCI_NO_AUTO_COMMIT)) {
            $err = oci_error($stmt);
            if ((int)($err['code'] ?? 0) === 942) {
                return null; // not created yet
            }
            throw new RuntimeException($err['message'] ?? 'The login device query failed.');
        }
        while ($r = oci_fetch_assoc($stmt)) {
            $out[(int)$r['LOG_ID']] = lrDevice((string)$r['USER_AGENT']);
        }
        oci_free_statement($stmt);
    }
    if (!$ids) {
        // Nothing to look up: still tell whether the table exists.
        $stmt = @oci_parse($con, "SELECT 1 FROM SDLUSERS.SDL_USER_LOGIN_DEVICE WHERE ROWNUM = 1");
        if (!@oci_execute($stmt, OCI_NO_AUTO_COMMIT)) {
            return null;
        }
    }
    return $out;
}

/**
 * Who is logged in to SDL Hub right now, from the sessions themselves (config/session.php):
 * the latest login of each employee is in the active-session folder (one file per employee,
 * holding the session ID), and that PHP session holds last_activity and portal_current.
 * Online = the session still exists and was used within SESSION_IDLE_TIMEOUT. Exact, unlike
 * the log, where a closed browser has no logout until the user's next login.
 * Login time, IP and device: the employee's latest login row (Y) in the log.
 */
function lrOnlineNow($logCon, string $hubStartDay): array
{
    $now = time();
    // Shown in the database's clock (like every other time in this report); PHP may run in UTC.
    $dbNow = lrTs((string)(lrRows($logCon, "SELECT TO_CHAR(SYSDATE, 'YYYY-MM-DD HH24:MI:SS') AS TS FROM DUAL")[0]['TS'] ?? ''));
    $shift = $dbNow > 0 ? $dbNow - $now : 0;
    $online = [];
    $dir = dirname(activeSessionFile('_'));
    foreach (glob($dir . '/*') ?: [] as $file) {
        $empCode = basename($file);
        $sessionId = trim((string)@file_get_contents($file));
        $info = $sessionId !== '' ? readSessionFile($sessionId, $empCode) : null;
        if ($info === null || $info['last_activity'] <= 0 || $now - $info['last_activity'] >= SESSION_IDLE_TIMEOUT) {
            continue;
        }
        $data = (string)@file_get_contents($info['file']);
        $portal = preg_match('/(?:^|;|})portal_current\|s:\d+:"([a-z]*)"/', $data, $m) ? $m[1] : '';
        $online[$empCode] = [
            'empCode'     => $empCode,
            'portal'      => isset(LR_PORTALS[$portal]) ? $portal : 'none',
            'idleSeconds' => $now - $info['last_activity'],
            'lastActive'  => gmdate('d-M-Y H:i', $info['last_activity'] + $shift),
        ];
    }

    $codes = array_keys($online);
    $people = [];
    $logins = [];
    foreach (array_chunk($codes, 900) as $chunk) {
        [$in, $binds] = lrInList($chunk, 'e');
        foreach (lrRows($GLOBALS['sql___func___con'], "
            SELECT TRIM(E.EMP_CODE) AS EMP_CODE, TRIM(E.EMP_FNAME || ' ' || E.EMP_LNAME) AS EMP_NAME, D.DEPT_DESC
              FROM EPT_BCS_EMPLOYEE E
              LEFT JOIN EPT_HR_EMP_OFFICE_DET O
                     ON O.EMP_CODE = E.EMP_CODE
                    AND SYSDATE BETWEEN O.EFFEC_FROM AND NVL(O.EFFEC_TO, DATE '3000-01-01')
              LEFT JOIN EPT_HR_DEPARTMENT D ON D.DEPT_ID = O.DEPT_ID
             WHERE TRIM(E.EMP_CODE) IN ($in)", $binds) as $p) {
            $people[lrText($p['EMP_CODE'])] ??= [ucwords(mb_strtolower(lrText($p['EMP_NAME']))), lrText($p['DEPT_DESC'])];
        }
        // Latest SDL Hub login of each (the one this session started with)
        foreach (lrRows($logCon, "
            SELECT TRIM(L.EMP_CODE) AS EMP_CODE,
                   MAX(L.ID) KEEP (DENSE_RANK LAST ORDER BY L.ATTEMPT_ON, L.ID) AS ID,
                   MAX(L.IP_ADDR) KEEP (DENSE_RANK LAST ORDER BY L.ATTEMPT_ON, L.ID) AS IP_ADDR,
                   TO_CHAR(MAX(L.ATTEMPT_ON), 'DD-Mon-YYYY HH24:MI') AS LOGIN_ON,
                   TO_CHAR(MAX(L.ATTEMPT_ON), 'YYYYMMDDHH24MISS') AS LOGIN_SORT,
                   ROUND((SYSDATE - MAX(L.ATTEMPT_ON)) * 86400) AS SECONDS_AGO
              FROM SDLUSERS.SDL_USER_LOGIN_LOG L
             WHERE L.ISSUCCESS = 'Y' AND L.APP_ID = '" . LR_DEFAULT_APP . "'
               AND L.ATTEMPT_ON >= TO_DATE(:p_hub, 'YYYY-MM-DD')
               AND TRIM(L.EMP_CODE) IN ($in)
             GROUP BY TRIM(L.EMP_CODE)", $binds + [':p_hub' => $hubStartDay !== '' ? $hubStartDay : '9999-12-31']) as $r) {
            $logins[lrText($r['EMP_CODE'])] = $r;
        }
    }
    $devices = lrDevices($logCon, array_column($logins, 'ID'));

    $byPortal = array_fill_keys(array_keys(LR_PORTALS), 0);
    $users = [];
    foreach ($online as $code => $u) {
        $l = $logins[$code] ?? null;
        $d = $l ? ($devices[(int)$l['ID']] ?? null) : null;
        $byPortal[$u['portal']]++;
        $users[] = $u + [
            'empName'    => $people[$code][0] ?? '',
            'department' => $people[$code][1] ?? '',
            'loginOn'    => $l ? lrText($l['LOGIN_ON']) : '',
            'loggedIn'   => $l ? lrDuration(max(0, (int)$l['SECONDS_AGO'])) : '',
            'loginSort'  => $l ? (string)$l['LOGIN_SORT'] : '',
            'ip'         => $l ? lrIp($l['IP_ADDR']) : '',
            'device'     => $d['device'] ?? '',
            'os'         => $d['os'] ?? '',
            'browser'    => $d['browser'] ?? '',
        ];
    }
    // Most recently active first
    usort($users, fn($a, $b) => $a['idleSeconds'] <=> $b['idleSeconds'] ?: strcmp($a['empName'], $b['empName']));

    return [
        'asOf'        => gmdate('d-M-Y H:i:s', $now + $shift),
        'idleMinutes' => intdiv(SESSION_IDLE_TIMEOUT, 60),
        'count'       => count($users),
        'activeNow'   => count(array_filter($users, fn($u) => $u['idleSeconds'] < 300)),
        'byPortal'    => $byPortal,
        'portals'     => LR_PORTALS,
        'hasDevices'  => $devices !== null,
        'users'       => $users,
    ];
}

/** "2h 05m" / "12m" / "<1m". */
function lrDuration(?int $seconds): string
{
    if ($seconds === null) return '';
    $m = intdiv(max(0, $seconds), 60);
    if ($m === 0) return '<1m';
    return $m >= 60 ? sprintf('%dh %02dm', intdiv($m, 60), $m % 60) : "{$m}m";
}

try {
    $logCon = db_login();
    if (!$logCon) {
        throw new RuntimeException("SDLUSERS connection failed.");
    }

    // SDL Hub's first entry (see the top of this file); null: none yet.
    $hubRow = lrRows($logCon, "
        SELECT TO_CHAR(MIN(ATTEMPT_ON), 'YYYY-MM-DD HH24:MI:SS') AS TS
          FROM SDLUSERS.SDL_USER_LOGIN_LOG
         WHERE APP_ID = '" . LR_DEFAULT_APP . "' AND ISSUCCESS IN ('O', 'C')");
    $hubStartTs = (string)($hubRow[0]['TS'] ?? '');
    // The day it started: its logins of that day count from midnight (the first logout came
    // after the first login).
    $hubStartDay = $hubStartTs !== '' ? substr($hubStartTs, 0, 10) : '';
    $hubStartText = $hubStartDay !== '' ? DateTimeImmutable::createFromFormat('!Y-m-d', $hubStartDay)->format('d-M-Y') : '';

    if (!empty($_GET['options'])) {
        header('Content-Type: application/json');
        apiResponse(true, "OK", [
            'hubStart'   => $hubStartDay,
            'statuses'   => [
                ['value' => 'ALL', 'label' => 'All'],
                ['value' => 'Y', 'label' => 'Logins'],
                ['value' => 'FAILED', 'label' => 'Failed attempts'],
                ['value' => 'S', 'label' => 'Portal opened'],
                ['value' => 'END', 'label' => 'Logouts / time-outs'],
                ['value' => 'R', 'label' => 'Password resets'],
            ],
            'portals'    => LR_PORTALS,
            'maxDays'    => LR_MAX_DAYS,
        ]);
    }

    /* ---------------- online now (?online=1) ---------------- */
    if (!empty($_GET['online'])) {
        header('Content-Type: application/json');
        header('Cache-Control: no-store');
        apiResponse(true, "Online users loaded.", lrOnlineNow($logCon, $hubStartDay));
    }

    /* ---------------- filters ---------------- */
    $errors = [];
    $from = lrDate(trim((string)($_GET['from'] ?? '')));
    $to = lrDate(trim((string)($_GET['to'] ?? '')));
    if (!$from) $errors['from'] = "Please select the From Date.";
    if (!$to) $errors['to'] = "Please select the To Date.";
    if ($from && $to && $from > $to) $errors['to'] = "To Date cannot be before From Date.";
    if ($from && $to && $from <= $to && $from->diff($to)->days + 1 > LR_MAX_DAYS) {
        $errors['to'] = "Please choose at most " . LR_MAX_DAYS . " days.";
    }

    $status = strtoupper(trim((string)($_GET['status'] ?? 'ALL')));
    if ($status !== 'ALL' && !isset(LR_STATUS_FILTER[$status])) {
        $errors['status'] = "Please select a valid status.";
    }

    $empText = trim(preg_replace('/\s+/u', ' ', (string)($_GET['emp'] ?? '')));
    if (mb_strlen($empText) > 60) {
        $errors['emp'] = "Enter at most 60 characters.";
    } elseif ($empText !== '' && !ctype_digit($empText) && mb_strlen($empText) < 2) {
        $errors['emp'] = "Enter an employee code or at least 2 letters of the name.";
    }

    if ($errors) {
        header('Content-Type: application/json');
        apiResponse(false, reset($errors), null, 400, $errors);
    }

    /* ---------------- employees (ePortal schema) ---------------- */
    // Every employee (also those who left: the log has them), with the current department.
    $people = [];
    foreach (lrRows($GLOBALS['sql___func___con'], "
        SELECT TRIM(E.EMP_CODE) AS EMP_CODE, TRIM(E.EMP_FNAME || ' ' || E.EMP_LNAME) AS EMP_NAME,
               E.STATUS, D.DEPT_DESC
          FROM EPT_BCS_EMPLOYEE E
          LEFT JOIN EPT_HR_EMP_OFFICE_DET O
                 ON O.EMP_CODE = E.EMP_CODE
                AND SYSDATE BETWEEN O.EFFEC_FROM AND NVL(O.EFFEC_TO, DATE '3000-01-01')
          LEFT JOIN EPT_HR_DEPARTMENT D ON D.DEPT_ID = O.DEPT_ID") as $p) {
        $code = lrText($p['EMP_CODE']);
        if ($code === '' || isset($people[$code])) continue;
        $people[$code] = [
            'name'   => ucwords(mb_strtolower(lrText($p['EMP_NAME']))),
            'dept'   => lrText($p['DEPT_DESC']),
            'active' => $p['STATUS'] === 'A',
        ];
    }
    $person = fn(string $code) => $people[$code] ?? ['name' => '', 'dept' => '', 'active' => false];

    // Employee filter: a code (also one that is not in the employee table), or part of a name.
    $empCodes = null;
    if ($empText !== '') {
        if (ctype_digit($empText)) {
            $empCodes = [$empText];
        } else {
            $needle = mb_strtoupper($empText);
            $empCodes = [];
            foreach ($people as $code => $p) {
                if (mb_strpos(mb_strtoupper($p['name']), $needle) !== false) $empCodes[] = (string)$code;
            }
            $err = !$empCodes ? "No employee name contains \"$empText\"."
                : (count($empCodes) > LR_MAX_NAME_MATCHES ? "Too many names match: type more of the name." : '');
            if ($err !== '') {
                header('Content-Type: application/json');
                apiResponse(false, $err, null, 400, ['emp' => $err]);
            }
        }
    }

    $export = !empty($_GET['export']);
    $limit = $export ? LR_MAX_ROWS_EXPORT : LR_MAX_ROWS;

    /* ---------------- log (SDLUSERS schema) ---------------- */
    $rangeBinds = [':p_from' => $from->format('Y-m-d'), ':p_to' => $to->format('Y-m-d')];
    $empSql = '';
    $empBinds = [];
    if ($empCodes !== null) {
        [$in, $empBinds] = lrInList($empCodes, 'e');
        $empSql = " AND TRIM(L.EMP_CODE) IN ($in)";
    }
    // From SDL Hub's first day on (nothing before it, or nothing at all when it has no entry yet).
    $rangeBinds[':p_hub'] = $hubStartDay !== '' ? $hubStartDay : '9999-12-31';
    $range = "L.ATTEMPT_ON >= TO_DATE(:p_from, 'YYYY-MM-DD') AND L.ATTEMPT_ON < TO_DATE(:p_to, 'YYYY-MM-DD') + 1
              AND L.ATTEMPT_ON >= TO_DATE(:p_hub, 'YYYY-MM-DD')";

    // SDL Hub rows: APP_ID 4, and the portals opened in it (S rows carry the portal's APP_ID).
    $appSql = " AND (L.APP_ID = '" . LR_DEFAULT_APP . "' OR L.ISSUCCESS = 'S')";
    $appBinds = [];

    /* ---- sessions: SDL Hub logins in the range, with what followed them ---- */
    $sessions = [];
    $sessionsTotal = 0;
    $perEmpTime = []; // code -> [sessions, seconds, portal => seconds]
    $portalTotals = array_fill_keys(array_keys(LR_PORTALS), 0);
    $sessionSeconds = 0;
    $closedSessions = 0;
    {
        $rows = lrRows($logCon, "
            SELECT TRIM(L.EMP_CODE) AS EMP_CODE, L.ID, L.ISSUCCESS, L.APP_ID, L.IP_ADDR,
                   TO_CHAR(L.ATTEMPT_ON, 'YYYY-MM-DD HH24:MI:SS') AS TS
              FROM SDLUSERS.SDL_USER_LOGIN_LOG L
             WHERE L.ATTEMPT_ON >= TO_DATE(:p_from, 'YYYY-MM-DD')
               AND L.ATTEMPT_ON >= TO_DATE(:p_hub, 'YYYY-MM-DD')
               AND L.ATTEMPT_ON < TO_DATE(:p_to, 'YYYY-MM-DD') + 1 + " . LR_SESSION_TAIL_DAYS . "
               AND ((L.APP_ID = '" . LR_DEFAULT_APP . "' AND L.ISSUCCESS IN ('Y', 'O', 'T')) OR L.ISSUCCESS = 'S')
               AND L.EMP_CODE IS NOT NULL $empSql
             ORDER BY TRIM(L.EMP_CODE), L.ATTEMPT_ON, L.ID", $rangeBinds + $empBinds);

        $toEnd = lrTs($to->format('Y-m-d') . ' 23:59:59');
        $cur = null;
        $finish = function (?array $s, ?array $end, string $noEnd = 'open') use (&$sessions, &$perEmpTime, &$portalTotals, &$sessionSeconds, &$closedSessions, $toEnd, $person) {
            if ($s === null || $s['start'] > $toEnd) return; // only logins in the range
            $endTs = $end ? lrTs($end['TS']) : null;
            // Portal time: each S row until the next one or the end; before the first S, none.
            $split = array_fill_keys(array_keys(LR_PORTALS), 0);
            $path = [];
            if ($endTs !== null) {
                if (!$s['visits']) {
                    $split['none'] = $endTs - $s['start'];
                } else {
                    foreach ($s['visits'] as $i => $v) {
                        $until = $s['visits'][$i + 1]['at'] ?? $endTs;
                        $secs = max(0, $until - $v['at']);
                        $split[$v['portal']] += $secs;
                        $path[] = ['portal' => $v['portal'], 'at' => gmdate('h:i A', $v['at']), 'seconds' => $secs, 'duration' => lrDuration($secs)];
                    }
                    // The moments between the login and the first portal: to that portal.
                    $split[$s['visits'][0]['portal']] += max(0, $s['visits'][0]['at'] - $s['start']);
                }
            } else {
                foreach ($s['visits'] as $v) {
                    $path[] = ['portal' => $v['portal'], 'at' => gmdate('h:i A', $v['at']), 'seconds' => null, 'duration' => ''];
                }
            }
            $secs = $endTs !== null ? max(0, $endTs - $s['start']) : null;
            $p = $person($s['emp']);
            $sessions[] = [
                'id'         => $s['id'],
                'empCode'    => $s['emp'],
                'empName'    => $p['name'],
                'department' => $p['dept'],
                'active'     => $p['active'],
                'loginOn'    => gmdate('d-M-Y h:i A', $s['start']),
                'loginSort'  => gmdate('Y-m-d H:i:s', $s['start']),
                'ip'         => $s['ip'],
                'endOn'      => $endTs !== null ? gmdate(gmdate('Y-m-d', $endTs) === gmdate('Y-m-d', $s['start']) ? 'h:i A' : 'd-M-Y h:i A', $endTs) : '',
                // logout | timeout | open (no end yet: in use, or the browser was closed)
                // | unclosed (older data: the next login came without an end row)
                'endType'    => $end === null ? $noEnd : ($end['ISSUCCESS'] === 'T' ? 'timeout' : 'logout'),
                'seconds'    => $secs,
                'duration'   => lrDuration($secs),
                'portals'    => $split,
                'path'       => $path,
            ];
            if ($secs !== null) {
                $sessionSeconds += $secs;
                $closedSessions++;
                foreach ($split as $k => $v) $portalTotals[$k] += $v;
            }
            $t = &$perEmpTime[$s['emp']];
            $t ??= ['sessions' => 0, 'seconds' => 0, 'portals' => array_fill_keys(array_keys(LR_PORTALS), 0)];
            $t['sessions']++;
            if ($secs !== null) {
                $t['seconds'] += $secs;
                foreach ($split as $k => $v) $t['portals'][$k] += $v;
            }
            unset($t);
        };

        $prevEmp = null;
        foreach ($rows as $r) {
            $emp = lrText($r['EMP_CODE']);
            if ($emp !== $prevEmp) {
                $finish($cur, null);
                $cur = null;
                $prevEmp = $emp;
            }
            $st = (string)$r['ISSUCCESS'];
            $ts = lrTs($r['TS']);
            if ($st === 'Y') {
                // A login while a session is open: that session has no end row (older data,
                // before idle logouts were logged); its time is not known.
                if ($cur !== null) $finish($cur, null, 'unclosed');
                $cur = ['id' => (int)$r['ID'], 'emp' => $emp, 'start' => $ts, 'ip' => lrIp($r['IP_ADDR']), 'visits' => []];
            } elseif ($cur === null) {
                continue; // S / O / T of a session that started before the range
            } elseif ($st === 'S') {
                $portal = LR_APP_PORTAL[(string)$r['APP_ID']] ?? null;
                $last = end($cur['visits']);
                if ($portal && (!$last || $last['portal'] !== $portal)) {
                    $cur['visits'][] = ['portal' => $portal, 'at' => $ts];
                }
            } else { // O / T
                $finish($cur, $r);
                $cur = null;
            }
        }
        $finish($cur, null);

        usort($sessions, fn($a, $b) => strcmp($b['loginSort'], $a['loginSort']) ?: $b['id'] <=> $a['id']);
        $sessionsTotal = count($sessions);
        $sessions = array_slice($sessions, 0, $limit);
    }

    /* ---- by employee ---- */
    $byEmp = lrRows($logCon, "
        SELECT TRIM(L.EMP_CODE) AS EMP_CODE,
               SUM(CASE WHEN L.ISSUCCESS = 'Y' THEN 1 ELSE 0 END) AS LOGINS,
               SUM(CASE WHEN L.ISSUCCESS IN ('N', 'C') THEN 1 ELSE 0 END) AS FAILED,
               SUM(CASE WHEN L.ISSUCCESS = 'R' THEN 1 ELSE 0 END) AS RESETS,
               COUNT(DISTINCT CASE WHEN L.ISSUCCESS = 'Y' THEN TRUNC(L.ATTEMPT_ON) END) AS DAYS,
               TO_CHAR(MAX(CASE WHEN L.ISSUCCESS = 'Y' THEN L.ATTEMPT_ON END), 'DD-Mon-YYYY HH:MI AM') AS LAST_LOGIN,
               TO_CHAR(MAX(CASE WHEN L.ISSUCCESS = 'Y' THEN L.ATTEMPT_ON END), 'YYYY-MM-DD HH24:MI:SS') AS LAST_LOGIN_SORT,
               MAX(CASE WHEN L.ISSUCCESS = 'Y' THEN L.ID END) AS LAST_ID,
               MAX(CASE WHEN L.ISSUCCESS = 'Y' THEN L.IP_ADDR END)
                   KEEP (DENSE_RANK LAST ORDER BY CASE WHEN L.ISSUCCESS = 'Y' THEN L.ATTEMPT_ON END NULLS FIRST) AS LAST_IP,
               TO_CHAR(MAX(CASE WHEN L.ISSUCCESS IN ('N', 'C') THEN L.ATTEMPT_ON END), 'DD-Mon-YYYY HH:MI AM') AS LAST_FAILED
          FROM SDLUSERS.SDL_USER_LOGIN_LOG L
         WHERE $range AND L.EMP_CODE IS NOT NULL $appSql $empSql
         GROUP BY TRIM(L.EMP_CODE)", $rangeBinds + $appBinds + $empBinds);

    $employees = [];
    $totals = ['users' => 0, 'logins' => 0, 'failed' => 0, 'resets' => 0, 'entries' => 0,
               'sessions' => $sessionsTotal, 'seconds' => $sessionSeconds,
               'avgSeconds' => $closedSessions ? intdiv($sessionSeconds, $closedSessions) : 0,
               'portals' => $portalTotals];
    $loggedIn = [];
    foreach ($byEmp as $r) {
        $code = lrText($r['EMP_CODE']);
        $p = $person($code);
        $t = $perEmpTime[$code] ?? ['sessions' => 0, 'seconds' => 0, 'portals' => array_fill_keys(array_keys(LR_PORTALS), 0)];
        $row = [
            'empCode'       => $code,
            'empName'       => $p['name'],
            'department'    => $p['dept'],
            'active'        => $p['active'],
            'logins'        => (int)$r['LOGINS'],
            'failed'        => (int)$r['FAILED'],
            'resets'        => (int)$r['RESETS'],
            'days'          => (int)$r['DAYS'],
            'lastLogin'     => (string)($r['LAST_LOGIN'] ?? ''),
            'lastLoginSort' => (string)($r['LAST_LOGIN_SORT'] ?? ''),
            'lastIp'        => lrIp($r['LAST_IP']),
            'lastId'        => (int)($r['LAST_ID'] ?? 0),
            'lastFailed'    => (string)($r['LAST_FAILED'] ?? ''),
            'seconds'       => $t['seconds'],
            'timeUsed'      => $t['seconds'] ? lrDuration($t['seconds']) : '',
            'portals'       => $t['portals'],
        ];
        $employees[] = $row;
        if ($row['logins'] > 0) {
            $totals['users']++;
            $loggedIn[$code] = true;
        }
        $totals['logins'] += $row['logins'];
        $totals['failed'] += $row['failed'];
        $totals['resets'] += $row['resets'];
    }
    usort($employees, fn($a, $b) => $b['seconds'] <=> $a['seconds'] ?: $b['logins'] <=> $a['logins'] ?: strcmp($a['empCode'], $b['empCode']));

    /* ---- every entry, latest first (the status filter applies here) ---- */
    $statusSql = '';
    $statusBinds = [];
    if ($status !== 'ALL') {
        [$in, $statusBinds] = lrInList(LR_STATUS_FILTER[$status], 's');
        $statusSql = " AND L.ISSUCCESS IN ($in)";
    }
    $attemptBinds = $rangeBinds + $appBinds + $empBinds + $statusBinds;
    $attemptWhere = "$range $appSql $empSql $statusSql";
    $countRow = lrRows($logCon, "SELECT COUNT(*) AS N FROM SDLUSERS.SDL_USER_LOGIN_LOG L WHERE $attemptWhere", $attemptBinds);
    $attemptsTotal = (int)($countRow[0]['N'] ?? 0);
    $totals['entries'] = $attemptsTotal;

    $attempts = [];
    foreach (lrRows($logCon, "
        SELECT * FROM (
            SELECT L.ID, TRIM(L.EMP_CODE) AS EMP_CODE, L.ISSUCCESS, L.IP_ADDR, L.APP_ID,
                   TO_CHAR(L.ATTEMPT_ON, 'DD-Mon-YYYY') AS DAY_TEXT,
                   TO_CHAR(L.ATTEMPT_ON, 'HH:MI:SS AM') AS TIME_TEXT
              FROM SDLUSERS.SDL_USER_LOGIN_LOG L
             WHERE $attemptWhere
             ORDER BY L.ATTEMPT_ON DESC, L.ID DESC)
         WHERE ROWNUM <= $limit", $attemptBinds) as $r) {
        $code = lrText($r['EMP_CODE']);
        $st = (string)$r['ISSUCCESS'];
        $appId = (string)$r['APP_ID'];
        $p = $person($code);
        $statusText = LR_STATUS[$st] ?? ($st !== '' ? $st : '-');
        if ($st === 'S') {
            $statusText = 'Opened ' . (LR_PORTALS[LR_APP_PORTAL[$appId] ?? ''] ?? "app $appId");
        }
        $attempts[] = [
            'id'         => (int)$r['ID'],
            'empCode'    => $code,
            'empName'    => $p['name'],
            'department' => $p['dept'],
            'date'       => $r['DAY_TEXT'],
            'time'       => $r['TIME_TEXT'],
            'status'     => $st,
            'statusText' => $statusText,
            'ip'         => lrIp($r['IP_ADDR']),
        ];
    }

    /* ---- active employees without a login to this app in the range ---- */
    $notLoggedIn = null;
    if ($empCodes === null) {
        $lastEver = [];
        foreach (lrRows($logCon, "
            SELECT TRIM(EMP_CODE) AS EMP_CODE, TO_CHAR(MAX(ATTEMPT_ON), 'DD-Mon-YYYY') AS LAST_ON,
                   TO_CHAR(MAX(ATTEMPT_ON), 'YYYY-MM-DD') AS LAST_SORT
              FROM SDLUSERS.SDL_USER_LOGIN_LOG
             WHERE APP_ID = '" . LR_DEFAULT_APP . "' AND ISSUCCESS = 'Y'
               AND ATTEMPT_ON >= TO_DATE(:p_hub, 'YYYY-MM-DD')
             GROUP BY TRIM(EMP_CODE)", [':p_hub' => $rangeBinds[':p_hub']]) as $r) {
            $lastEver[lrText($r['EMP_CODE'])] = [$r['LAST_ON'], $r['LAST_SORT']];
        }
        $notLoggedIn = [];
        foreach ($people as $code => $p) {
            if (!$p['active'] || isset($loggedIn[$code])) continue;
            $notLoggedIn[] = [
                'empCode'       => (string)$code,
                'empName'       => $p['name'],
                'department'    => $p['dept'],
                'lastLogin'     => $lastEver[$code][0] ?? '',
                'lastLoginSort' => $lastEver[$code][1] ?? '',
            ];
        }
        // Never logged in first, then the longest ago.
        usort($notLoggedIn, fn($a, $b) => strcmp($a['lastLoginSort'], $b['lastLoginSort']) ?: strcmp($a['empName'], $b['empName']));
    }

    /* ---- device and browser (SDL_USER_LOGIN_DEVICE; null: table not created yet) ---- */
    $devices = lrDevices($logCon, array_merge(
        array_column($sessions, 'id'),
        array_column(array_filter($attempts, fn($a) => in_array($a['status'], ['Y', 'N', 'C', 'R'], true)), 'id'),
        array_column($employees, 'lastId')
    ));
    $deviceOf = fn(int $id) => $devices[$id] ?? ['device' => '', 'os' => '', 'browser' => '', 'text' => ''];
    foreach ($sessions as &$x) {
        $d = $deviceOf($x['id']);
        $x['device'] = $d['device'];
        $x['os'] = $d['os'];
        $x['browser'] = $d['browser'];
    }
    unset($x);
    foreach ($attempts as &$x) {
        $x['device'] = $deviceOf($x['id'])['text'];
    }
    unset($x);
    foreach ($employees as &$x) {
        $x['lastDevice'] = $deviceOf($x['lastId'])['text'];
    }
    unset($x);

    if (!$export) {
        header('Content-Type: application/json');
        apiResponse(true, "Login report loaded.", [
            'from'          => $from->format('Y-m-d'),
            'to'            => $to->format('Y-m-d'),
            'hubStart'      => $hubStartDay,
            'hubStartText'  => $hubStartText,
            // The chosen dates start before SDL Hub's first day: those days have no data here.
            'beforeHub'     => $hubStartDay === '' || $from->format('Y-m-d') < $hubStartDay,
            'totals'        => $totals,
            'sessions'      => $sessions,
            'sessionsTotal' => $sessionsTotal,
            'sessionsCut'   => $sessionsTotal > count($sessions),
            'employees'     => $employees,
            'attempts'      => $attempts,
            'attemptsTotal' => $attemptsTotal,
            'attemptsCut'   => $attemptsTotal > count($attempts),
            'notLoggedIn'   => $notLoggedIn,
            'activeCount'   => count(array_filter($people, fn($p) => $p['active'])),
            // false until sql/sdlusers/2026-12-20_login_log_device.sql is run
            'hasDevices'    => $devices !== null,
        ]);
    }

    /* ---------------- Excel ---------------- */
    require_once __DIR__ . '/../../../vendor/autoload.php';
    $book = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
    $str = \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING;
    $mins = fn($s) => $s === null ? '' : round($s / 60, 1);
    $endText = ['logout' => 'Logged out', 'timeout' => 'Timed out', 'open' => 'Open', 'unclosed' => 'Not closed'];
    $sheets = [];

    {
        $sh = $book->getActiveSheet();
        $sh->setTitle('Sessions');
        $sh->fromArray(['Emp Code', 'Name', 'Department', 'Login', 'IP Address', 'Device', 'Operating System', 'Browser', 'Ended', 'How', 'Time Used',
            'ePortal (min)', 'EPP (min)', 'SFM (min)', 'HRMS (min)', 'Not Recorded (min)', 'Portals Opened'], null, 'A1');
        $row = 2;
        foreach ($sessions as $s) {
            $sh->fromArray([$s['empCode'], $s['empName'], $s['department'], $s['loginOn'], $s['ip'],
                $s['device'], $s['os'], $s['browser'], $s['endOn'],
                $endText[$s['endType']], $s['duration'],
                $s['seconds'] === null ? '' : $mins($s['portals']['eportal']), $s['seconds'] === null ? '' : $mins($s['portals']['epp']),
                $s['seconds'] === null ? '' : $mins($s['portals']['sfm']), $s['seconds'] === null ? '' : $mins($s['portals']['hrms']),
                $s['seconds'] === null ? '' : $mins($s['portals']['none']),
                implode(' > ', array_map(fn($v) => LR_PORTALS[$v['portal']] . ' ' . $v['at'] . ($v['duration'] !== '' ? " ({$v['duration']})" : ''), $s['path']))], null, "A$row");
            $sh->getCell("A$row")->setValueExplicit($s['empCode'], $str);
            $row++;
        }
        $sheets[] = $sh;
        $sheet = $book->createSheet();
    }

    $sheet->setTitle('By Employee');
    $sheet->fromArray(['Emp Code', 'Name', 'Department', 'Logins', 'Days Logged In', 'Time Used', 'ePortal (min)',
        'EPP (min)', 'SFM (min)', 'HRMS (min)', 'Failed Attempts', 'Password Resets', 'Last Login', 'Last Login IP',
        'Last Login Device', 'Last Failed Attempt', 'Left'], null, 'A1');
    $row = 2;
    foreach ($employees as $e) {
        $sheet->fromArray([$e['empCode'], $e['empName'], $e['department'], $e['logins'], $e['days'], $e['timeUsed'],
            $mins($e['portals']['eportal']), $mins($e['portals']['epp']), $mins($e['portals']['sfm']), $mins($e['portals']['hrms']),
            $e['failed'], $e['resets'], $e['lastLogin'], $e['lastIp'], $e['lastDevice'], $e['lastFailed'],
            $e['empName'] !== '' && !$e['active'] ? 'Yes' : ''], null, "A$row");
        $sheet->getCell("A$row")->setValueExplicit($e['empCode'], $str);
        $row++;
    }
    $sheets[] = $sheet;

    $sheet2 = $book->createSheet();
    $sheet2->setTitle('Entries');
    $sheet2->fromArray(['Date', 'Time', 'Emp Code', 'Name', 'Department', 'Status', 'IP Address', 'Device'], null, 'A1');
    $row = 2;
    foreach ($attempts as $a) {
        $sheet2->fromArray([$a['date'], $a['time'], $a['empCode'], $a['empName'], $a['department'],
            $a['statusText'], $a['ip'], $a['device']], null, "A$row");
        $sheet2->getCell("C$row")->setValueExplicit($a['empCode'], $str);
        $row++;
    }
    if ($attemptsTotal > count($attempts)) {
        $sheet2->setCellValue("A$row", "Only the latest " . count($attempts) . " of $attemptsTotal entries: choose a shorter range for the rest.");
    }
    $sheets[] = $sheet2;

    if ($notLoggedIn !== null) {
        $sheet3 = $book->createSheet();
        $sheet3->setTitle('Not Logged In');
        $sheet3->fromArray(['Emp Code', 'Name', 'Department', 'Last Login (ever)'], null, 'A1');
        $row = 2;
        foreach ($notLoggedIn as $n) {
            $sheet3->fromArray([$n['empCode'], $n['empName'], $n['department'], $n['lastLogin'] ?: 'Never'], null, "A$row");
            $sheet3->getCell("A$row")->setValueExplicit($n['empCode'], $str);
            $row++;
        }
        $sheets[] = $sheet3;
    }

    foreach ($sheets as $s) {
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
    $file = 'Login_Report_' . $from->format('d-M-Y') . '_to_' . $to->format('d-M-Y') . '.xlsx';
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $file . '"');
    header('Cache-Control: max-age=0');
    (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($book))->save('php://output');
    exit;

} catch (Throwable $e) {
    logOracleError(['message' => $e->getMessage(), 'file' => $e->getFile(), 'line' => $e->getLine()], 'loginReport.php');
    header('Content-Type: application/json');
    apiResponse(false, "Unable to load the login report.", null, 500);
}
