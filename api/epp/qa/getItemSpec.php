<?php
/*
 * Item Specs: the chosen company's item specification rows.
 * Request:  GET        { canEdit, site, list, sizes }
 *           GET ?new=1&q=<text>   the company's items with no row yet: [{ value, label, descr }], at most 50
 */

require_once __DIR__ . "/itemSpecCommon.php";

try {
    $access = eppIspAccess($empCode);
    $site = eppIspSite();
    if (!empty($_GET['new'])) {
        apiResponse(true, "OK", eppIspNewItems($site, (string)($_GET['q'] ?? '')));
    }
    apiResponse(true, "OK", ['canEdit' => $access === 'edit', 'site' => $site, 'list' => eppIspList($site), 'sizes' => eppIspSizes()]);
} catch (Throwable $e) {
    error_log("getItemSpec: " . $e->getMessage());
    apiResponse(false, "Unable to load the item specifications. Please try again.", null, 500);
}
