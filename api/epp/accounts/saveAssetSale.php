<?php
/*
 * Accounts > Asset > Asset Sales: saves a sale.
 * Request:  POST { id ('' = a new sale), code, cust, date, env, sale, acctPl, cctrPl, acctLoss, cctrLoss }
 * Response: as getAssetSale.php ?id=
 */

require_once __DIR__ . "/assetSaleCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppItemAccess($empCode, EPP_ASL_PROC, EPP_ASL_SCREEN, null, true);
    [$site] = eppAcSite();
    $id = trim((string)($data['id'] ?? ''));
    // One sale per asset and the running number: under the table lock.
    $none = [];
    eppTaskExec("LOCK TABLE BCS_ASSET_SALES IN EXCLUSIVE MODE", $none);
    $sale = null;
    if ($id !== '') {
        $sale = eppAslRow($id);
        if (!$sale || $sale['site'] !== $site) {
            eppAslFail("This sale wasn't found at your site.", [], 404);
        }
    }
    $id = eppAslSave($sale, $data, $site, $empCode);
    oci_commit($sql___func___con);
    apiResponse(true, $sale ? "Saved." : "Asset sale added.", eppAslLoad($site, eppAslRow($id), true));
} catch (Throwable $e) {
    eppAcFail($e, "saveAssetSale", "Unable to save the asset sale. Please try again.");
}
