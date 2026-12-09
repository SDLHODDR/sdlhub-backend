<?php
/*
 * Purchase Order: data the form loads as it is filled.
 *   GET ?kind=ordTypes&itemSer=          order types of the item series        -> [{value, label}]
 *   GET ?kind=supplier&supp=             credit term, currency, price list     -> {crTerm, crTermText, currency, exchRate, priceList, priceListText}
 *   GET ?kind=exch&curr=                 the currency's standard rate          -> {exchRate}
 *   GET ?kind=items&po=                  items that can be added               -> [{value, label}]
 *   GET ?kind=item&po=&item=             an item's defaults on the order       -> {unit, rate, taxChap, taxClass, taxEnv, taxEnvs}
 *   GET ?kind=specs&po=&line=            a line's specifications               -> {site: [{id, specs, checked, text}], extra: [text]}
 *   GET ?kind=month&month=YYYY-MM        the site's orders of a month (list)   -> [...]
 */

require_once __DIR__ . "/poCommon.php";

try {
    $kind = (string)($_GET['kind'] ?? '');
    $access = eppPoAccess($empCode, !in_array($kind, ['specs'], true));
    $site = eppPoSite();

    if ($kind === 'ordTypes') {
        apiResponse(true, "OK", eppPoOrderTypes($site, mb_strtoupper(trim((string)($_GET['itemSer'] ?? '')))));
    }
    if ($kind === 'supplier') {
        apiResponse(true, "OK", eppPoSupplierInfo($site, mb_strtoupper(trim((string)($_GET['supp'] ?? '')))));
    }
    if ($kind === 'exch') {
        apiResponse(true, "OK", ['exchRate' => eppPoExchRate(mb_strtoupper(trim((string)($_GET['curr'] ?? ''))))]);
    }
    if ($kind === 'month') {
        $m = trim((string)($_GET['month'] ?? ''));
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $m)) {
            apiResponse(false, "Invalid month.", null, 400);
        }
        apiResponse(true, "OK", eppPoMonth($site, $m));
    }

    $poNo = mb_strtoupper(trim((string)($_GET['po'] ?? '')));
    if ($kind === 'specs') {
        $po = eppPoRow($poNo);
        $line = trim((string)($_GET['line'] ?? ''));
        if (!$po || !ctype_digit($line)) {
            apiResponse(false, "This line wasn't found.", null, 404);
        }
        $det = multiRec("SELECT ITEM_CODE FROM BCS_PO_DETAILS WHERE ID = TO_NUMBER(:p_id) AND PURC_ORDER = :p_po", [':p_id' => $line, ':p_po' => $poNo])[0] ?? null;
        if (!$det) {
            apiResponse(false, "This line wasn't found.", null, 404);
        }
        $item = trim((string)$det['ITEM_CODE']);
        $saved = multiRec(
            "SELECT SPECS_ID, SPECS FROM BCS_PO_ITEM_SPECS
              WHERE PURC_ORDER = :p_po AND ITEM_CODE = :p_item AND NVL(DET_ID, TO_NUMBER(:p_id)) = TO_NUMBER(:p_id2) ORDER BY ID",
            [':p_po' => $poNo, ':p_item' => $item, ':p_id' => $line, ':p_id2' => $line]
        ) ?: [];
        $byId = [];
        $extra = [];
        foreach ($saved as $s) {
            $sid = trim((string)$s['SPECS_ID']);
            if ($sid !== '') {
                $byId[$sid] = (string)$s['SPECS'];
            } else {
                $extra[] = (string)$s['SPECS'];
            }
        }
        $siteSpecs = array_map(fn($r) => [
            'id'      => (string)$r['ID'],
            'specs'   => trim((string)$r['SPECS']),
            'checked' => isset($byId[(string)$r['ID']]),
            'text'    => $byId[(string)$r['ID']] ?? trim((string)$r['SPECS']),
        ], multiRec(
            "SELECT ID, SPECS FROM BCS_SITE_ITEM_SPECS WHERE ITEM_CODE = :p_item AND SITE_CODE = :p_site ORDER BY ID",
            [':p_item' => $item, ':p_site' => trim((string)$po['SITE_CODE_ORD'])]
        ) ?: []);
        apiResponse(true, "OK", ['site' => $siteSpecs, 'extra' => $extra]);
    }

    $po = eppPoEditable($poNo, $site);
    if ($kind === 'items') {
        apiResponse(true, "OK", eppPoItemOptions($po));
    }
    if ($kind === 'item') {
        apiResponse(true, "OK", eppPoItemDefaults($po, mb_strtoupper(trim((string)($_GET['item'] ?? '')))));
    }
    apiResponse(false, "Invalid request.", null, 400);
} catch (Throwable $e) {
    error_log("getPoOptions: " . $e->getMessage());
    apiResponse(false, "Unable to load. Please try again.", null, 500);
}
