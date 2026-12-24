<?php
/*
 * Accounts > Asset > Asset Install.
 * Request:  GET [?id=<install ID>]   the site's installs [and that one]
 * Response: { list, install, assets, locations, sizes, canEdit }
 */

require_once __DIR__ . "/assetInstallCommon.php";

try {
    $canEdit = eppItemAccess($empCode, EPP_ASI_PROC, EPP_ASI_SCREEN) === 'edit';
    $site = (string)($_SESSION['epp_context']['site'] ?? '');
    if ($site === '') {
        apiResponse(false, "Please choose your EPP year and site first.", null, 400);
    }
    $id = trim((string)($_GET['id'] ?? ''));
    $install = $id === '' ? null : eppAsiRow($id);
    if ($id !== '' && (!$install || $install['site'] !== $site)) {
        apiResponse(false, "This install wasn't found at your site.", null, 404);
    }
    apiResponse(true, "OK", eppAsiLoad($site, $install, $canEdit));
} catch (Throwable $e) {
    error_log("getAssetInstall: " . $e->getMessage());
    apiResponse(false, "Unable to load the asset installs. Please try again.", null, 500);
}
