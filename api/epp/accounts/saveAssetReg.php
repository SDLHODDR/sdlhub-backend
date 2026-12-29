<?php
/*
 * Accounts > Asset > Asset Register, from the menu.
 * Request:  POST { action: "save" | "send", id ('' with save: a new asset), ...the form (save) }
 * Response: as getAssetReg.php ?id=
 */

require_once __DIR__ . "/assetRegCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppItemAccess($empCode, EPP_ASR_PROC, EPP_ASR_SCREEN, null, true);
    $site = (string)($_SESSION['epp_context']['site'] ?? '');
    $id = trim((string)($data['id'] ?? ''));
    $action = trim((string)($data['action'] ?? ''));
    if ($site === '') {
        apiResponse(false, "Please choose your EPP year and site first.", null, 400);
    }
    if ($id === '' && $action === 'save') {
        // Nothing open: a new asset (its code is checked unique under the lock).
        $none = [];
        eppTaskExec("LOCK TABLE BCS_ASSET_REGISTER IN EXCLUSIVE MODE", $none);
        $id = eppAsrSave(null, $data, $site, $empCode);
        $message = "Asset added.";
    } else {
        $lock = [':p_id' => $id];
        $asset = ctype_digit($id) && eppTaskExec("UPDATE BCS_ASSET_REGISTER SET STATUS = STATUS WHERE ID = TO_NUMBER(:p_id)", $lock)
            ? eppAsrRow($id) : null;
        if (!$asset || $asset['site'] !== $site) {
            apiResponse(false, "This asset wasn't found at your site.", null, 404);
        }
        if ($action === 'save') {
            eppAsrSave($asset, $data, $site, $empCode);
            $message = "Saved.";
        } elseif ($action === 'send') {
            eppAsrSend($asset, $empCode);
            $message = "Sent for authorization.";
        } else {
            apiResponse(false, "Invalid action.", null, 400);
        }
    }
    oci_commit($sql___func___con);
    apiResponse(true, $message, eppAsrLoad($site, eppAsrRow($id), true));
} catch (Throwable $e) {
    eppAcFail($e, "saveAssetReg", "Unable to save the asset. Please try again.");
}
