<?php
/*
 * Approve or reject several ticket requests at once (Ticket Booking Authorization page,
 * e.g. all the tickets of one trip / one person).
 * POST { action: "A" | "R", remarks, task_ids: [EPT_USER_TASKS.ID of the 346 tasks] }
 *
 * Each request is checked and saved on its own (its own transaction), so one that fails
 * or is no longer pending does not affect the others. Same steps as the single popup
 * (tb_auth_common.php).
 * Response data: { done: [task ids], skipped: [{ id, reason }] }.
 */

require_once "tb_head.php";
require_once "tb_auth_common.php";
require_once __DIR__ . "/../common/taskAuthAccess.php";

const TB_BULK_MAX = 50;

$action = strtoupper(trim((string)($data['action'] ?? '')));
if (!in_array($action, ['A', 'R'], true)) {
    apiResponse(false, 'Choose authorize or reject.', null, 422);
}
$remarks = trim((string)($data['remarks'] ?? ''));
if ($action === 'R' && $remarks === '') {
    apiResponse(false, 'Enter the reason for rejection.', null, 422);
}
if (strlen($remarks) > TB_AUTH_REMARKS_MAX) {
    apiResponse(false, 'The remark can be at most ' . TB_AUTH_REMARKS_MAX . ' characters.', null, 422);
}
$taskIds = array_values(array_unique(array_filter(
    array_map(static fn($id) => trim((string)$id), (array)($data['task_ids'] ?? [])),
    'ctype_digit'
)));
if (!$taskIds) {
    apiResponse(false, 'Select at least one ticket request.', null, 422);
}
if (count($taskIds) > TB_BULK_MAX) {
    apiResponse(false, 'Select at most ' . TB_BULK_MAX . ' requests at a time.', null, 422);
}

try {
    $done = [];
    $skipped = [];
    foreach ($taskIds as $taskId) {
        $userTask = tbOpenAuthTask($taskId, (string)$empCode);
        if (empty($userTask['ID'])) {
            // Admin (Pending Authorizations): a task pending with anyone else.
            $userTask = taskAuthCanAct($taskId, '346', (string)$empCode);
        }
        if (empty($userTask['ID'])) {
            $skipped[] = ['id' => $taskId, 'reason' => 'No longer pending with you'];
            continue;
        }

        startQry();
        $problem = tbDecide($userTask, $action, $remarks !== '' ? $remarks : null, (string)$empCode);
        if ($problem !== null) {
            endQry();
            $skipped[] = ['id' => $taskId, 'reason' => $problem];
            continue;
        }
        if (endQry()) {
            $done[] = $taskId;
        } else {
            $skipped[] = ['id' => $taskId, 'reason' => 'Could not be saved'];
        }
    }

    $verb = $action === 'A' ? 'authorized' : 'rejected';
    $message = count($done) . ' ticket request' . (count($done) === 1 ? '' : 's') . " $verb"
        . ($skipped ? ', ' . count($skipped) . ' skipped.' : '.');
    apiResponse((bool)$done, $message, ['done' => $done, 'skipped' => $skipped]);
} catch (Throwable $e) {
    logOracleError(['message' => $e->getMessage(), 'file' => $e->getFile(), 'line' => $e->getLine()], 'tb_svauth_bulk.php');
    apiResponse(false, 'Unable to update the ticket requests.', null, 500);
}
