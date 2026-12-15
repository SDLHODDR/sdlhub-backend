<?php
/*
 * Shared start-up for the Maintenance masters (Thumb Machine, Visitor, Standee Image).
 * Session + CSRF check, DB connection, $data (JSON body, or $_POST for uploads), $empCode,
 * and a check that the user has the page in their menu (EPT_PROFILE_MENU), so the API
 * cannot be used by someone who does not see the screen.
 */
require_once __DIR__ . "/../../config/session.php";
require_once __DIR__ . "/../../cors.php";
require_once __DIR__ . "/../../config/env.php";
require_once __DIR__ . "/../../config/db.php";
require_once __DIR__ . "/../../config/validateCsrf.php";
$sql___func___con = db_eportal();
require_once __DIR__ . "/../../config/functions.php";
require_once __DIR__ . "/../../config/utils.php";

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    exit;
}

if (empty($_SESSION['emp_code'])) {
    header('Content-Type: application/json');
    apiResponse(false, "Unauthorized access", null, 401);
}
$empCode = (string)$_SESSION['emp_code'];

// These APIs only read the session: release its lock, so the page's other requests do not
// wait for this one's database work ($_SESSION stays readable).
session_write_close();

$data = json_decode(file_get_contents("php://input"), true);
if (!is_array($data)) {
    $data = $_POST;
}

/**
 * [SQL condition, binds]: one of the user's profiles has the submenu with this route.
 * For a query that loads the page's data and checks the access in the same round trip.
 */
function mastersMenuCondition($routes, string $empCode): array
{
    // A page can be stored under its new route or, in the live DB, under the old
    // ePortal page name (getMenu.php maps e.g. emp_profile.php to
    // eportal/profile-maintenance): accept every name given, case and spaces ignored.
    $routes = array_values(array_unique(array_map(fn($r) => strtolower(trim((string)$r)), (array)$routes)));
    $binds = [':emp_code' => $empCode];
    $names = [];
    foreach ($routes as $i => $r) {
        $names[] = ':route' . $i;
        $binds[':route' . $i] = $r;
    }
    if (!$names) {
        return ["1 = 0", []];
    }
    return ["EXISTS (
            SELECT 1
              FROM EPT_SUBMENU S
              JOIN EPT_PROFILE_MENU P ON P.SUB_MENU_ID = S.ID
              JOIN EPT_EMP_PROFILE EP ON EP.PROFILE_ID = P.PROFILE_ID
             WHERE LOWER(TRIM(S.PROG_URL)) IN (" . implode(', ', $names) . ")
               AND S.STATUS = 'A' AND EP.EMP_CODE = :emp_code)", $binds];
}

/** Stops with 403 unless one of the user's profiles has the submenu with this route. */
function mastersRequireMenu($routes, string $empCode): void
{
    [$condition, $binds] = mastersMenuCondition($routes, $empCode);
    $ok = singRec("SELECT 1 AS Y FROM DUAL WHERE $condition", $binds);
    if (empty($ok['Y'])) {
        header('Content-Type: application/json');
        apiResponse(false, "You do not have access to this page.", null, 403);
    }
}

/**
 * ID for a new row. If the table has an insert trigger (the live DB fills IDs from a
 * sequence, as the old ePortal relied on), NULL is sent and the trigger fills it;
 * otherwise the next number after the highest ID.
 */
function mastersNewId(string $table)
{
    $trg = singRec("
        SELECT COUNT(*) AS N
          FROM ALL_TRIGGERS
         WHERE STATUS = 'ENABLED' AND TRIGGERING_EVENT LIKE '%INSERT%'
           -- the table this login really uses: its own, or the one its synonym points to
           AND (TABLE_OWNER, TABLE_NAME) IN (
                SELECT USER, :t FROM DUAL WHERE EXISTS (SELECT 1 FROM USER_TABLES WHERE TABLE_NAME = :t)
                UNION ALL
                SELECT TABLE_OWNER, TABLE_NAME FROM USER_SYNONYMS WHERE SYNONYM_NAME = :t)
    ", [':t' => $table]);
    if ((int)($trg['N'] ?? 0) > 0) {
        return null;
    }
    $max = singRec("SELECT NVL(MAX(ID), 0) + 1 AS N FROM $table");
    return (string)($max['N'] ?? 1);
}

/** Byte length check for VARCHAR2(n BYTE) columns. */
function mastersTooLong(string $value, int $maxBytes): bool
{
    return strlen($value) > $maxBytes;
}

/** "YYYY-MM-DD" -> true when it is a real date. */
function mastersIsDate(string $v): bool
{
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) return false;
    [$y, $m, $d] = array_map('intval', explode('-', $v));
    return checkdate($m, $d, $y);
}
