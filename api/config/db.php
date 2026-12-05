<?php
ini_set('display_errors', '0');

/*
 * Database logins are NOT kept in this file (it is in git and inside the web root).
 * They are read from an INI file outside the web root:
 *   default  /etc/sdlhub/db.ini   (owner root:www-data, mode 640)
 */

/** Returns the [section] of the DB config: ['user' => ..., 'pass' => ..., 'conn' => ...]. */
function dbConfig(string $name): array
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

    $conf = $config[$name] ?? null;
    if (!is_array($conf) || !isset($conf['user'], $conf['pass'], $conf['conn'])) {
        error_log("SDL Hub: database config has no complete [$name] section");
        http_response_code(500);
        die("Server configuration error");
    }

    return $conf;
}

// Longest single database round trip, in milliseconds (reports included).
if (!defined('DB_CALL_TIMEOUT_MS')) {
    define('DB_CALL_TIMEOUT_MS', 120000);
}

/** Opens a connection for a config section; the password never leaves this function. */
function dbConnect(string $name, bool $persistent = false)
{
    $c = dbConfig($name);
    $con = $persistent
        ? @oci_pconnect($c['user'], $c['pass'], $c['conn'])
        : @oci_connect($c['user'], $c['pass'], $c['conn']);

    // No database call may wait forever (e.g. on a network connection that was
    // silently dropped): give up after DB_CALL_TIMEOUT_MS and return an error.
    // A request that hangs here also holds the user's PHP session lock, which
    // freezes every other page of that user.
    if ($con && function_exists('oci_set_call_timeout')) {
        @oci_set_call_timeout($con, DB_CALL_TIMEOUT_MS);
    }
    return $con;
}

/******** Central Login DB ********/
$login_conn = dbConnect('sdlusers');
if(!$login_conn){ die("Central DB connection failed"); }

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
    $con = dbConnect((string)$dbName);

    if (!$con) {
        $e = oci_error();
        die("Database connection failed for $dbName: " . ($e['message'] ?? ''));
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
