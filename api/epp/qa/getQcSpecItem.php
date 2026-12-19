<?php
/*
 * QC Item Specs: the picker and one item.
 * Request:  GET                 { canEdit, site, list, sizes }
 *           GET ?item=<code>    { item, specs, specOpts, tableOpts } (see eppQsiLoad)
 *           GET ?new=1&q=       the company's items with no tests yet (EppSearchSelect)
 */

require_once __DIR__ . "/qcSpecItemCommon.php";

try {
    $canEdit = eppQsiAccess($empCode) === 'edit';
    $site = eppQsiSite();
    if (isset($_GET['new'])) {
        apiResponse(true, "OK", eppQsiNewItems($site, (string)($_GET['q'] ?? '')));
    }
    if (isset($_GET['item'])) {
        $item = eppQsiItem($site, mb_strtoupper(trim((string)$_GET['item'])));
        if (!$item) {
            apiResponse(false, "This item isn't an item of {$site}.", null, 404);
        }
        apiResponse(true, "OK", eppQsiLoad($site, $item, $canEdit));
    }
    apiResponse(true, "OK", ['canEdit' => $canEdit, 'site' => $site, 'list' => eppQsiList($site), 'sizes' => eppQsiSizes()]);
} catch (Throwable $e) {
    error_log("getQcSpecItem: " . $e->getMessage());
    apiResponse(false, "Unable to load the QC item specifications. Please try again.", null, 500);
}
