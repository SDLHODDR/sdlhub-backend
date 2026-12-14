<?php
/*
 * Destruction Stock: the pickers and one destruction.
 * Request:  GET [?id=<TRAN_ID>][&task=1]   (task=1: opened from its task)
 * Response: { canEdit, site, newDate, minDate, maxDate, itemSers, adjs, sizes, adj|null, lines }
 *   adj:   { tranId, site, tranDate, itemSer, itemSerName, remarks, madeBy, status, statusText }
 *   lines: [{ itemCode, descr, unit, lot, bin, balance, quantity, actQty, rate, mrp, amount, mrpAmount, mfgDate, expDate,
 *             reason }]
 */

require_once __DIR__ . "/destructCommon.php";

try {
    $access = eppSdsAccess($empCode);
    $site = eppTaskSite();
    $id = mb_strtoupper(trim((string)($_GET['id'] ?? '')));
    $fromTask = ($_GET['task'] ?? '') === '1';

    $loaded = null;
    if ($id !== '') {
        $loaded = eppSdsLoad($id);
        // From the screen only the chosen company's destructions; the task shows its own.
        if (!$loaded || (!$fromTask && $loaded['adj']['site'] !== $site)) {
            apiResponse(false, "Destruction {$id} wasn't found for the chosen company.", null, 404);
        }
    } elseif ($access !== 'edit') {
        apiResponse(false, "You don't have access to " . EPP_SDS_SCREEN . ".", null, 403);
    }

    [, $fr, $to] = eppAdiYear();
    $today = date('Y-m-d');
    apiResponse(true, "OK", [
        'canEdit'  => $access === 'edit' && !$fromTask && $site !== '',
        'site'     => $site,
        'newDate'  => eppAdiNewDate(),
        'minDate'  => $fr,
        'maxDate'  => $to !== '' && $to < $today ? $to : $today,
        'itemSers' => $site !== '' ? eppAdiItemSeries($site) : [],
        'adjs'     => !$fromTask && $site !== '' ? eppSdsList($site) : [],
        'sizes'    => ['remarks' => EPP_ADI_REMARKS_MAX, 'reason' => EPP_SDS_REASON_MAX],
        'adj'      => $loaded['adj'] ?? null,
        'lines'    => $loaded['lines'] ?? [],
    ]);
} catch (Throwable $e) {
    error_log("getDestruct: " . $e->getMessage());
    apiResponse(false, "Unable to load the destruction. Please try again.", null, 500);
}
