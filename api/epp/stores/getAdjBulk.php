<?php
/*
 * Adjustment Issue - Receipt (stock count).
 * Request:  GET                                    -> { canEdit, newDate, minDate, maxDate, itemSers, locations, adjs }
 *           GET ?id=<TRAN_ID>                      -> { adj, lines }   any adjustment of the company (read-only view;
 *                                                     adj.bulk: a New bulk one, to open in the grid)
 *           GET ?tranDate=&itemSer=&loc=           -> { issueNo, receiptNo, rows: [{ itemCode, descr, unit, lot, bin,
 *                                                     balance, nowBalance, rate, mrp, mfgDate, expDate, quantity, adjType,
 *                                                     adjQty }] }
 */

require_once __DIR__ . "/adjBulkCommon.php";

try {
    eppAdbAccess($empCode);
    $site = eppAdiSite();
    $id = mb_strtoupper(trim((string)($_GET['id'] ?? '')));

    if ($id !== '') {
        $loaded = eppAdbLoadAny($id);
        if (!$loaded || $loaded['adj']['site'] !== $site) {
            apiResponse(false, "Adjustment {$id} wasn't found for the chosen company.", null, 404);
        }
        apiResponse(true, "OK", $loaded);
    }

    if (isset($_GET['tranDate']) || isset($_GET['itemSer']) || isset($_GET['loc'])) {
        [$date, $ser, $loc] = eppAdbCriteria($_GET, $site);
        apiResponse(true, "OK", eppAdbGrid($site, $date, $ser, $loc));
    }

    [, $fr, $to] = eppAdiYear();
    $today = date('Y-m-d');
    apiResponse(true, "OK", [
        'canEdit'   => true,
        'newDate'   => eppAdiNewDate(),
        'minDate'   => $fr,
        'maxDate'   => $to !== '' && $to < $today ? $to : $today,
        'itemSers'  => eppAdiItemSeries($site),
        'locations' => eppAdbLocations(),
        'adjs'      => eppAdbList($site),
    ]);
} catch (Throwable $e) {
    error_log("getAdjBulk: " . $e->getMessage());
    apiResponse(false, "Unable to load the stock. Please try again.", null, 500);
}
