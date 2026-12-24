<?php
/*
 * Accounts > Asset > Asset Install: saves an install.
 * Request:  POST { id ('' = a new install), code, instDate, useDate, location, descr, original, install, remarks }
 * Response: as getAssetInstall.php ?id=
 */

require_once __DIR__ . "/assetInstallCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppItemAccess($empCode, EPP_ASI_PROC, EPP_ASI_SCREEN, null, true);
    [$site, , $curr] = eppAcSite();
    $id = trim((string)($data['id'] ?? ''));
    // One install per asset: checked under the table lock.
    $none = [];
    eppTaskExec("LOCK TABLE BCS_ASSET_INSTALL IN EXCLUSIVE MODE", $none);
    $install = null;
    if ($id !== '') {
        $install = eppAsiRow($id);
        if (!$install || $install['site'] !== $site) {
            eppAsiFail("This install wasn't found at your site.", [], 404);
        }
    }
    $id = eppAsiSave($install, $data, $site, $curr, $empCode);
    oci_commit($sql___func___con);
    apiResponse(true, $install ? "Saved." : "Asset install added.", eppAsiLoad($site, eppAsiRow($id), true));
} catch (Throwable $e) {
    eppAcFail($e, "saveAssetInstall", "Unable to save the asset install. Please try again.");
}
