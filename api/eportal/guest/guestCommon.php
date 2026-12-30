<?php
/*
 * Maintenance > Guest Users (IT): ePortal logins for people outside the company.
 * See config/guest.php (what a guest can do) and sql/eportal/2026-12-30_guest_users.sql.
 *
 * A guest is written in two databases:
 *   ePortal   EPT_GUEST, EPT_EMP_PROFILE (a Guest profile)      the request's connection (moduleHead)
 *   SDLUSERS  SDL_USERS (login), SDL_APP_ACCESS (Employee Portal) db_login()
 * Both are written without commit; the login database is committed first, then the ePortal one.
 */

require_once __DIR__ . "/../common/moduleHead.php";   // session, CSRF, $data, $empCode
require_once __DIR__ . "/../../config/guest.php";

const GUEST_ROUTE = 'eportal/guest-users';   // EPT_SUBMENU.PROG_URL of the page
const GUEST_MAX_DAYS = 366;                  // longest a guest login can be valid at a time
const GUEST_NAME_MAX = 100;
const GUEST_ORG_MAX = 100;
const GUEST_EMAIL_MAX = 75;
const GUEST_PURPOSE_MAX = 500;

/** Ends the request unless the logged-in employee has Maintenance > Guest Users in their menu profile. */
function guestRequireAdmin(string $empCode): void
{
    $row = singRec(
        "SELECT 1 AS Y FROM DUAL
          WHERE EXISTS (SELECT 1
                          FROM EPT_PROFILE_MENU PM
                          JOIN EPT_EMP_PROFILE EP ON EP.PROFILE_ID = PM.PROFILE_ID
                          JOIN EPT_SUBMENU S ON S.ID = PM.SUB_MENU_ID
                         WHERE EP.EMP_CODE = :emp_code
                           AND LOWER(TRIM(S.PROG_URL)) = :route
                           AND S.STATUS = 'A')",
        [':emp_code' => $empCode, ':route' => GUEST_ROUTE]
    );
    if (empty($row['Y'])) {
        apiResponse(false, "You do not have access to Guest Users.", null, 403);
    }
}

/** Runs one statement on $conn without commit. False when it failed (logged). */
function guestExec($conn, string $sql, array $binds = []): bool
{
    $stmt = $conn ? oci_parse($conn, $sql) : false;
    if (!$stmt) {
        logOracleError(oci_error($conn ?: null) ?: ['message' => 'no connection'], $sql);
        return false;
    }
    foreach ($binds as $name => $value) {
        oci_bind_by_name($stmt, $name, $binds[$name]);
    }
    $ok = oci_execute($stmt, OCI_NO_AUTO_COMMIT);
    if (!$ok) {
        logOracleError(oci_error($stmt), $sql);
    }
    oci_free_statement($stmt);
    return $ok;
}

/** First row of a query on $conn (no commit), [] when none or failed. */
function guestFetch($conn, string $sql, array $binds = []): array
{
    $stmt = $conn ? oci_parse($conn, $sql) : false;
    if (!$stmt) {
        return [];
    }
    foreach ($binds as $name => $value) {
        oci_bind_by_name($stmt, $name, $binds[$name]);
    }
    if (!oci_execute($stmt, OCI_NO_AUTO_COMMIT)) {
        logOracleError(oci_error($stmt), $sql);
        oci_free_statement($stmt);
        return [];
    }
    $row = oci_fetch_assoc($stmt) ?: [];
    oci_free_statement($stmt);
    return $row;
}

/** A temporary password for a new guest or a reset: 10 characters with upper and lower case letters and digits. */
function guestTempPassword(): string
{
    $upper = 'ABCDEFGHJKLMNPQRSTUVWXYZ';
    $lower = 'abcdefghijkmnpqrstuvwxyz';
    $digit = '23456789';
    $all = $upper . $lower . $digit;
    $chars = [$upper[random_int(0, strlen($upper) - 1)], $lower[random_int(0, strlen($lower) - 1)], $digit[random_int(0, strlen($digit) - 1)]];
    while (count($chars) < 10) {
        $chars[] = $all[random_int(0, strlen($all) - 1)];
    }
    for ($i = count($chars) - 1; $i > 0; $i--) {   // shuffle with random_int
        $j = random_int(0, $i);
        [$chars[$i], $chars[$j]] = [$chars[$j], $chars[$i]];
    }
    return implode('', $chars);
}

