<?php
/*
 * Mark the post meeting remarks of several Outdoor Duty reviews (task 21) as read at once
 * (Maintenance > Pending Authorizations). Same steps as "Mark as Read" in the popup
 * (gp_svauth.php closeTask -> gpMarkReviewRead).
 * POST { task_ids: [EPT_USER_TASKS.ID] }
 * Each review must be pending with the user, or the user is an admin. Each is saved on its
 * own (its own transaction), so one that fails does not affect the others.
 * Response data: { done: [task ids], skipped: [{ id, reason }] }.
 */

require_once "gp_head.php";
require_once "gp_auth_common.php";
require_once __DIR__ . "/../common/taskAuthAccess.php";

const GP_READ_BULK_MAX = 100;

$taskIds = array_values(array_unique(array_filter(
    array_map(static fn($id) => trim((string)$id), (array)($data['task_ids'] ?? [])),
    'ctype_digit'
)));
if (!$taskIds) {
    apiResponse(false, 'Select at least one review.', null, 422);
}
if (count($taskIds) > GP_READ_BULK_MAX) {
    apiResponse(false, 'Select at most ' . GP_READ_BULK_MAX . ' reviews at a time.', null, 422);
}

try {
    $done = [];
    $skipped = [];
    foreach ($taskIds as $taskId) {
        $task = taskAuthCanAct($taskId, GP_TASK_REVIEW, (string)$empCode);
        if (empty($task['ID'])) {
            $skipped[] = ['id' => $taskId, 'reason' => 'No longer pending with you'];
            continue;
        }
        startQry();
        gpMarkReviewRead($task, (string)$empCode);
        if (endQry('Post meeting remarks read')) {
            $done[] = $taskId;
        } else {
            $skipped[] = ['id' => $taskId, 'reason' => 'Could not be saved'];
        }
    }
    $message = count($done) . ' review' . (count($done) === 1 ? '' : 's') . ' marked as read'
        . ($skipped ? ', ' . count($skipped) . ' skipped.' : '.');
    apiResponse((bool)$done, $message, ['done' => $done, 'skipped' => $skipped]);
} catch (Throwable $e) {
    logOracleError(['message' => $e->getMessage(), 'file' => $e->getFile(), 'line' => $e->getLine()], 'gp_review_read_bulk.php');
    apiResponse(false, 'Unable to mark the remarks as read.', null, 500);
}
