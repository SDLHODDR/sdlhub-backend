<?php
/*
 * Stock Balance: the form's lists.
 * Request:  GET                                       -> { site, newDate, minDate, maxDate, itemSers, locations, bins, accounts,
 *                                                         sites, sizes }
 *           GET ?part=items&itemSer=<series>          -> [{ value, label, unit, loc }]   (loc: the approved location)
 *           GET ?part=cctrs&acct=<account>            -> [{ value, label }]
 *           GET ?part=lots&item=&loc=&date=YYYY-MM-DD -> [{ key, lot, bin, asOn, balance, allocated, rate, mfgDate, expDate }]
 *           GET ?part=stock&itemSer=&date=YYYY-MM-DD  -> the table: [{ key, itemCode, descr, unit, loc, lot, bin, asOn, balance,
 *                                                         allocated, rate, value, mfgDate, expDate }]
 */

require_once __DIR__ . "/stockBalCommon.php";

try {
    eppSblAccess($empCode);
    $site = eppAdiSite();
    $part = (string)($_GET['part'] ?? '');

    if ($part === 'items') {
        apiResponse(true, "OK", eppSblItems($site, trim((string)($_GET['itemSer'] ?? ''))));
    }
    if ($part === 'cctrs') {
        apiResponse(true, "OK", eppItemCctrs(trim((string)($_GET['acct'] ?? ''))));
    }
    if ($part === 'lots') {
        $date = eppAdiDate($_GET['date'] ?? '');
        if ($date === '') {
            apiResponse(false, "Please enter the date.", null, 400);
        }
        apiResponse(true, "OK", eppSblLots($site, trim((string)($_GET['item'] ?? '')), trim((string)($_GET['loc'] ?? '')), $date));
    }

    if ($part === 'stock') {
        $date = eppAdiDate($_GET['date'] ?? '');
        if ($date === '') {
            apiResponse(false, "Please enter the date.", null, 400);
        }
        apiResponse(true, "OK", eppSblStock($site, trim((string)($_GET['itemSer'] ?? '')), $date));
    }

    [, $fr, $to] = eppAdiYear();
    $today = date('Y-m-d');
    apiResponse(true, "OK", [
        'site'      => $site,
        'newDate'   => eppAdiNewDate(),
        'minDate'   => $fr,
        'maxDate'   => $to !== '' && $to < $today ? $to : $today,
        'itemSers'  => eppAdiItemSeries($site),
        'locations' => eppSblLocations(),
        'bins'      => eppAdrBins(),
        'accounts'  => eppSblAccounts(),
        'sites'     => eppSblSites(),
        'sizes'     => ['lot' => EPP_SBL_LOT_MAX],
    ]);
} catch (Throwable $e) {
    error_log("getStockBal: " . $e->getMessage());
    apiResponse(false, "Unable to load the stock balance. Please try again.", null, 500);
}
