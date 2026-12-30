<?php
// IMPORTANT: this must run BEFORE session_start()

/*if (session_status() === PHP_SESSION_NONE) {

    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'domain' => '', // keep empty for localhost
        'secure' => false, // true only on HTTPS
        'httponly' => true,
        'samesite' => 'Lax' //  KEY FIX
    ]);

    session_start();
}*/

// IMPORTANT: this must run BEFORE session_start()

if (session_status() === PHP_SESSION_NONE) {

    // Compatible across old + new PHP versions
    // Also supports SameSite for older PHP versions using path workaround

    if (PHP_VERSION_ID >= 70300) {
        // PHP 7.3+
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'domain' => '',
            'secure' => false,   // true only if using HTTPS
            'httponly' => true,
            'samesite' => 'Lax'
        ]);
    } else {
        // PHP < 7.3
        session_set_cookie_params(
            0,
            '/; samesite=Lax',
            '',
            false,
            true
        );
    }
    session_start();
}

/*
 * Inactivity logout. Only session_keepalive.php, called when the user actually
 * types, clicks or scrolls, moves LAST_ACTIVITY forward. Ordinary requests do
 * not, so a page that refreshes itself cannot keep an idle session alive.
 * Outside the block above: some endpoints start the session before this file.
 */
if (!defined('SESSION_IDLE_TIMEOUT')) {
    define('SESSION_IDLE_TIMEOUT', 900); // 15 minutes, in seconds
}

if (session_status() === PHP_SESSION_ACTIVE && !empty($_SESSION['emp_code'])) {
    if (!isset($_SESSION['last_activity'])) {
        $_SESSION['last_activity'] = time();
    } elseif (time() - $_SESSION['last_activity'] >= SESSION_IDLE_TIMEOUT) {
        // Record the end of the session in SDL_USER_LOGIN_LOG as 'T' (timed out), dated at
        // the user's last activity, so the login report counts the time really used and not
        // the idle minutes after it (it is noticed only now, on the next request). Written
        // at the end of the request so the endpoint itself is not affected.
        $idleEmpCode = (string)$_SESSION['emp_code'];
        $idleSecondsAgo = max(0, time() - (int)$_SESSION['last_activity']);
        register_shutdown_function(function () use ($idleEmpCode, $idleSecondsAgo) {
            try {
                require_once __DIR__ . '/logger.php';
                require_once __DIR__ . '/db.php';
                $conn = db_login();
                recordUserAuthLog($conn, $idleEmpCode, 'T', SDL_AUTH_APP_ID, $idleSecondsAgo);
            } catch (Throwable $e) {
                error_log('Inactivity logout log failed: ' . $e->getMessage());
            }
        });

        // Continue with a new empty session, so endpoints see "not logged in".
        $_SESSION = [];
        session_destroy();
        session_id(session_create_id());
        session_start();
    }
}

/*
 * One session per user: a new login ends the user's earlier session.
 * auth.php records the session ID of the latest login per employee; any other
 * session of that employee is ended on its next request here, and the browser
 * is told why (X-Session-Ended header, and "reason" in session_check.php).
 * Stored in files on this server (sessions are per server anyway).
 */
