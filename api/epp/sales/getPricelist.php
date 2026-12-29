<?php
/*
 * Pricelist: the picker / table view and one pricelist.
 * Request:  GET                 { canEdit, list, companies, rateDigits }
 *           GET ?id=<PRICELIST_ID>   the same, with { pricelist, packs } (see eppPrlLoad)
 */

require_once __DIR__ . "/pricelistCommon.php";

try {
    $canEdit = eppPrlAccess($empCode) === 'edit';
    $out = ['canEdit' => $canEdit] + eppPrlLoad(trim((string)($_GET['id'] ?? '')));
    apiResponse(true, "OK", $out);
} catch (Throwable $e) {
    error_log("getPricelist: " . $e->getMessage());
    apiResponse(false, "Unable to load the pricelists. Please try again.", null, 500);
}