/** Ends the request with field errors (shown under the fields). */
function guestFail(array $errors): void
{
    apiResponse(false, "Please correct the highlighted fields.", null, 400, $errors);
}

/** A YYYY-MM-DD date from the request, or '' when it is not one. */
function guestDate($value): string
{
    $value = trim((string)$value);
    $d = DateTime::createFromFormat('!Y-m-d', $value);
    return ($d && $d->format('Y-m-d') === $value) ? $value : '';
}

/* EPT_PROFILES rows that are guest profiles (GUEST_PROFILE_PREFIX), for use inside a WHERE clause. */
const GUEST_PROFILE_SQL = "SELECT PROFILE_ID FROM EPT_PROFILES WHERE UPPER(PROFILE_DESC) LIKE UPPER(:gp_prefix) || '%' AND STATUS = 'A'";

/**
 * The guest profiles IT can choose: [{value: profile id, label: name, pages: [page names a guest gets]}],
 * by name. Pages a guest can't use (e.g. Leave) are left out of pages, as they are left out of the menu.
 */
function guestProfiles(): array
{
    $profiles = [];
    foreach (array_map('plainRec', multiRec(
        "SELECT PROFILE_ID, PROFILE_DESC FROM EPT_PROFILES
          WHERE PROFILE_ID IN (" . GUEST_PROFILE_SQL . ")
          ORDER BY UPPER(PROFILE_DESC)", [':gp_prefix' => GUEST_PROFILE_PREFIX]
    ) ?: []) as $r) {
        $profiles[(string)$r['PROFILE_ID']] = ['value' => (string)$r['PROFILE_ID'], 'label' => trim((string)$r['PROFILE_DESC']), 'pages' => []];
    }
    if (!$profiles) {
        return [];
    }
    $order = array_flip(array_keys(GUEST_MODULES));
    $found = [];
    foreach (array_map('plainRec', multiRec(
        "SELECT DISTINCT PM.PROFILE_ID, S.LABEL, S.PROG_URL
           FROM EPT_PROFILE_MENU PM
           JOIN EPT_SUBMENU S ON S.ID = PM.SUB_MENU_ID AND S.STATUS = 'A'
           JOIN EPT_MENU M ON M.ID = S.MENU_ID AND M.STATUS = 'A'
          WHERE PM.PROFILE_ID IN (" . GUEST_PROFILE_SQL . ")", [':gp_prefix' => GUEST_PROFILE_PREFIX]
    ) ?: []) as $r) {
        $route = guestModuleRoute($r['PROG_URL']);
        $pid = (string)$r['PROFILE_ID'];
        if ($route !== '' && isset($profiles[$pid])) {
            $found[$pid][$route] = trim((string)$r['LABEL']);
        }
    }
    foreach ($found as $pid => $pages) {
        uksort($pages, fn($a, $b) => $order[$a] <=> $order[$b]);
        $profiles[$pid]['pages'] = array_values($pages);
    }
    return array_values($profiles);
}

/** Guest code => its guest profile id ('' when it has none, or more than one). */
function guestProfileOf(): array
{
    $ids = [];
    foreach (array_map('plainRec', multiRec(
        "SELECT EMP_CODE, MIN(PROFILE_ID) AS PROFILE_ID, COUNT(DISTINCT PROFILE_ID) AS N
           FROM EPT_EMP_PROFILE
          WHERE EMP_CODE IN (SELECT GUEST_CODE FROM EPT_GUEST)
            AND PROFILE_ID IN (" . GUEST_PROFILE_SQL . ")
          GROUP BY EMP_CODE", [':gp_prefix' => GUEST_PROFILE_PREFIX]
    ) ?: []) as $r) {
        $ids[$r['EMP_CODE']] = (int)$r['N'] === 1 ? (string)$r['PROFILE_ID'] : '';
    }
    return $ids;
}