if (!function_exists('activeSessionFile')) {
    function activeSessionFile(string $empCode): string
    {
        $dir = rtrim(sys_get_temp_dir(), '/') . '/sdlhub_active_sessions';
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        return $dir . '/' . preg_replace('/[^A-Za-z0-9_-]/', '_', $empCode);
    }

    /** Called after a successful login: this session is now the only valid one. */
    function setActiveSession(string $empCode, string $sessionId): void
    {
        @file_put_contents(activeSessionFile($empCode), $sessionId, LOCK_EX);
    }

    /** Called on logout: forget the session only if it is still the active one. */
    function clearActiveSession(string $empCode, string $sessionId): void
    {
        $file = activeSessionFile($empCode);
        if (@file_get_contents($file) === $sessionId) {
            @unlink($file);
        }
    }

    function getActiveSession(string $empCode): ?string
    {
        $id = @file_get_contents(activeSessionFile($empCode));
        return ($id === false || $id === '') ? null : $id;
    }

    /**
     * True while that session still belongs to $empCode and has been used within
     * SESSION_IDLE_TIMEOUT. Reads the PHP session file (save_handler = files);
     * a missing file, a logged-out or an idle session counts as ended.
     */
    function isSessionAlive(string $sessionId, string $empCode): bool
    {
        $info = readSessionFile($sessionId, $empCode);
        return $info !== null && time() - $info['last_activity'] < SESSION_IDLE_TIMEOUT;
    }

    /**
     * The file and last activity of another session of $empCode, or null when that
     * session no longer exists or belongs to someone else.
     * Reads the PHP session file directly (save_handler = files).
     */
    function readSessionFile(string $sessionId, string $empCode): ?array
    {
        if (!preg_match('/^[A-Za-z0-9,-]{1,128}$/', $sessionId)) {
            return null;
        }

        $savePath = (string)(session_save_path() ?: ini_get('session.save_path'));
        $savePath = substr($savePath, (int)strrpos($savePath, ';')); // "N;/path" form
        $savePath = ltrim($savePath, ';') ?: sys_get_temp_dir();
        $file = rtrim($savePath, '/') . '/sess_' . $sessionId;

        $data = @file_get_contents($file);
        if ($data === false || $data === '') {
            return null;
        }

        // Session data is "key|serialized;..." (session.serialize_handler = php)
        $code = preg_match('/(?:^|;|})emp_code\|s:\d+:"([^"]*)"/', $data, $m) ? $m[1] : null;
        if ($code !== $empCode) {
            return null;
        }

        $last = preg_match('/(?:^|;|})last_activity\|i:(\d+);/', $data, $m) ? (int)$m[1] : 0;
        return ['file' => $file, 'last_activity' => $last];
    }

    /**
     * Called on login. An earlier session of $empCode that timed out without ever
     * coming back (browser closed, computer shut down) has no logout in
     * SDL_USER_LOGIN_LOG yet: write it now ('T', dated at its last activity), and
     * delete that session so it is not logged a second time if the old browser returns.
     */
    function closeAbandonedSession(string $sessionId, string $empCode, $loginConn): void
    {
        $info = readSessionFile($sessionId, $empCode);
        if ($info === null || time() - $info['last_activity'] < SESSION_IDLE_TIMEOUT) {
            return; // already ended (and logged), or still in use
        }

        // 'T' (timed out), dated at the last activity (see the idle logout above).
        $endedAt = $info['last_activity'] > 0 ? $info['last_activity'] : time();
        recordUserAuthLog($loginConn, $empCode, 'T', SDL_AUTH_APP_ID, max(0, time() - $endedAt));
        @unlink($info['file']);
    }

    /**
     * Called on login when the user chose to end their earlier session, still in use
     * (or left open by a crash), and continue here: writes its logout now and empties
     * it. If that browser is still open, its next request is told why it was signed out.
     */
    function replaceSession(string $sessionId, string $empCode, $loginConn): void
    {
        $info = readSessionFile($sessionId, $empCode);
        if ($info === null) {
            return;
        }

        recordUserAuthLog($loginConn, $empCode, 'O', SDL_AUTH_APP_ID);
        @file_put_contents($info['file'], 'ended_reason|' . serialize('replaced'), LOCK_EX);
    }
}

// This session was ended by replaceSession(): tell the browser why.
if (
    session_status() === PHP_SESSION_ACTIVE && empty($_SESSION['emp_code'])
    && ($_SESSION['ended_reason'] ?? '') === 'replaced' && !headers_sent()
) {
    header('X-Session-Ended: replaced');
}

if (session_status() === PHP_SESSION_ACTIVE && !empty($_SESSION['emp_code'])) {
    $activeSessionId = getActiveSession((string)$_SESSION['emp_code']);

    // No record (e.g. logged in before this check existed): leave the session alone.
    if ($activeSessionId !== null && !hash_equals($activeSessionId, session_id())) {
        $replacedEmpCode = (string)$_SESSION['emp_code'];
        register_shutdown_function(function () use ($replacedEmpCode) {
            try {
                require_once __DIR__ . '/logger.php';
                require_once __DIR__ . '/db.php';
                $conn = db_login();
                recordUserAuthLog($conn, $replacedEmpCode, 'O', SDL_AUTH_APP_ID);
            } catch (Throwable $e) {
                error_log('Replaced-session logout log failed: ' . $e->getMessage());
            }
        });

        // Continue with a new empty session, so endpoints see "not logged in".
        $_SESSION = [];
        session_destroy();
        session_id(session_create_id());
        session_start();
        $_SESSION['ended_reason'] = 'replaced';

        if (!headers_sent()) {
            header('X-Session-Ended: replaced');
        }
    }
}

// Guest users (outside the company, config/guest.php): only the APIs of their menus answer.
if (session_status() === PHP_SESSION_ACTIVE && !empty($_SESSION['emp_code']) && !empty($_SESSION['is_guest'])) {
    require_once __DIR__ . '/guest.php';
    guestGuardRequest();
}
