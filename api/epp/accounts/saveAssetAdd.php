<?php
/*
 * Accounts > Asset > Add Asset, from the "add_asset" task or the menu.
 * Request:  POST { action: "save" | "send", task | grn, rows: [{id, action (A|M|O|N), target}] (save) }
 * Response: the page's data again (as getAssetAdd.php ?task=)
 */

require_once __DIR__ . "/assetAddCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    $action = trim((string)($data['action'] ?? ''));
    $site = (string)($_SESSION['epp_context']['site'] ?? '');
    $taskId = trim((string)($data['task'] ?? ''));
    $task = null;
    if ($taskId !== '') {
        [$task, $grn] = eppAadTaskFor($taskId, $empCode);
        if ($task['group'] !== EPP_AAD_TASK) {
            apiResponse(false, "These assets are authorized from the task's Authorize / Reject.", null, 400);
        }
        if ($task['status'] !== 'O') {
            apiResponse(false, "This task is already closed.", null, 409);
        }
        if (!$task['canDecide']) {
            apiResponse(false, "This add asset task isn't yours.", null, 403);
        }
    } else {
        // From the menu.
        eppItemAccess($empCode, EPP_AAD_PROC, EPP_AAD_SCREEN, null, true);
        $grn = eppAadGrn(trim((string)($data['grn'] ?? '')));
        if (!$grn || $site === '' || $grn['site'] !== $site) {
            apiResponse(false, "This GRN wasn't found at your site.", null, 404);
        }
    }
    $lock = [];
    eppTaskExec("LOCK TABLE BCS_ASSET_REGISTER_DET IN EXCLUSIVE MODE", $lock);
    if ($action === 'save') {
        eppAadSave($grn, is_array($data['rows'] ?? null) ? $data['rows'] : [], $empCode);
        $message = "Saved.";
    } elseif ($action === 'send') {
        eppAadSend($task, $grn, $empCode);
        $message = "Sent for authorization.";
    } else {
        apiResponse(false, "Invalid action.", null, 400);
    }
    oci_commit($sql___func___con);
    apiResponse(true, $message, $task
        ? ['list' => []] + eppAadView($grn, eppTaskLoad($task['id'], $empCode), $site)
        : ['list' => eppAadList($site)] + eppAadView($grn, null, $site, true));
} catch (Throwable $e) {
    eppAcFail($e, "saveAssetAdd", "Unable to save the assets. Please try again.");
}
