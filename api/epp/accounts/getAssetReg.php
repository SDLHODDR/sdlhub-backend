<?php
/*
 * Accounts > Asset > Asset Register.
 * Request:  GET [?id=<asset ID>]   from the menu: the site's assets [and that one]
 *           GET ?task=<user task>  from the "asset_register" task: its asset, read-only
 *           GET ?search=item|supp&q=  the new asset's item / supplier picker: [{value, label}]
 * Response: { list, asset, sizes, canEdit, canSend, itemGroups, locations, assetTypes, deprTypes, currencies, deprGroups }
 */

require_once __DIR__ . "/assetRegCommon.php";

try {
    $site = (string)($_SESSION['epp_context']['site'] ?? '');
    $taskId = trim((string)($_GET['task'] ?? ''));
    if ($taskId !== '') {
        $task = eppTaskLoad($taskId, $empCode);
        if (!$task || $task['group'] !== EPP_ASR_TASK) {
            apiResponse(false, "This asset register task wasn't found.", null, 404);
        }
        $asset = eppAsrRow($task['tranCode']);
        if (!$asset) {
            apiResponse(false, "This task's asset no longer exists.", null, 404);
        }
        apiResponse(true, "OK", eppAsrLoad($site, $asset, false, false));
    }

    $canEdit = eppItemAccess($empCode, EPP_ASR_PROC, EPP_ASR_SCREEN, EPP_ASR_TASK) === 'edit';
    // The new asset's item / supplier pickers.
    $search = trim((string)($_GET['search'] ?? ''));
    if ($search === 'item' || $search === 'supp') {
        $q = (string)($_GET['q'] ?? '');
        apiResponse(true, "OK", $search === 'item' ? eppItemSearch($q) : eppAsrSupplierSearch($q));
    }
    if ($site === '') {
        apiResponse(false, "Please choose your EPP year and site first.", null, 400);
    }
    $id = trim((string)($_GET['id'] ?? ''));
    $asset = $id === '' ? null : eppAsrRow($id);
    if ($id !== '' && (!$asset || $asset['site'] !== $site)) {
        apiResponse(false, "This asset wasn't found at your site.", null, 404);
    }
    apiResponse(true, "OK", eppAsrLoad($site, $asset, $canEdit));
} catch (Throwable $e) {
    error_log("getAssetReg: " . $e->getMessage());
    apiResponse(false, "Unable to load the asset register. Please try again.", null, 500);
}
