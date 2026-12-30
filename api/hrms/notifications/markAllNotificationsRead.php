<?php
/*
 * Marks all of the logged-in user's unread notifications as read (they move to Archived).
 * Request:  POST ?portal=eportal|hrms  { "maxId": <the newest notification ID the user was shown> }
 *           Only notifications up to maxId are marked, so one that arrived after the list was
 *           loaded stays unread until it has been seen.
 * Response: { status, message, data: { count } }
 */

define('CURRENT_PORTAL', 'hrms');
require_once __DIR__ . "/../../config/session.php";
require_once __DIR__ . "/../../cors.php";
require_once __DIR__ . "/../../config/db.php";
require_once __DIR__ . "/../../config/validateCsrf.php";

// ePortal notifications are in the EPORTAL schema, HRMS ones in HRMSLIVE (as markNotificationRead.php).
$data = json_decode(file_get_contents("php://input"), true);
$data = is_array($data) ? $data : [];
$portalParam = (string)($_GET['portal'] ?? $data['portal'] ?? '');
$conn = $portalParam === 'eportal' ? db_eportal() : db_hrms();
$sql___func___con = $conn;

require_once __DIR__ . "/../../config/functions.php";
require_once __DIR__ . "/../../config/utils.php";

header("Content-Type: application/json");

if (!$conn) {
    apiResponse(false, "Database connection failed.", null, 500);
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Method not allowed.", null, 405);
}

$empCode = $_SESSION['emp_code'] ?? $_SESSION['EmpCode'] ?? '';
if (empty($empCode)) {
    apiResponse(false, "Unauthorized access.", null, 401);
}
session_write_close();   // nothing below writes to the session

$maxId = trim((string)($data['maxId'] ?? ''));
if (!ctype_digit($maxId)) {
    apiResponse(false, "Please reload the notifications and try again.", null, 400);
}

$table = fetchNoficaitonTable($portalParam !== '' ? $portalParam : 'hrms');

try {
    $stmt = oci_parse($conn, "UPDATE " . $table . "
                                 SET VIEWED_ON = SYSDATE
                               WHERE EMP_CODE = :emp_code
                                 AND VIEWED_ON IS NULL
                                 AND ID <= :max_id");
    $emp = (string)$empCode;
    if ($stmt) {
        oci_bind_by_name($stmt, ':emp_code', $emp);
        oci_bind_by_name($stmt, ':max_id', $maxId);
    }
    if (!$stmt || !oci_execute($stmt, OCI_NO_AUTO_COMMIT)) {
        logOracleError(oci_error($stmt ?: $conn), "markAllNotificationsRead.php");
        oci_rollback($conn);
        apiResponse(false, "Unable to mark the notifications as read. Please try again.", null, 500);
    }
    $count = oci_num_rows($stmt);
    if (!oci_commit($conn)) {
        oci_rollback($conn);
        apiResponse(false, "Unable to mark the notifications as read. Please try again.", null, 500);
    }
    apiResponse(true, $count === 1 ? "1 notification marked as read." : "{$count} notifications marked as read.", ['count' => $count], 200);
} catch (Throwable $e) {
    logOracleError(["message" => $e->getMessage(), "file" => $e->getFile(), "line" => $e->getLine()], "markAllNotificationsRead.php");
    apiResponse(false, "Unable to mark the notifications as read.", null, 500);
} finally {
    if (!empty($sql___func___con)) {
        oci_close($sql___func___con);
    }
}
