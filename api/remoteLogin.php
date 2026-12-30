<?php
/*
 * Login from the SFM mobile app's Leave link (teamsdl mobapp/menu.php), as the old ePortal's
 * login.php?remoteLogin=true did:
 *
 *   /login.php?remoteLogin=true&emp_code=<login code>&password=<BCS_USERS.PASS_WD as stored>
 *
 * The frontend sends /login.php and /myspace/login.php to this script with the same query (RemoteLogin.jsx).
 * The password is the value the SFM page reads from EPP's BCS_USERS, so it is checked there, as stored. Then the
 * same rules as the login page (auth.php): an active ePortal login (SDL_USERS), not relieved, written to the login
 * log, and one session per user: the user's other open session is ended (a phone link can't ask first). No captcha.
 *
 * Success: the browser goes to the Leave page; anything else: to the login page.
 */

require_once 'config/db.php';
require_once 'config/session.php';
require_once 'config/path.php'; // also loads env.php; profileImageUrl()
require_once 'config/utils.php';
require_once 'config/functions.php'; // logOracleError()
require_once 'config/loginSession.php';

const REMOTE_LOGIN_TARGET = '/eportal/leave';

/** Leaves for the login page (failed) or the Leave page (logged in). */
function remoteLoginGo(bool $ok): void
{
    session_write_close();
    header('Cache-Control: no-store');
    header('Referrer-Policy: no-referrer'); // the link carries the password: don't pass it on
    header('Location: ' . ($ok ? REMOTE_LOGIN_TARGET : '/login'), true, 302);
    exit;
}

/** One row of a read-only query, or null; throws when the database can't answer. */
function remoteLoginRow($conn, string $sql, array $binds): ?array
{
    $stmt = $conn ? oci_parse($conn, $sql) : false;
    if (!$stmt) {
        throw new RuntimeException('Unable to prepare: ' . (oci_error($conn ?: null)['message'] ?? 'no connection'));
    }
    foreach ($binds as $name => $value) {
        oci_bind_by_name($stmt, $name, $binds[$name]);
    }
    if (!oci_execute($stmt, OCI_NO_AUTO_COMMIT)) {
        $e = oci_error($stmt);
        oci_free_statement($stmt);
        throw new RuntimeException($e['message'] ?? 'query failed');
    }
    $row = oci_fetch_assoc($stmt) ?: null;
    oci_free_statement($stmt);
    return $row;
}

$code = strtoupper(trim((string)($_GET['emp_code'] ?? '')));
// The SFM page puts the stored value in the link without URL-encoding it, so a "+" of it arrives here as a space.
// The stored value is base64 text, which never has spaces: put the "+" back.
$password = str_replace(' ', '+', (string)($_GET['password'] ?? ''));
$appId = SDL_AUTH_APP_ID;

// Guest users (config/guest.php) are not SFM users: they log in on the login page only.
if ($code === '' || $password === '' || strlen($code) > 20 || strlen($password) > 500 || preg_match('/^G\d{5}$/', $code)) {
    remoteLoginGo(false);
}

try {
    $conn = db_login();

    // 1. The link's password: EPP's BCS_USERS, as stored (the SFM page reads it from there).
    $epp = remoteLoginRow(
        db_epplive(),
        "SELECT EMP_CODE FROM BCS_USERS WHERE CODE = :code AND STATUS = 'A' AND PASS_WD = :pass",
        [':code' => $code, ':pass' => $password]
    );

    // 2. An active ePortal login for that employee.
    $user = $epp ? remoteLoginRow(
        $conn,
        "SELECT EMP_CODE, NAME FROM SDL_USERS WHERE EMP_CODE = :emp AND STATUS = 'A'",
        [':emp' => (string)$epp['EMP_CODE']]
    ) : null;

    if (!$user) {
        recordUserAuthLog($conn, $code, 'N', $appId);
        sleep(1); // no captcha here: slow down guessing
        remoteLoginGo(false);
    }

    // 3. Left the company (EPT_BCS_EMPLOYEE STATUS 'R'), as auth.php.
    $left = remoteLoginRow(
        db_eportal(),
        "SELECT COUNT(*) AS CNT FROM EPT_BCS_EMPLOYEE WHERE EMP_CODE = :emp AND STATUS = 'R'",
        [':emp' => (string)$user['EMP_CODE']]
    );
    if ((int)($left['CNT'] ?? 0) > 0) {
        recordUserAuthLog($conn, $user['EMP_CODE'], 'N', $appId);
        remoteLoginGo(false);
    }

    // 4. One session per user: the other open session is ended (auth.php asks first; a link can't).
    $empCode = (string)$user['EMP_CODE'];
    $activeSessionId = getActiveSession($empCode);
    if ($activeSessionId !== null && !hash_equals($activeSessionId, session_id())) {
        if (isSessionAlive($activeSessionId, $empCode)) {
            replaceSession($activeSessionId, $empCode, $conn);
        }
        closeAbandonedSession($activeSessionId, $empCode, $conn);
    }

    recordUserAuthLog($conn, $empCode, 'Y', $appId);
    loginOpenSession($user);
    loginMarkGuest(false);
    remoteLoginGo(true);
} catch (Throwable $e) {
    logOracleError(['message' => $e->getMessage(), 'file' => $e->getFile(), 'line' => $e->getLine()], 'remoteLogin.php');
    remoteLoginGo(false);
}
