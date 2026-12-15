<?php
/*
 * Checks for the Leaves Authorization page (lr_auth_common.php lrInsights()).
 * POST { ids: [request IDs] }                                   -> list: checks per request
 * POST { ids: [one ID], detail: true, history_days: 90|180|365 } -> popup: also balances,
 *                                                                  leave history, team leave
 * Only requests pending with the logged-in user are returned; an admin (Pending Authorizations
 * menu) also gets the ones pending with anyone else. A request whose task is still
 * open but which was already decided comes back as { id, closed: "Already approved" ... }.
 */

require_once "lr_head.php";
require_once "lr_auth_common.php";
require_once __DIR__ . "/../common/taskAuthAccess.php";

try {
    $openTasks = lrOpenLeaveTasks($empCode);
    $ids = array_values(array_filter(
        array_map(static fn($id) => trim((string)$id), (array)($data['ids'] ?? [])),
        'ctype_digit'
    ));
    // Admin (Pending Authorizations): also the requests pending with anyone else.
    // Looked up only when a request is not the user's own.
    $others = array_values(array_filter($ids, static fn($id) => !isset($openTasks[$id])));
    if ($others) {
        foreach (taskAuthAdminOpenTasks((string)LR_LEAVE_TASK_ID, $others, (string)$empCode) as $tran => $taskIds) {
            $openTasks[$tran] = $taskIds[0];
        }
    }
    $ids = array_values(array_filter($ids, static fn($id) => isset($openTasks[$id])));
    $detail = !empty($data['detail']);
    $historyDays = (int)($data['history_days'] ?? 90);
    if (!in_array($historyDays, [90, 180, 365], true)) $historyDays = 90;
    if ($detail) $ids = array_slice($ids, 0, 1);

    $items = $ids ? lrInsights($ids, $detail, $historyDays) : [];
    foreach ($items as &$item) {
        $item['taskId'] = $openTasks[$item['id']];
    }
    unset($item);

    // Requests whose task is still open but which were already decided (stale tasks).
    $found = array_column($items, 'id');
    $missing = array_values(array_diff($ids, $found));
    if ($missing && !$detail) {
        $closedLabels = ['A' => 'Already approved', 'R' => 'Already rejected', 'X' => 'Cancelled'];
        foreach (multiRec("SELECT ID, STATUS FROM EPT_BCS_EMP_LEAVES_TEMP WHERE ID IN (" . lrInList($missing) . ")") ?: [] as $row) {
            $items[] = [
                'id' => (string)$row['ID'],
                'taskId' => $openTasks[(string)$row['ID']],
                'closed' => $closedLabels[$row['STATUS']] ?? 'No longer pending',
                'exceptions' => [],
            ];
        }
    }

    apiResponse(true, 'Leave checks fetched successfully.', ['items' => $items]);
} catch (Throwable $e) {
    logOracleError(['message' => $e->getMessage(), 'file' => $e->getFile(), 'line' => $e->getLine()], 'lr_auth_insights.php');
    apiResponse(false, 'Unable to load the leave checks.', null, 500);
}
