<?php
require_once 'db.php';
require_once 'session.php';

/*
 * function writeErrorLog($message)
 * {
 *     $sql___func___con = db_eportal();
 *
 *     if (!$sql___func___con) {
 *         return;
 *     }
 *
 *     $user = $_SESSION['emp_code'] ?? 'SYSTEM';
 *
 *     $sql = "BEGIN error_log.write(:perror, :puser); END;";
 *
 *     $stmt = oci_parse($sql___func___con, $sql);
 *
 *     oci_bind_by_name($stmt, ":perror", $message);
 *     oci_bind_by_name($stmt, ":puser", $user);
 *
 *     @oci_execute($stmt);
 *
 *     oci_free_statement($stmt);
 * }
 */

/**
 * Which portal an error belongs to, so it is written to that portal's log
 * (each schema's ERROR_LOG package writes to its own directory):
 *
 *   eportal -> EPORTAL  -> EPORTAL_LOG_DIR
 *   hrms    -> HRMSLIVE -> HRMS_LOG_DIR
 *   epp     -> EPPLIVE  -> EPP_LOG_DIR
 *   teamsdl -> TEAMSDL  -> TEAMSDL_LOG_DIR   (frontend portal key "sfm")
 *
 * Decided in this order:
 *   1. CURRENT_PORTAL, when the endpoint defines it
 *   2. the endpoint's folder, for folders that belong to one portal
 *   3. the X-Portal header the frontend sends (the portal the user is in),
 *      for shared folders such as api/common/ (profile pages used by ePortal and HRMS)
 *   4. ePortal
 */
function resolveLogPortal()
{
    if (defined('CURRENT_PORTAL')) {
        return CURRENT_PORTAL;
    }

    $script = str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? '');

    $folderPortals = [
        '/api/hrms/'              => 'hrms',
        '/api/careers/'           => 'hrms',     // recruitment / careers site
        '/api/eportal/'           => 'eportal',
        '/api/policyEndorsement/' => 'eportal',  // policy acceptance in ePortal
        '/api/epp/'               => 'epp',
    ];

    foreach ($folderPortals as $folder => $folderPortal) {
        if (strpos($script, $folder) !== false) {
            return $folderPortal;
        }
    }

    $headerPortal = strtolower(trim($_SERVER['HTTP_X_PORTAL'] ?? ''));
    $headerMap = ['eportal' => 'eportal', 'hrms' => 'hrms', 'epp' => 'epp', 'sfm' => 'teamsdl', 'teamsdl' => 'teamsdl'];

    return $headerMap[$headerPortal] ?? 'eportal';
}

/**
 * Write error log into the respective portal database.
 *
 * @param string      $message Error message
 * @param string|null $portal  Portal name; when null it is worked out by resolveLogPortal()
 *
 * Supported portals: eportal, hrms, epp, teamsdl
 */
function writeErrorLog($message, $portal = null)
{
    if ($portal === null) {
        $portal = resolveLogPortal();
    }

    $portal = strtolower(trim($portal));

    /*
     * Portal -> DB mapping
     */
    $portalMap = [
        'eportal' => 'eportal',
        'hrms' => 'hrms',
        'epp' => 'epp',
        'teamsdl' => 'sfm',
    ];

    /*
     * Unknown portal
     */
    if (!isset($portalMap[$portal])) {
        return false;
    }

    $dbName = $portalMap[$portal];

    /*
     * Get portal DB connection.
     */
    try {
        $conn = getDBConnection($dbName);
    } catch (Throwable $e) {
        return false;
    }

    if (!$conn) {
        return false;
    }

    /*
     * Logged-in employee.
     */
    $user = $_SESSION['emp_code'] ?? 'SYSTEM';

    /*
     * Convert arrays/objects to string.
     */
    if (is_array($message) || is_object($message)) {
        $message = json_encode(
            $message,
            JSON_UNESCAPED_UNICODE
                | JSON_UNESCAPED_SLASHES
        );
    }

    $message = (string) $message;

    /*
     * Call Oracle logging procedure.
     */
    $sql = '
        BEGIN
            error_log.write(
                :perror,
                :puser
            );
        END;
    ';

    $stmt = @oci_parse($conn, $sql);

    if (!$stmt) {
        return false;
    }

    oci_bind_by_name($stmt, ':perror', $message, -1);
    oci_bind_by_name($stmt, ':puser', $user, -1);

    /*
     * Execute.
     */
    $result = @oci_execute($stmt, OCI_NO_AUTO_COMMIT);

    if (!$result) {
        @oci_free_statement($stmt);
        return false;
    }

    /*
     * Commit the log entry.
     */
    $commitResult = @oci_commit($conn);
    @oci_free_statement($stmt);

    return $commitResult;
}

