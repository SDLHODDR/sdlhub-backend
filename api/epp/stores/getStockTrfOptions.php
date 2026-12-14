<?php
/*
 * Stock Transfer - Site: choices for a New transfer's items.
 * Request:  GET ?id=<TRAN_ID>               -> { items: [{ value, label }] }   (the site's active items that the site to has)
 *           GET ?id=<TRAN_ID>&item=<code>   -> { unit, bins: [{ value, label }], lots: [{ lot, bin, balance, rate, mfgDate,
 *                                                expDate, quantity, binTo }] }
 *             the item's lots / bins with stock on the transfer's date at its approved location; quantity / binTo: already
 *             in the transfer ('' if not)
 */

require_once __DIR__ . "/stockTrfCommon.php";

try {
    eppStfAccess($empCode, true);
    $site = eppAdiSite();
    $id = mb_strtoupper(trim((string)($_GET['id'] ?? '')));
    $a = eppStfEditable($id, $site);
    $siteTo = trim((string)$a['SITE_CODE_TO']);
    $item = mb_strtoupper(trim((string)($_GET['item'] ?? '')));

    if ($item === '') {
        apiResponse(true, "OK", ['items' => eppStfItemOptions($site, $siteTo)]);
    }

    [$unit, $loc] = eppStfSiteItem($site, $siteTo, $item);
    $saved = [];
    foreach (eppStfRawLines($id) as $l) {
        if (trim((string)$l['ITEM_CODE']) === $item) {
            $saved[trim((string)$l['LOT_NO']) . '|' . trim((string)$l['BIN_NO'])] = [
                'quantity' => eppPoNumText($l['QTY']), 'binTo' => trim((string)$l['BIN_NO_TO']),
            ];
        }
    }
    $lots = array_map(
        fn($r) => $r + ($saved[$r['lot'] . '|' . $r['bin']] ?? ['quantity' => '', 'binTo' => '']),
        eppAdiItemLots((string)$a['DT_ISO'], $item, $site, $loc)
    );
    apiResponse(true, "OK", ['unit' => $unit, 'bins' => eppAdrBins(), 'lots' => $lots]);
} catch (Throwable $e) {
    error_log("getStockTrfOptions: " . $e->getMessage());
    apiResponse(false, "Unable to load the item's stock. Please try again.", null, 500);
}
