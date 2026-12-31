<?php
/*
 * EPP > System > Reports > Error Logs > Application Error Logs (new screen, menu proc "app_error_log"): one day's EPP
 * error log, as ePortal's Application Error Logs shows ePortal's. EPP's errors are written
 * by EPPLIVE.ERROR_LOG to EPP_LOG_DIR (config/logger.php); the reading is shared with
 * ePortal: config/errorLogReader.php (ERROR_LOG.READ only reads the file).
 *
 * Only users whose EPP profiles have this screen may read it: the log holds queries and
 * employee codes.
 *
 * POST JSON { "logDate": "2026-07-16" }   (default: today)
 * -> { status, logDate, total, logs: [...], message }   (as ePortal's getErrorLogs.php)
 */

require_once __DIR__ . "/../common/eppHead.php";
require_once __DIR__ . "/../../config/errorLogReader.php";

const EPP_ERROR_LOG_PROC = 'app_error_log';

$access = multiRec(
    "SELECT 1 AS OK
       FROM BCS_USER_RIGHTS B
       JOIN BCS_PROFILE_MENU C ON C.PROFILE_ID = B.PROFILE_ID AND C.STATUS = 'A'
       JOIN BCS_SUBMENU F ON F.ID = C.SUB_MENU_ID AND F.STATUS = 'A'
      WHERE TRIM(B.USER_CODE) = :p_emp_code AND NVL(B.STATUS, 'A') = 'A'
        AND LOWER(TRIM(F.PROC)) = :p_proc
        AND ROWNUM = 1",
    [':p_emp_code' => $empCode, ':p_proc' => EPP_ERROR_LOG_PROC]
);
if (empty($access)) {
    apiResponse(false, "You don't have access to the Application Error Logs.", null, 403);
}

$selectedDate = (string)($data["logDate"] ?? date("Y-m-d"));

try {
    $reply = errorLogReadDay($sql___func___con, $selectedDate, "EPP_LOG_DIR");
    echo json_encode($reply, JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    // A known setup problem (422) is a normal reply the page shows; anything else is a 500.
    http_response_code($e->getCode() === 422 ? 200 : 500);
    if ($e->getCode() !== 422) {
        error_log("epp getErrorLogs: " . $e->getMessage());   // not logOracleError: that writes to this same log
    }
    echo json_encode([
        "status"  => false,
        "logs"    => [],
        "logDate" => "",
        "message" => $e->getCode() === 422 || strpos($e->getMessage(), "Invalid date") === 0
            ? $e->getMessage()
            : "Unable to read the error log.",
    ], JSON_UNESCAPED_UNICODE);
}
exit;
