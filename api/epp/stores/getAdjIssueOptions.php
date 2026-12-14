<?php
/*
 * Adjustment Issue / Receipt: choices for a New adjustment's items.
 * Request:  GET ?id=<TRAN_ID>[&type=I|R]               -> { items: [{ value, label }] }   (the site's active items of its series)
 *           GET ?id=<TRAN_ID>&item=<code>   (issue)    -> { unit, lots: [{ lot, bin, balance, rate, mfgDate, expDate, quantity }] }
 *             the item's lots / bins with stock on the adjustment's date; quantity: already in the adjustment ('' if not)
 *           GET ?id=<TRAN_ID>&item=<code>&type=R       -> { unit, lots: [... as above], newLots: [{ lot, bin, rate, mfgDate,
 *             expDate, quantity }], bins: [{ value, label }] }
 *             the item's existing lots / bins (any balance) with the receipt quantity, and its new lots in the receipt
 */

require_once __DIR__ . "/adjIssueCommon.php";

try {
    $type = eppAdiType($_GET['type'] ?? 'I');
    eppAdiAccess($empCode, true, $type);
    $site = eppAdiSite();
    $id = mb_strtoupper(trim((string)($_GET['id'] ?? '')));
    $a = eppAdiEditable($id, $site, $type);
    $item = mb_strtoupper(trim((string)($_GET['item'] ?? '')));

    if ($item === '') {
        apiResponse(true, "OK", ['items' => eppAdiItemOptions($a)]);
    }

    [$unit, $loc] = eppAdiSiteItem($a, $item);
    $saved = [];
    $newLots = [];
    foreach (eppAdiRawLines($id) as $l) {
        if (trim((string)$l['ITEM_CODE']) !== $item) {
            continue;
        }
        if ($type === 'R' && trim((string)$l['SUNDRY']) === 'N') {
            $newLots[] = [
                'lot' => trim((string)$l['LOT_NO']), 'bin' => trim((string)$l['BIN_NO']), 'rate' => eppPoNumText($l['RATE']),
                'mfgDate' => (string)$l['MFG'], 'expDate' => (string)$l['EXP'], 'quantity' => eppPoNumText($l['QTY']),
            ];
        } else {
            $saved[trim((string)$l['LOT_NO']) . '|' . trim((string)$l['BIN_NO'])] = eppPoNumText($l['QTY']);
        }
    }
    $lots = $type === 'R'
        ? eppAdrItemLots((string)$a['DT_ISO'], $item, $site, $loc)
        : eppAdiItemLots((string)$a['DT_ISO'], $item, $site, $loc);
    $lots = array_map(fn($r) => $r + ['quantity' => $saved[$r['lot'] . '|' . $r['bin']] ?? ''], $lots);

    $out = ['unit' => $unit, 'lots' => $lots];
    if ($type === 'R') {
        $out += ['newLots' => $newLots, 'bins' => eppAdrBins()];
    }
    apiResponse(true, "OK", $out);
} catch (Throwable $e) {
    error_log("getAdjIssueOptions: " . $e->getMessage());
    apiResponse(false, "Unable to load the item's stock. Please try again.", null, 500);
}
