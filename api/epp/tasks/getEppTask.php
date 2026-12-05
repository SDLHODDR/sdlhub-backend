<?php
/*
 * One EPP task, for the approval screen (opened from the task list).
 * Request:  GET ?id=<BCS_USER_TASKS.ID>
 * Response: { id, group, name, proc, tranCode, description, status, createdBy, createdByName,
 *             createdOn, authByName, authOn, remarks, canDecide }
 * Anyone may look at a task of a type their profiles hold, or one they raised.
 */

require_once __DIR__ . "/../common/eppHead.php";
require_once __DIR__ . "/../common/eppTaskFlow.php";

try {
    $task = eppTaskLoad((string)($_GET['id'] ?? ''), $empCode);
    $me = mb_strtoupper($empCode);
    if (!$task || (!eppTaskHasProfile($task['taskTypeId'], $empCode) && mb_strtoupper($task['createdBy']) !== $me)) {
        apiResponse(false, "This task doesn't exist or isn't yours to see.", null, 404);
    }
    unset($task['taskTypeId']);
    apiResponse(true, "Task loaded.", $task);
} catch (Throwable $e) {
    error_log("getEppTask: " . $e->getMessage());
    apiResponse(false, "Unable to load the task.", null, 500);
}