/* App ID written to SDLUSERS.SDL_USER_LOGIN_LOG for SDL Hub logins:
   4 = "Employee Portal" in SDLUSERS.SDL_APPS (1 EPP, 2 SFM, 3 HRMS, 4 Employee Portal). */
if (!defined('SDL_AUTH_APP_ID')) {
    define('SDL_AUTH_APP_ID', '4');
}

/**
 * The client's IP address for the login log.
 *
 * X-Forwarded-For is only believed when the request comes from a trusted proxy
 * (TRUSTED_PROXIES in config/env.php, comma separated; default: this server itself,
 * i.e. a local reverse proxy or the Vite dev server). Anyone else could put any
 * address in that header. Client-IP headers are ignored.
 */
/**
 * "::ffff:192.168.1.5" -> "192.168.1.5". A server listening on IPv6 sees IPv4 clients in this
 * "IPv4-mapped" form; it is the same address, so store it the plain way.
 */
function authPlainIp(string $ip): string
{
    $ip = trim($ip);
    if (stripos($ip, '::ffff:') === 0 && filter_var(substr($ip, 7), FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
        return substr($ip, 7);
    }
    return $ip;
}

function authClientIp(): string
{
    $remote = authPlainIp($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');

    $trusted = array_filter(array_map('trim', explode(',', (string)($_ENV['TRUSTED_PROXIES'] ?? '127.0.0.1,::1'))));

    if (in_array($remote, $trusted, true) && !empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        // Walk from the nearest hop back; the first address that is not one of
        // our proxies is the client.
        $hops = array_reverse(array_map('authPlainIp', explode(',', $_SERVER['HTTP_X_FORWARDED_FOR'])));
        foreach ($hops as $hop) {
            if (filter_var($hop, FILTER_VALIDATE_IP) && !in_array($hop, $trusted, true)) {
                $remote = $hop;
                break;
            }
        }
    }

    // IP_ADDR is VARCHAR2(20): long IPv6 addresses are cut to fit.
    return substr($remote, 0, 20);
}

/**
 * Writes one row to SDLUSERS.SDL_USER_LOGIN_LOG.
 *
 * @param resource    $conn       sdlusers connection (db_login())
 * @param string|null $empCode    Employee code (nothing is written without one)
 * @param string      $status     'Y' login, 'N' wrong code/password, 'C' wrong captcha,
 *                                'O' logout (also when a new login ended the session),
 *                                'T' session timed out (no activity / browser closed),
 *                                    dated at the last activity,
 *                                'S' portal opened in SDL Hub (APP_ID = that portal),
 *                                'R' password reset
 *                                One session per user (config/session.php), so a user's
 *                                rows in time order are: Y, S..., then O or T.
 * @param string      $appId      SDL_APPS.ID (default SDL_AUTH_APP_ID)
 * @param int         $secondsAgo When the event happened, in seconds before now
 *                                (an inactivity logout is noticed only on the next request)
 *
 * Never interrupts the login itself: a failed insert is written to the error log.
 */
function recordUserAuthLog($conn, ?string $empCode, string $status, string $appId = SDL_AUTH_APP_ID, int $secondsAgo = 0): void
{
    if (!$conn || empty($empCode)) {
        return;
    }

    $fail = function (string $why) use ($empCode, $status) {
        $msg = "Login log insert failed (emp {$empCode}, status {$status}): {$why}";
        error_log($msg);
        if (function_exists('writeErrorLog')) {
            @writeErrorLog($msg);
        }
    };

    try {
        $empCode = substr(trim($empCode), 0, 20);
        $clientIp = authClientIp();
        $secondsAgo = max(0, $secondsAgo);

        $sql = '
            INSERT INTO SDLUSERS.SDL_USER_LOGIN_LOG (
                ID, EMP_CODE, ISSUCCESS, IP_ADDR, ATTEMPT_ON, APP_ID
            ) VALUES (
                SDL_USER_LOGIN_LOG_SEQ.NEXTVAL, :emp_code, :is_success, :ip_addr,
                SYSDATE - :seconds_ago / 86400, :app_id
            ) RETURNING ID INTO :new_id
        ';

        $stmt = @oci_parse($conn, $sql);
        if (!$stmt) {
            $fail(oci_error($conn)['message'] ?? 'parse error');
            return;
        }

        oci_bind_by_name($stmt, ':emp_code', $empCode);
        oci_bind_by_name($stmt, ':is_success', $status);
        oci_bind_by_name($stmt, ':ip_addr', $clientIp);
        oci_bind_by_name($stmt, ':seconds_ago', $secondsAgo);
        oci_bind_by_name($stmt, ':app_id', $appId);
        $newId = null;
        oci_bind_by_name($stmt, ':new_id', $newId, 20, SQLT_CHR);

        if (!@oci_execute($stmt, OCI_COMMIT_ON_SUCCESS)) {
            $fail(oci_error($stmt)['message'] ?? 'execute error');
            oci_free_statement($stmt);
            return;
        }
        oci_free_statement($stmt);

        // Device and browser, for the entries the user's browser sends itself (not for a
        // logout written later for a session that timed out, nor a portal switch).
        if ($newId !== null && in_array($status, ['Y', 'N', 'C', 'R'], true)) {
            recordUserAuthDevice($conn, (string)$newId);
        }
    } catch (Throwable $e) {
        $fail($e->getMessage());
    }
}

/**
 * Writes the browser's User-Agent for one SDL_USER_LOGIN_LOG row to
 * SDLUSERS.SDL_USER_LOGIN_DEVICE (sql/sdlusers/2026-12-20_login_log_device.sql).
 * Never interrupts the login: before that table exists (ORA-00942) nothing is written and
 * nothing is logged; any other failure goes to the error log.
 */
function recordUserAuthDevice($conn, string $logId): void
{
    $agent = trim((string)($_SERVER['HTTP_USER_AGENT'] ?? ''));
    if ($agent === '') {
        return;
    }
    // VARCHAR2(500) holds bytes: cut by bytes, without splitting a character.
    $agent = mb_strcut($agent, 0, 500, 'UTF-8');

    try {
        $stmt = @oci_parse($conn, '
            INSERT INTO SDLUSERS.SDL_USER_LOGIN_DEVICE (LOG_ID, USER_AGENT, CREATED_ON)
            VALUES (:log_id, :user_agent, SYSDATE)
        ');
        if (!$stmt) {
            return;
        }
        oci_bind_by_name($stmt, ':log_id', $logId);
        oci_bind_by_name($stmt, ':user_agent', $agent);
        if (!@oci_execute($stmt, OCI_COMMIT_ON_SUCCESS)) {
            $err = oci_error($stmt);
            if ((int)($err['code'] ?? 0) !== 942) { // 942: table not created yet
                $msg = "Login device insert failed (log {$logId}): " . ($err['message'] ?? 'execute error');
                error_log($msg);
                if (function_exists('writeErrorLog')) {
                    @writeErrorLog($msg);
                }
            }
        }
        oci_free_statement($stmt);
    } catch (Throwable $e) {
        error_log('Login device insert failed: ' . $e->getMessage());
    }
}
