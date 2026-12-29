<?php
/*
 * Accounts > Asset > Asset Sales.
 * Request:  GET [?id=<sale ID>]                 the site's sales [and that one]
 *           GET ?search=cust&q=                  the customer picker: [{value, label}]
 *           GET ?calc=1&code&cust&env&sale&date[&id]  what the form shows for the picks: {chap, class, envs, env,
 *                                                book, tax, total, profit, loss} (the tax worked out, nothing kept)
 * Response: { list, sale, assets, envs, accounts, costCentres, canEdit }
 */

require_once __DIR__ . "/assetSaleCommon.php";

try {
    $canEdit = eppItemAccess($empCode, EPP_ASL_PROC, EPP_ASL_SCREEN) === 'edit';
    if (trim((string)($_GET['search'] ?? '')) === 'cust') {
        apiResponse(true, "OK", eppAslCustomerSearch((string)($_GET['q'] ?? '')));
    }
    $site = (string)($_SESSION['epp_context']['site'] ?? '');
    if ($site === '') {
        apiResponse(false, "Please choose your EPP year and site first.", null, 400);
    }
    $id = trim((string)($_GET['id'] ?? ''));
    $sale = $id === '' ? null : eppAslRow($id);
    if ($id !== '' && (!$sale || $sale['site'] !== $site)) {
        apiResponse(false, "This sale wasn't found at your site.", null, 404);
    }
    if (!empty($_GET['calc'])) {
        $calc = eppAslCalc($_GET, $site, $empCode, $sale['tranId'] ?? '');
        oci_rollback($sql___func___con);
        apiResponse(true, "OK", $calc);
    }
    apiResponse(true, "OK", eppAslLoad($site, $sale, $canEdit));
} catch (Throwable $e) {
    eppAcFail($e, "getAssetSale", "Unable to load the asset sales. Please try again.");
}
