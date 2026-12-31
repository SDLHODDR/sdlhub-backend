<?php

ob_start();

define('CURRENT_PORTAL', 'hrms');
require_once __DIR__ . "/../../config/session.php";
require_once __DIR__ . "/../../cors.php";
require_once __DIR__ . "/../../config/db.php";
require_once __DIR__ . "/../../config/validateCsrf.php";

// ePortal notifications (EPT_NOTIFICATION) are in the EPORTAL schema, HRMS ones
// (HR_NOTIFICATION) in HRMSLIVE. Querying EPT_NOTIFICATION on the HRMS connection
// failed on every ePortal page (ORA-00942).
$conn = (($_GET['portal'] ?? '') === 'eportal') ? db_eportal() : db_hrms();
$sql___func___con = $conn;

require_once __DIR__ . "/../../config/functions.php";
require_once __DIR__ . "/../../config/utils.php";

header("Content-Type: application/json");

if (!$sql___func___con) {
    apiResponse(false, "Database connection failed.", null, 500);
}

$empCode = $_SESSION['emp_code'] ?? $_SESSION['EmpCode'] ?? '';
if (empty($empCode)) {
    apiResponse(false, "Unauthorized access.", null, 401);
}
// Nothing below writes to the session: release its lock so other requests are not held up.
session_write_close();

//$data = json_decode(file_get_contents("php://input"), true);

$notifications = [];
$stmt = null;

$portalParam = $_GET['portal']? '' . $_GET['portal'] : 'hrms';
$tableNotificaiton = fetchNoficaitonTable($portalParam);

try {
    // The bell panel: every unread notification, and the read (Archived) ones of this month:
    // published or read since the 1st. Older ones are on the Notification History page
    // (getNotificationHistory.php).
    $raw_notifications= multiRec("SELECT ID, EMP_CODE, ASON_DATE, ATTN_TYPE, DESCR, VIEWED_ON
            FROM " .$tableNotificaiton. "
            WHERE EMP_CODE = :emp_code
              AND (VIEWED_ON IS NULL
                   OR ASON_DATE >= TRUNC(SYSDATE, 'MM')
                   OR VIEWED_ON >= TRUNC(SYSDATE, 'MM'))
            ORDER BY ASON_DATE DESC", [':emp_code' => $empCode]);

    $notifications = [];
    
    foreach ($raw_notifications as $rowNoti) {
        $notifications[] = [
            'ID' => $rowNoti['ID'],
            'EMP_CODE' => $rowNoti['EMP_CODE'],
            'ASON_DATE' => $rowNoti['ASON_DATE'],
            'ATTN_TYPE' => $rowNoti['ATTN_TYPE'],
            // Characters the live database cannot hold are saved as HTML number codes
            // (dbNotificationText()); multiRec() escaped their "&": undo that, the popup shows them.
            'DESCR' => preg_replace('/&amp;#(\d{2,7});/', '&#$1;', (string)$rowNoti['DESCR']),
            'VIEWED_ON' => $rowNoti['VIEWED_ON'],
        ];
    }

    apiResponse(true, "Notifications fetched successfully.", $notifications, 200);
} catch (Throwable $e) {
    logOracleError(
        [
            "message" => $e->getMessage(),
            "file" => $e->getFile(),
            "line" => $e->getLine(),
        ],
        "getNofications.php"
    );

    apiResponse(false, "Unable to load notifications.", null, 500);
} finally {
    if ($stmt) {
        oci_free_statement($stmt);
    }
    if (!empty($sql___func___con)) {
        oci_close($sql___func___con);
    }
}
