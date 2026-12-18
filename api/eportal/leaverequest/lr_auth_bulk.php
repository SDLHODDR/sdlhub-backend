<?php
/*
 * Approve or reject several leave requests at once (Leaves Authorization page).
 * POST { action: "A" | "R", remarks, ids: [request IDs] }
 *
 * An admin (Pending Authorizations menu) may also decide requests pending with anyone.
 * Each request is checked and saved on its own (its own transaction), so one that
 * fails or is skipped does not affect the others:
 *  - it must be pending with the logged-in user (as on the page);
 *  - Approve skips a request without enough balance; it is approved one by one from the
 *    popup. Applied late or a teammate on leave is only a warning. Reject needs a remark, which is sent to the employee.
 *  - A request that was already decided but whose task is still open (a stale task) only
 *    has its task closed with the remark; the leave and balance are not touched.
 * Response data: { done: [ids], closed: [ids], skipped: [{ id, name, reason }] }.
 */

require_once "lr_head.php";
require_once "lr_auth_common.php";
require_once __DIR__ . "/../common/taskAuthAccess.php";

const LR_BULK_MAX = 100;

$action = strtoupper(trim((string)($data['action'] ?? '')));
if (!in_array($action, ['A', 'R'], true)) {
    apiResponse(false, 'Choose approve or reject.', null, 422);
}
$remarks = trim((string)($data['remarks'] ?? ''));
if ($action === 'R' && $remarks === '') {
    apiResponse(false, 'Enter a remark for the rejection.', null, 422);
}
if (strlen($remarks) > 200) {
    apiResponse(false, 'The remark can be at most 200 characters.', null, 422);
}
$ids = array_values(array_unique(array_filter(
    array_map(static fn($id) => trim((string)$id), (array)($data['ids'] ?? [])),
    'ctype_digit'
)));
if (!$ids) {
    apiResponse(false, 'Select at least one leave request.', null, 422);
}
if (count($ids) > LR_BULK_MAX) {
    apiResponse(false, 'Select at most ' . LR_BULK_MAX . ' leave requests at a time.', null, 422);
}

try {
    $openTasks = lrOpenLeaveTasks($empCode);
    // Admin (Pending Authorizations): also the requests pending with anyone else.
    foreach (taskAuthAdminOpenTasks((string)LR_LEAVE_TASK_ID, $ids, (string)$empCode) as $tran => $taskIds) {
        $openTasks[$tran] = $openTasks[$tran] ?? $taskIds[0];
    }
    // Checks for the requests still pending (approve skips those lrBulkBlock() stops).
    $checks = [];
    foreach (lrInsights(array_values(array_filter($ids, static fn($id) => isset($openTasks[$id])))) as $item) {
        $checks[$item['id']] = $item;
    }
    // Earliest leave first, as the balance check reserves the requests ahead of each one.
    usort($ids, static function ($a, $b) use ($checks) {
        $fa = $checks[$a]['fromIso'] ?? '9999-12-31';
        $fb = $checks[$b]['fromIso'] ?? '9999-12-31';
        return $fa <=> $fb ?: (int)$a <=> (int)$b;
    });

    // Decided requests whose task is still open (stale tasks): status by ID.
    $staleIds = array_values(array_filter($ids, static fn($id) => isset($openTasks[$id]) && !isset($checks[$id])));
    $staleStatus = [];
    if ($staleIds) {
        foreach (multiRec("SELECT ID, STATUS FROM EPT_BCS_EMP_LEAVES_TEMP WHERE ID IN (" . lrInList($staleIds) . ")") ?: [] as $row) {
            $staleStatus[(string)$row['ID']] = $row['STATUS'];
        }
    }

    $done = [];
    $closed = [];
    $skipped = [];
    foreach ($ids as $id) {
        $item = $checks[$id] ?? null;
        if (isset($openTasks[$id]) && !$item && isset($staleStatus[$id]) && $staleStatus[$id] !== 'T') {
            // Only the task is closed (the request itself was decided earlier).
            startQry();
            taskUpdate('C', $remarks !== '' ? $remarks : null, $openTasks[$id]);
            endQry();
            $closed[] = $id;
            continue;
        }
        if (!isset($openTasks[$id]) || !$item) {
            $skipped[] = ['id' => $id, 'name' => $item['name'] ?? '', 'reason' => 'No longer pending with you'];
            continue;
        }
        $block = $action === 'A' ? lrBulkBlock($item) : null;
        if ($block) {
            $skipped[] = ['id' => $id, 'name' => $item['name'], 'reason' => $block['text']];
            continue;
        }

        startQry();
        // Locked, so the HOD and an admin cannot decide it at the same time.
        $leave = lrLockRequest((string)$id);
        if (empty($leave['ID']) || $leave['STATUS'] !== 'T') {
            forceRollback('lr_auth_bulk not pending ' . $id);
            endQry(); // ends the transaction and releases the lock
            $skipped[] = ['id' => $id, 'name' => $item['name'], 'reason' => 'No longer pending'];
            continue;
        }
        $ok = $action === 'A'
            ? lrApproveRequest($leave, $openTasks[$id], $remarks !== '' ? $remarks : null, (string)$empCode)
            : lrRejectRequest($leave, $openTasks[$id], $remarks, $empCode);
        if (!$ok) forceRollback('lr_auth_bulk ' . $action . ' ' . $id);
        $ok = endQry() && $ok;

        if ($ok) {
            $done[] = $id;
        } else {
            $skipped[] = ['id' => $id, 'name' => $item['name'], 'reason' => 'Could not be saved'];
        }
    }

    $verb = $action === 'A' ? 'approved' : 'rejected';
    $message = count($done) . ' leave request' . (count($done) === 1 ? '' : 's') . " $verb"
        . ($closed ? ', ' . count($closed) . ' already-decided task' . (count($closed) === 1 ? '' : 's') . ' closed' : '')
        . ($skipped ? ', ' . count($skipped) . ' skipped.' : '.');
    apiResponse(true, $message, ['done' => $done, 'closed' => $closed, 'skipped' => $skipped]);
} catch (Throwable $e) {
    logOracleError(['message' => $e->getMessage(), 'file' => $e->getFile(), 'line' => $e->getLine()], 'lr_auth_bulk.php');
    apiResponse(false, 'Unable to update the leave requests.', null, 500);
}
