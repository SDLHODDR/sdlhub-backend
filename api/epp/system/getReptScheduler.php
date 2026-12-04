<?php
/*
 * Report Scheduler: one schedule.
 * Request:  GET ?id=
 * Response: the schedule (see eppRsGet in reptSchedulerCommon.php)
 */

require_once __DIR__ . "/reptSchedulerCommon.php";

try {
    $id = trim((string)($_GET['id'] ?? ''));
    if (!ctype_digit($id)) {
        apiResponse(false, "Please select a schedule.", null, 400);
    }
    $row = eppRsGet($id);
    if (!$row) {
        apiResponse(false, "This schedule no longer exists. Please reload.", null, 404);
    }
    apiResponse(true, "Schedule loaded.", $row);
} catch (Throwable $e) {
    error_log("getReptScheduler: " . $e->getMessage());
    apiResponse(false, "Unable to load the schedule.", null, 500);
}
