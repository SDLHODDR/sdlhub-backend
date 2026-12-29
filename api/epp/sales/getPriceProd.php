<?php
/*
 * Pricelist Prods and Packs: the picker / table view, one product, and the form helpers.
 * Request:  GET                                 { canEdit, list, categories, trades, sizes }
 *           GET ?id=<PROD_ID>                   the same, with { product, packs }
 *           GET ?kind=nextCode&cat=<CAT_ID>     { code }  a new product's suggested code
 *           GET ?kind=packDefaults&id=<PROD_ID>&trade=<PACK_CODE>   { packCode, packName, sdlItems }
 *           GET ?kind=sdlItems&code=<pack code>[&q=<typed>]  { sdlItems }  the SDL items for a pack code (+ a search)
 */

require_once __DIR__ . "/priceProdCommon.php";

try {
    $canEdit = eppPpkAccess($empCode) === 'edit';
    $kind = (string)($_GET['kind'] ?? '');
    $id = trim((string)($_GET['id'] ?? ''));
    if ($kind === 'nextCode') {
        apiResponse(true, "OK", ['code' => eppPpkNextCode(trim((string)($_GET['cat'] ?? '')))]);
    }
    if ($kind === 'packDefaults') {
        $p = eppPpkRow($id);
        if (!$p) {
            apiResponse(false, "This product wasn't found.", null, 404);
        }
        apiResponse(true, "OK", eppPpkPackDefaults($p, trim((string)($_GET['trade'] ?? ''))));
    }
    if ($kind === 'sdlItems') {
        apiResponse(true, "OK", ['sdlItems' => eppPpkSdlItems(mb_strtoupper(trim((string)($_GET['code'] ?? ''))), (string)($_GET['q'] ?? ''))]);
    }
    if ($kind !== '') {
        apiResponse(false, "Unknown request.", null, 400);
    }
    apiResponse(true, "OK", ['canEdit' => $canEdit] + eppPpkLoad($id));
} catch (Throwable $e) {
    error_log("getPriceProd: " . $e->getMessage());
    apiResponse(false, "Unable to load the products. Please try again.", null, 500);
}
