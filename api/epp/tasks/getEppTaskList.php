<?php
/*
 * GET ?kind=auth|rejected|mine&task=<task type ID>: the tasks of one task type for the
 * chosen EPP company and year (the old task_list.php).
 */

require_once __DIR__ . "/eppTaskCommon.php";

$kind = (string)($_GET['kind'] ?? '');
$taskId = (string)($_GET['task'] ?? '');

if (!in_array($kind, EPP_TASK_KINDS, true) || !ctype_digit($taskId)) {
    apiResponse(false, "Invalid task.", null, 400);
}

try {
    $task = multiRec(
        "SELECT tm.TASK_DESC, tm.PROG_URL, m.MOD_NAME FROM BCS_TASK_MASTER tm LEFT JOIN BCS_MODULES m ON m.ID = tm.MOD_ID WHERE tm.ID = :p_task_id",
        [':p_task_id' => $taskId]
    )[0] ?? null;
    if (!$task) {
        apiResponse(false, "Task not found.", null, 404);
    }

    apiResponse(true, "", [
        'kind'   => $kind,
        // proc: the screen (old page) a task opens in, for the list's Open button.
        'task'   => ['id' => $taskId, 'name' => $task['TASK_DESC'], 'module' => $task['MOD_NAME'],
                     'proc' => trim((string)($task['PROG_URL'] ?? ''))],
        'rows'   => eppTaskRows($kind, $taskId, $empCode, $eppContext),
    ]);
} catch (Throwable $e) {
    apiResponse(false, "Unable to load the tasks.", null, 500, ['exception' => $e->getMessage()]);
}
