<?php
/*
 * Approve or reject several Outdoor Duty requests at once (Outdoor Duty Authorization page).
 * POST { action: "A" | "R", remarks, ids: [request IDs] }
 *
 * An admin (Pending Authorizations menu) may also decide requests pending with anyone.
 * Each request is checked and saved on its own (its own transaction), so one that fails or
 * is skipped does not affect the others. It must be pending with the logged-in user (as on
 * the page). A request already decided whose task is still open (a stale task) only has its
 * task closed with the remark; the request itself is not changed.
 * Response data: { done: [ids], closed: [ids], skipped: [{ id, name, reason }] }.
 */

require_once "gp_head.php";
require_once "gp_auth_common.php";
require_once __DIR__ . "/../common/taskAuthAccess.php";

const GP_BULK_MAX = 100;

$action = strtoupper(trim((string)($data['action'] ?? '')));
if (!in_array($action, ['A', 'R'], true)) {
    apiResponse(false, 'Choose approve or reject.', null, 422);
}
$remarks = trim((string)($data['remarks'] ?? ''));
if ($remarks === '') {
    apiResponse(false, 'Enter a remark.', null, 422);
}
// Saved in EPT_USER_TASKS / EPT_USER_TASKS_LOG.REMARKS: 500 BYTE (strlen counts bytes).
if (strlen($remarks) > 500) {
    apiResponse(false, 'The remark can be at most 500 characters.', null, 422);
}
$ids = array_values(array_unique(array_filter(
    array_map(static fn($id) => trim((string)$id), (array)($data['ids'] ?? [])),
    'ctype_digit'
)));
if (!$ids) {
    apiResponse(false, 'Select at least one outdoor duty request.', null, 422);
}
if (count($ids) > GP_BULK_MAX) {
    apiResponse(false, 'Select at most ' . GP_BULK_MAX . ' requests at a time.', null, 422);
}

try {
    $openTasks = gpOpenAuthTasks($empCode);
    // Admin (Pending Authorizations): also the requests pending with anyone else.
    foreach (taskAuthAdminOpenTasks((string)GP_AUTH_TASK_ID, $ids, (string)$empCode) as $tran => $taskIds) {
        if (empty($openTasks[$tran])) $openTasks[$tran] = $taskIds;
    }

    $done = [];
    $closed = [];
    $skipped = [];
    foreach ($ids as $id) {
        if (empty($openTasks[$id])) {
            $skipped[] = ['id' => $id, 'name' => '', 'reason' => 'No longer pending with you'];
            continue;
        }
        $gpass = plainRec(singRec("SELECT * FROM EPT_EMPLOYEE_GPASS WHERE ID = :p_id", [':p_id' => $id]));
        if (empty($gpass['ID'])) {
            $skipped[] = ['id' => $id, 'name' => '', 'reason' => 'Request not found'];
            continue;
        }
        $name = ucwords(strtolower((string)getEmpInfoByCode($gpass['EMP_CODE'])));

        startQry();
        if ($gpass['STATUS'] !== 'T') {
            // Decided earlier, task left open: close the task only.
            taskUpdate('C', $remarks, $openTasks[$id][0]);
            $okClose = true;
            gpCloseOtherOpenTasks($okClose, (string)$id, $openTasks[$id][0], $empCode);
            endQry();
            $closed[] = $id;
            continue;
        }
        $ok = $action === 'A'
            ? gpApproveRequest($gpass, $openTasks[$id][0], $remarks, $empCode)
            : gpRejectRequest($gpass, $openTasks[$id][0], $remarks, $empCode);
        if (!$ok) forceRollback('gp_auth_bulk ' . $action . ' ' . $id);
        endQry();

        if ($ok) {
            $done[] = $id;
        } else {
            $skipped[] = ['id' => $id, 'name' => $name, 'reason' => 'Could not be saved'];
        }
    }

    $verb = $action === 'A' ? 'approved' : 'rejected';
    $message = count($done) . ' outdoor duty request' . (count($done) === 1 ? '' : 's') . " $verb"
        . ($closed ? ', ' . count($closed) . ' already-decided task' . (count($closed) === 1 ? '' : 's') . ' closed' : '')
        . ($skipped ? ', ' . count($skipped) . ' skipped.' : '.');
    apiResponse(true, $message, ['done' => $done, 'closed' => $closed, 'skipped' => $skipped]);
} catch (Throwable $e) {
    logOracleError(['message' => $e->getMessage(), 'file' => $e->getFile(), 'line' => $e->getLine()], 'gp_auth_bulk.php');
    apiResponse(false, 'Unable to update the outdoor duty requests.', null, 500);
}
