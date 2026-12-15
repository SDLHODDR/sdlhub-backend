<?php
/*
 * Dis-Integration: the pickers and one dis-integration, or the form's lists.
 * Request:  GET [?id=<TRAN_ID>][&task=1]                        (task=1: opened from its task)
 *           GET ?part=items&itemSer=&date=YYYY-MM-DD            -> [{ value, label }], items with approved stock
 *           GET ?part=lots&itemSer=&item=&date=YYYY-MM-DD       -> { unit, lines }
 *           GET ?part=month&month=YYYY-MM                       -> the toggle list: [{ tranId, date, item, lots, quantity, rcpDate,
 *                                                                  rcpLot, rcpQty, rcpRate, madeBy, status, statusText }]
 * Response: { canEdit, site, newDate, minDate, maxDate, itemSers, recs, sizes, rec|null, lines }
 *   rec:   { tranId, site, tranDate, itemSer, itemSerName, itemCode, itemName, unit, rcpDate, rcpLot, rcpQty, rcpRate, madeBy,
 *            status, statusText }
 *   lines: [{ key, lot, bins, balance, rate, mfgDate, expDate, quantity? }]
 */

require_once __DIR__ . "/disIntCommon.php";

try {
    $part = (string)($_GET['part'] ?? '');
    if ($part === 'month') {
        eppDinAccess($empCode);
        $m = trim((string)($_GET['month'] ?? ''));
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $m)) {
            apiResponse(false, "Invalid month.", null, 400);
        }
        $site = eppTaskSite();
        apiResponse(true, "OK", $site !== '' ? eppDinMonth($site, $m) : []);
    }
    if ($part !== '') {
        eppDinAccess($empCode, true);
        $ctx = ['SITE_CODE' => eppAdiSite(), 'ITEM_SER' => trim((string)($_GET['itemSer'] ?? ''))];
        $date = eppAdiDate($_GET['date'] ?? '');
        if ($part === 'items') {
            apiResponse(true, "OK", $date !== '' ? eppDinItems($ctx['SITE_CODE'], $ctx['ITEM_SER'], $date) : []);
        }
        $item = trim((string)($_GET['item'] ?? ''));
        if ($part !== 'lots' || $date === '' || $item === '') {
            apiResponse(false, "Please select the date and the item.", null, 400);
        }
        [$unit, $loc] = eppAdiSiteItem($ctx, $item);
        if ($loc === '') {
            apiResponse(false, "{$item} has no approved location for this company (Site Item).", null, 400);
        }
        apiResponse(true, "OK", ['unit' => $unit, 'lines' => array_values(eppDinLots($ctx['SITE_CODE'], $item, $loc, $date))]);
    }

    $access = eppDinAccess($empCode);
    $site = eppTaskSite();
    $id = mb_strtoupper(trim((string)($_GET['id'] ?? '')));
    $fromTask = ($_GET['task'] ?? '') === '1';
    $loaded = null;
    if ($id !== '') {
        $loaded = eppDinLoad($id);
        // From the screen only the chosen company's; the task shows its own.
        if (!$loaded || (!$fromTask && $loaded['rec']['site'] !== $site)) {
            apiResponse(false, "Dis-integration {$id} wasn't found for the chosen company.", null, 404);
        }
    } elseif ($access !== 'edit') {
        apiResponse(false, "You don't have access to " . EPP_DIN_SCREEN . ".", null, 403);
    }

    [, $fr, $to] = eppAdiYear();
    $today = date('Y-m-d');
    $pickers = !$fromTask && $site !== '';
    apiResponse(true, "OK", [
        'canEdit'  => $access === 'edit' && $pickers,
        'site'     => $site,
        'newDate'  => eppAdiNewDate(),
        'minDate'  => $fr,
        'maxDate'  => $to !== '' && $to < $today ? $to : $today,
        'itemSers' => $pickers ? eppAdiItemSeries($site) : [],
        'recs'     => $pickers ? eppDinList($site) : [],
        'sizes'    => ['rcpLot' => EPP_DIN_LOT_MAX],
        'rec'      => $loaded['rec'] ?? null,
        'lines'    => $loaded['lines'] ?? [],
    ]);
} catch (Throwable $e) {
    error_log("getDisInt: " . $e->getMessage());
    apiResponse(false, "Unable to load the dis-integration. Please try again.", null, 500);
}
