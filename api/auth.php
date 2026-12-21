<?php

// ini_set('display_errors', 1);
// ini_set('display_startup_errors', 1);
// error_reporting(E_ALL);

require_once 'cors.php';
require_once 'config/db.php';
require_once 'config/session.php';
require_once 'config/path.php'; // also loads env.php; profileImageUrl()
require_once 'config/utils.php';
require_once 'config/captcha.php';
require_once 'config/eppAccess.php';
require_once 'config/portalAccess.php';

header('Content-Type: application/json');

/* ===========================================
   HANDLE PREFLIGHT
=========================================== */

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    exit;
}

/* ===========================================
   READ INPUT
=========================================== */

$data = json_decode(file_get_contents('php://input'), true);

$username = trim($data['login_code'] ?? '');
$password = trim($data['password'] ?? '');
$appId = SDL_AUTH_APP_ID; // '4' = Employee Portal in SDLUSERS.SDL_APPS

const LOGIN_TAKEOVER_SECONDS = 120; // time to confirm "end the other session"

// Remove these after testing
// $username = "00575";
// $password = "Power90";

if ($username === '' || $password === '') {
    apiResponse(false, 'Login & Password required.', null, 400);
}

/* ===========================================
   CAPTCHA (checked before the credentials)
=========================================== */

// "Log out there and continue here" (see ONE SESSION PER USER below): the captcha and
// password were correct a moment ago, so the sum is not asked again. One use only;
// the password is still checked.
$takeoverTicket = $_SESSION['login_takeover'] ?? null;
unset($_SESSION['login_takeover']);
$takeover = ($data['takeover'] ?? false) === true
    && is_array($takeoverTicket)
    && hash_equals((string)$takeoverTicket['emp_code'], $username)
    && time() <= (int)$takeoverTicket['expires'];

$captchaError = $takeover ? '' : captchaVerify((string)($data['captcha'] ?? ''));
if ($captchaError !== '') {
    // Logged as 'C' so captcha failures can be told apart from wrong passwords ('N').
    recordUserAuthLog(db_login(), $username, 'C', $appId);
    apiResponse(false, $captchaError, null, 400, ['captcha' => $captchaError]);
}

/* ===========================================
   ENCODE PASSWORD
=========================================== */

$encoded = encodel($password);

