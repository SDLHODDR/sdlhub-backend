<?php

// ini_set('display_errors', 1);
// error_reporting(E_ALL);

define('CURRENT_PORTAL', 'hrms');
require_once __DIR__ . "/../../config/session.php";
require_once __DIR__ . "/../../cors.php";
require_once __DIR__ . "/../../config/db.php";
require_once __DIR__ . "/../../config/validateCsrf.php";

// ePortal notifications (EPT_NOTIFICATION) are in the EPORTAL schema, HRMS ones
// (HR_NOTIFICATION) in HRMSLIVE. Querying EPT_NOTIFICATION on the HRMS connection
// failed on every ePortal page (ORA-00942).
// The portal comes in the URL; the request body is accepted too.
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

$empCode = $_SESSION['emp_code'] ?? $_SESSION['EmpCode'] ?? '';
if (empty($empCode)) {
    apiResponse(false, "Unauthorized access.", null, 401);
}
// Nothing below writes to the session: release its lock so other requests are not held up.
session_write_close();

$notifyId = trim((string)($data['ID'] ?? ''));
if (!ctype_digit($notifyId)) {
    apiResponse(false, "A valid notification ID is required.", null, 400);
}

$tableNotificaiton = fetchNoficaitonTable($portalParam !== '' ? $portalParam : 'hrms');

try {
    startQry();
    // Only the user's own notification; the returned ID shows that one was updated.
    $updatedId = executeQry("UPDATE " . $tableNotificaiton . "
            SET VIEWED_ON = NVL(VIEWED_ON, SYSDATE)
            WHERE ID = :id AND EMP_CODE = :emp_code
            RETURNING ID INTO :updatedId", 'updatedId', '',
        [':id' => $notifyId, ':emp_code' => (string)$empCode]);

    if (!endQry() || !$updatedId) {
        apiResponse(false, "Unable to mark the notification as read. Please try again.", null, 200);
    }
    apiResponse(true, "Notification marked as read.", ['ID' => $notifyId], 200);
} catch (Throwable $e) {
    logOracleError(
        [
            "message" => $e->getMessage(),
            "file" => $e->getFile(),
            "line" => $e->getLine(),
        ],
        "markNotificationRead.php"
    );

    apiResponse(false, "Unable to mark notification as read.", null, 500);
} finally {
    if (!empty($sql___func___con)) {
        oci_close($sql___func___con);
    }
}