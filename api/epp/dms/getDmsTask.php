<?php
/*
 * DMS Task (old proj_trandetail.php): one stage of a DMS run, opened from its
 * "project_tran_task" task. Its employee (or the DMS owner) records progress here.
 * Request:  GET ?id=<stage row id (the task's TRAN_CODE)>
 * Response: { record: (eppDmsTaskRecord) }
 */

require_once __DIR__ . "/dmsCommon.php";

try {
    $record = eppDmsTaskRecord(trim((string)($_GET['id'] ?? '')), $empCode, eppDmsMenuUser($empCode));
    if (!$record) {
        apiResponse(false, "This DMS task was not found, or isn't yours.", null, 404);
    }
    apiResponse(true, "DMS Task", ['record' => $record]);
} catch (Throwable $e) {
    error_log("getDmsTask: " . $e->getMessage());
    apiResponse(false, "Unable to load the DMS task.", null, 500);
}