try {
    /* ===========================================
       LOGIN DATABASE
    =========================================== */

    $conn = db_login();

    if (!$conn) {
        apiResponse(false, 'Database connection failed.', null, 500);
    }

    $sql = "
        SELECT
            EMP_CODE,
            NAME
        FROM SDL_USERS
        WHERE EMP_CODE = :username
          AND STATUS = 'A'
          AND PASS_WD = :password
    ";

    $stmt = oci_parse($conn, $sql);

    if (!$stmt) {
        $e = oci_error($conn);
        logOracleError($e, $sql);

        apiResponse(false, 'Unable to prepare login query.', null, 500);
    }

    oci_bind_by_name($stmt, ':username', $username);

    // Uncomment when password validation is enabled
    oci_bind_by_name($stmt, ":password", $encoded);

    if (!oci_execute($stmt)) {
        $e = oci_error($stmt);
        logOracleError($e, $sql);

        oci_free_statement($stmt);

        apiResponse(false, 'Database error while validating login.', null, 500);
    }

    $user = oci_fetch_assoc($stmt);
    oci_free_statement($stmt);

    if (!$user) {
        recordUserAuthLog($conn, $username, 'N', $appId);
        apiResponse(false, 'Invalid login.', null, 401);
    }

    /* ===========================================
       LEFT THE COMPANY
       SDL_USERS can still be active for someone who has left, so the employee
       record is checked too: STATUS 'R' (relieved) cannot log in. Rehire sets it
       back to 'A'. Logins without an employee record are not affected.
       If the record cannot be read, the login is refused.
    =========================================== */

    $empSql = "SELECT COUNT(*) AS CNT FROM EPT_BCS_EMPLOYEE WHERE EMP_CODE = :emp_code AND STATUS = 'R'";
    $eportalConn = db_eportal();
    $empStmt = $eportalConn ? oci_parse($eportalConn, $empSql) : false;

    if ($empStmt) {
        oci_bind_by_name($empStmt, ':emp_code', $user['EMP_CODE']);
    }

    if (!$empStmt || !oci_execute($empStmt, OCI_NO_AUTO_COMMIT)) {
        logOracleError(oci_error($empStmt ?: ($eportalConn ?: null)) ?: ['message' => 'ePortal connection failed'], $empSql);
        apiResponse(false, 'Unable to verify your login right now. Please try again.', null, 500);
    }

    $left = (int)(oci_fetch_assoc($empStmt)['CNT'] ?? 0) > 0;
    oci_free_statement($empStmt);

    if ($left) {
        recordUserAuthLog($conn, $user['EMP_CODE'], 'N', $appId);
        apiResponse(false, 'Your account is inactive. Please contact HR.', null, 403);
    }

    /* ===========================================
       ONE SESSION PER USER
       While the user's earlier session is still in use (not logged out, not idle
       past SESSION_IDLE_TIMEOUT), a login from another browser is refused, unless
       the user confirms (takeover) that the earlier session should be ended. That
       way a browser or computer crash does not lock them out for the idle time.
       The same browser logging in again is allowed.
    =========================================== */

    $activeSessionId = getActiveSession((string)$user['EMP_CODE']);
    if (
        $activeSessionId !== null
        && !hash_equals($activeSessionId, session_id())
        && isSessionAlive($activeSessionId, (string)$user['EMP_CODE'])
    ) {
        if (!$takeover) {
            $_SESSION['login_takeover'] = [
                'emp_code' => (string)$user['EMP_CODE'],
                'expires'  => time() + LOGIN_TAKEOVER_SECONDS,
            ];
            apiResponse(
                false,
                'This account is already logged in on another device or browser.',
                ['can_takeover' => true],
                409
            );
        }
        replaceSession($activeSessionId, (string)$user['EMP_CODE'], $conn);
    }

    /* ===========================================
       LOG SUCCESS
       An earlier session that simply timed out (browser closed) gets its
       logout row first, so every login in the log has a matching logout.
    =========================================== */

    if ($activeSessionId !== null && !hash_equals($activeSessionId, session_id())) {
        closeAbandonedSession($activeSessionId, (string)$user['EMP_CODE'], $conn);
    }

    recordUserAuthLog($conn, $user['EMP_CODE'], 'Y', $appId);

    /* ===========================================
       CREATE SESSION
    =========================================== */

    session_regenerate_id(true);

    // This session is now the user's only valid one (see config/session.php).
    setActiveSession((string)$user['EMP_CODE'], session_id());
    unset($_SESSION['ended_reason']);

    // EPP year / site are chosen once per login: a new login asks again.
    unset($_SESSION['epp_context']);
    // The first portal opened after this login is written to the login log (portalVisit.php).
    unset($_SESSION['portal_current']);

    $_SESSION['emp_code'] = $user['EMP_CODE'];
    $_SESSION['name'] = $user['NAME'];
    $_SESSION['last_activity'] = time();

    /* ===========================================
       PROFILE IMAGE
    =========================================== */

    $profileImage = profileImageUrl($user['EMP_CODE']);

    $user['profile_image'] = $profileImage;
    $_SESSION['profile_image'] = $profileImage;

    // Whether the EPP portal is offered to this user (config/eppAccess.php).
    $user['epp_access'] = eppAccessAllowed((string)$user['EMP_CODE']);
    $user['hrms_access'] = hasHrmsPortalAccess($user['EMP_CODE']);

    /* ===========================================
       CSRF TOKEN
    =========================================== */

    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    session_write_close();

    /* ===========================================
       SUCCESS RESPONSE
    =========================================== */

    apiResponse(
        true,
        'Login successful.',
        [
            'user' => $user,
            'csrf_token' => $_SESSION['csrf_token'],
            'redirect' => '/eportal/dashboard'
        ]
    );
} catch (Throwable $e) {
    logOracleError(
        [
            'message' => $e->getMessage(),
            'file' => $e->getFile(),
            'line' => $e->getLine()
        ],
        'login.php'
    );

    apiResponse(false, 'Something went wrong while processing your request.', null, 500);
}
