<?php
/*
 * Stock Transfer - Site: the pickers and one transfer.
 * Request:  GET [?id=<TRAN_ID>][&task=1]   (task=1: opened from its task)
 * Response: { canEdit, site, newDate, minDate, maxDate, targets, adjs, sizes, adj|null, lines }
 *   targets: the sites it can transfer to, with their Stock Transfer Control accounts (see eppStfTargets)
 *   adj:     { tranId, site, siteTo, tranDate, acctFrom(+Name), cctrFrom(+Name), acctTo(+Name), cctrTo(+Name), remarks,
 *              amount, madeBy, status, statusText }
 *   lines:   [{ id, itemCode, descr, unit, lot, bin, binTo, quantity, rate, amount }]
 */

require_once __DIR__ . "/stockTrfCommon.php";

try {
    $access = eppStfAccess($empCode);
    $site = eppTaskSite();
    $id = mb_strtoupper(trim((string)($_GET['id'] ?? '')));
    $fromTask = ($_GET['task'] ?? '') === '1';

    $loaded = null;
    if ($id !== '') {
        $loaded = eppStfLoad($id);
        // From the screen only the chosen company's transfers; the task shows its own.
        if (!$loaded || (!$fromTask && $loaded['adj']['site'] !== $site)) {
            apiResponse(false, "Stock transfer {$id} wasn't found for the chosen company.", null, 404);
        }
    } elseif ($access !== 'edit') {
        apiResponse(false, "You don't have access to " . EPP_STF_SCREEN . ".", null, 403);
    }

    [, $fr, $to] = eppAdiYear();
    $today = date('Y-m-d');
    apiResponse(true, "OK", [
        'canEdit' => $access === 'edit' && !$fromTask && $site !== '',
        'site'    => $site,
        'newDate' => eppAdiNewDate(),
        'minDate' => $fr,
        'maxDate' => $to !== '' && $to < $today ? $to : $today,
        'targets' => $site !== '' && !$fromTask ? eppStfTargets($site) : [],
        'adjs'    => !$fromTask && $site !== '' ? eppStfList($site) : [],
        'sizes'   => ['remarks' => EPP_STF_REMARKS_MAX],
        'adj'     => $loaded['adj'] ?? null,
        'lines'   => $loaded['lines'] ?? [],
    ]);
} catch (Throwable $e) {
    error_log("getStockTrf: " . $e->getMessage());
    apiResponse(false, "Unable to load the stock transfer. Please try again.", null, 500);
}
