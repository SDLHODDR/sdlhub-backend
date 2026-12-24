<?php
/*
 * Accounts > Asset > Add Asset.
 * Request:  GET ?task=<user task ID>   the task's GRN (add_asset: its rows are made on first opening)
 *           GET [?grn=<GRN>]           from the menu: the site's asset GRNs [and that GRN's rows, made on first opening]
 * Response: { list, grn, rows, status, statusText, actions, assets, canEdit, canSend }
 */

require_once __DIR__ . "/assetAddCommon.php";

try {
    $site = (string)($_SESSION['epp_context']['site'] ?? '');
    $taskId = trim((string)($_GET['task'] ?? ''));
    if ($taskId !== '') {
        [$task, $grn] = eppAadTaskFor($taskId, $empCode);
        if ($task['group'] === EPP_AAD_TASK && $task['status'] === 'O' && $task['canDecide']) {
            $lock = [];
            eppTaskExec("LOCK TABLE BCS_ASSET_REGISTER_DET IN EXCLUSIVE MODE", $lock);
            eppAadPrepare($grn['grn'], $empCode);
            oci_commit($sql___func___con);
        }
        apiResponse(true, "OK", ['list' => []] + eppAadView($grn, $task, $site));
    }

    $canEdit = eppItemAccess($empCode, EPP_AAD_PROC, EPP_AAD_SCREEN, EPP_AAD_TASK) === 'edit';
    if ($site === '') {
        apiResponse(false, "Please choose your EPP year and site first.", null, 400);
    }
    $no = trim((string)($_GET['grn'] ?? ''));
    $grn = $no === '' ? null : eppAadGrn($no);
    if ($no !== '' && (!$grn || $grn['site'] !== $site)) {
        apiResponse(false, "This GRN wasn't found at your site.", null, 404);
    }
    if ($grn && $canEdit) {
        // First opening of the GRN: its rows, as from the task (the old page's Get Data).
        $lock = [];
        eppTaskExec("LOCK TABLE BCS_ASSET_REGISTER_DET IN EXCLUSIVE MODE", $lock);
        eppAadPrepare($grn['grn'], $empCode);
        oci_commit($sql___func___con);
    }
    apiResponse(true, "OK", ['list' => eppAadList($site)] + eppAadView($grn, null, $site, $canEdit));
} catch (Throwable $e) {
    error_log("getAssetAdd: " . $e->getMessage());
    apiResponse(false, "Unable to load the assets. Please try again.", null, 500);
}
