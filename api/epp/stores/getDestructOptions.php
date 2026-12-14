<?php
/*
 * Destruction Stock: choices for a New destruction's items.
 * Request:  GET ?id=<TRAN_ID>                 -> { items: [{ value, label }] }   (the site's active items of its series)
 *           GET ?id=<TRAN_ID>&item=<code>     -> { unit, lots: [{ lot, bin, balance, rate, mrp, mfgDate, expDate, locked,
 *                                                  quantity, actQty, reason }] }
 *             the item's lots / bins with stock on the destruction's date at its approved location; quantity / actQty /
 *             reason: already in the destruction ('' if not); locked: stock moved after the date, can't be picked
 */

require_once __DIR__ . "/destructCommon.php";

try {
    eppSdsAccess($empCode, true);
    $site = eppAdiSite();
    $id = mb_strtoupper(trim((string)($_GET['id'] ?? '')));
    $a = eppSdsEditable($id, $site);
    $item = mb_strtoupper(trim((string)($_GET['item'] ?? '')));

    if ($item === '') {
        apiResponse(true, "OK", ['items' => eppAdiItemOptions($a)]);
    }

    [$unit, $from, $to] = eppSdsSiteItem($a, $item);
    if ($to === '') {
        apiResponse(false, "{$item} has no loss location in this company's site items. Please set it up first.", null, 400);
    }
    $saved = [];
    foreach (eppSdsRawLines($id) as $l) {
        if (trim((string)$l['ITEM_CODE']) === $item) {
            $saved[trim((string)$l['LOT_NO']) . '|' . trim((string)$l['BIN_NO'])] = [
                'quantity' => eppPoNumText($l['QTY']),
                'actQty'   => eppPoNumText($l['ACT_QTY']),
                'reason'   => trim((string)$l['REASON']),
            ];
        }
    }
    $lots = array_map(
        fn($r) => $r + ($saved[$r['lot'] . '|' . $r['bin']] ?? ['quantity' => '', 'actQty' => '', 'reason' => '']),
        eppSdsItemLots((string)$a['DT_ISO'], $item, $site, $from)
    );
    apiResponse(true, "OK", ['unit' => $unit, 'lots' => $lots]);
} catch (Throwable $e) {
    error_log("getDestructOptions: " . $e->getMessage());
    apiResponse(false, "Unable to load the item's stock. Please try again.", null, 500);
}
