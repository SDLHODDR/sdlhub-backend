<?php
ini_set('display_errors', '0');

/*
 * Database logins are NOT kept in this file (it is in git and inside the web root).
 * They are read from an INI file outside the web root:
 *   default  /etc/sdlhub/db.ini   (owner root:www-data, mode 640)
 */

/**
 * The whole server config file (/etc/sdlhub/db.ini). Besides the database logins it
 * holds the other per-server secrets and switches, e.g. [sms] and [otp] (config/sms.php).
 */
function sdlhubServerConfig(): array
{
    static $config = null;

    if ($config === null) {
        $path = getenv('SDLHUB_DB_CONFIG') ?: '/etc/sdlhub/db.ini';
        // RAW: keep characters such as $ ; ! = in passwords exactly as written.
        $config = is_readable($path) ? parse_ini_file($path, true, INI_SCANNER_RAW) : false;

        if (!is_array($config)) {
            error_log("SDL Hub: database config not readable: $path");
            http_response_code(500);
            die("Server configuration error");
        }
    }

    return $config;
}

/** One [section] of the server config, or [] when the file has no such section. */
function serverConfig(string $section): array
{
    $conf = sdlhubServerConfig()[$section] ?? [];
    return is_array($conf) ? $conf : [];
}

/** Returns the [section] of the DB config: ['user' => ..., 'pass' => ..., 'conn' => ...]. */
function dbConfig(string $name): array
{
    $conf = sdlhubServerConfig()[$name] ?? null;
    if (!is_array($conf) || !isset($conf['user'], $conf['pass'], $conf['conn'])) {
        error_log("SDL Hub: database config has no complete [$name] section");
        http_response_code(500);
        die("Server configuration error");
    }

    return $conf;
}

// Character set used on every Oracle connection (see dbConnect).
if (!defined('DB_CLIENT_CHARSET')) {
    define('DB_CLIENT_CHARSET', 'AL32UTF8');
}

// Longest single database round trip, in milliseconds (reports included).
if (!defined('DB_CALL_TIMEOUT_MS')) {
    define('DB_CALL_TIMEOUT_MS', 120000);
}

/** Opens a connection for a config section; the password never leaves this function. */
function dbConnect(string $name, bool $persistent = false, bool $separate = false)
{
    $c = dbConfig($name);
    // Talk UTF-8 to Oracle. Without a charset OCI falls back to NLS_LANG, which is not
    // set for Apache, i.e. US7ASCII: every emoji / Marathi / Hindi letter was saved and
    // read back as "?". The databases are AL32UTF8, so nothing is converted or lost.
    // $separate: a session of its own. oci_connect() with the same login returns the SAME
    // connection within a request, so a commit on it also commits the page's open work.
    if ($separate) {
        $con = @oci_new_connect($c['user'], $c['pass'], $c['conn'], DB_CLIENT_CHARSET);
    } else {
        $con = $persistent
            ? @oci_pconnect($c['user'], $c['pass'], $c['conn'], DB_CLIENT_CHARSET)
            : @oci_connect($c['user'], $c['pass'], $c['conn'], DB_CLIENT_CHARSET);
    }

    // No database call may wait forever (e.g. on a network connection that was
    // silently dropped): give up after DB_CALL_TIMEOUT_MS and return an error.
    // A request that hangs here also holds the user's PHP session lock, which
    // freezes every other page of that user.
    if ($con && function_exists('oci_set_call_timeout')) {
        @oci_set_call_timeout($con, DB_CALL_TIMEOUT_MS);
    }
    return $con;
}

/******** Central Login DB (SDLUSERS) ********/
/*
 * Opened on first use, then reused for the rest of the request. Only the login,
 * logout, password reset and app-list endpoints need it, so the other requests
 * no longer open a connection here.
 * Returns false when the database cannot be reached: callers answer with an error.
 */
function db_login()
{
    static $con = null;
    if ($con === null) {
        $con = dbConnect('sdlusers');
        if (!$con) {
            $e = oci_error();
            error_log("SDL Hub: SDLUSERS connection failed: " . ($e['message'] ?? ''));
        }
    }
    return $con;
}

/******** App DB connections ********/
function db_eportal(){
    return dbConnect('eportal');
}
function db_hrms(){
    return dbConnect('hrms');
}
function db_epplive(){
    return dbConnect('epp');
}
function db_teamsdl(){
    return dbConnect('sfm');
}

/* Used by logger.php. Names: sdlusers, eportal, hrms, epp, sfm (sections of db.ini). */
function getDBConnection($dbName) {
    // Not persistent: a persistent connection stays open in the Apache worker for
    // hours, the network drops it silently, and the next error log written on it
    // waited forever (and held the user's session lock, freezing the portal).
    // On failure return false (writeErrorLog then skips the log): failing to log
    // an error must never end the user's request.
    // A separate session: the log entry is committed on its own. On the page's own
    // connection that commit also saved the half-done work of a save that then failed
    // (e.g. a helpdesk ticket without its history row), instead of rolling it back.
    // Opened once per request and database.
    static $cons = [];
    $dbName = (string)$dbName;
    if (array_key_exists($dbName, $cons)) {
        return $cons[$dbName];
    }
    $con = dbConnect($dbName, false, true);
    $cons[$dbName] = $con;

    if (!$con) {
        $e = oci_error();
        error_log("SDL Hub: log DB connection failed for $dbName: " . ($e['message'] ?? ''));
        return false;
    }

    return $con;
}

function closeDBConnection($con)
{
    // Check if valid connection
    if ($con) {
        @oci_close($con);
    }
}
?>
