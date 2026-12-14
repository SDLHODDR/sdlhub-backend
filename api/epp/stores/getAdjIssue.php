<?php
/*
 * Adjustment Issue / Receipt: the pickers and one adjustment.
 * Request:  GET [?type=I|R][&id=<TRAN_ID>][&task=1]   (type: I issue (default) / R receipt; task=1: opened from its task)
 * Response: { canEdit, site, newDate, minDate, maxDate, itemSers, adjs, sizes, adj|null, lines }
 *   adj:   { tranId, site, tranDate, itemSer, itemSerName, remarks, madeBy, status, statusText }
 *   lines: [{ itemCode, descr, unit, lot, bin, quantity, rate, amount, mfgDate, expDate }]
 */

require_once __DIR__ . "/adjIssueCommon.php";

try {
    $type = eppAdiType($_GET['type'] ?? 'I');
    $screen = EPP_ADJ_TYPES[$type]['screen'];
    $access = eppAdiAccess($empCode, false, $type);
    $site = eppTaskSite();
    $id = mb_strtoupper(trim((string)($_GET['id'] ?? '')));
    $fromTask = ($_GET['task'] ?? '') === '1';

    $loaded = null;
    if ($id !== '') {
        $loaded = eppAdiLoad($id, $type);
        // From the screen only the chosen company's adjustments; the task shows its own.
        if (!$loaded || (!$fromTask && $loaded['adj']['site'] !== $site)) {
            apiResponse(false, "{$screen} {$id} wasn't found for the chosen company.", null, 404);
        }
    } elseif ($access !== 'edit') {
        apiResponse(false, "You don't have access to {$screen}.", null, 403);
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
        'adjs'     => !$fromTask && $site !== '' ? eppAdiList($site, $type) : [],
        'sizes'    => ['remarks' => EPP_ADI_REMARKS_MAX],
        'adj'      => $loaded['adj'] ?? null,
        'lines'    => $loaded['lines'] ?? [],
    ]);
} catch (Throwable $e) {
    error_log("getAdjIssue: " . $e->getMessage());
    apiResponse(false, "Unable to load the adjustment. Please try again.", null, 500);
}
