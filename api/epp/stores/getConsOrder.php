<?php
/*
 * Consumption Order: the pickers and one order.
 * Request:  GET [?no=<CONS_ORDER>][&task=1]   (task=1: opened from its "co_auth" task)
 * Response: { canEdit, site, newDate, minDate, maxDate, itemSers, orders, sizes, order|null, lines }
 *   order: { consOrder, site, orderDate, itemSer, itemSerName, remarks, dept, orderedBy, status, statusText }
 *   lines: [{ id, itemCode, descr, unit, quantity, issueQty }]
 */

require_once __DIR__ . "/consOrderCommon.php";

try {
    $access = eppCoAccess($empCode);
    $site = eppTaskSite();
    $no = mb_strtoupper(trim((string)($_GET['no'] ?? '')));
    $fromTask = ($_GET['task'] ?? '') === '1';

    $loaded = null;
    if ($no !== '') {
        $loaded = eppCoLoad($no);
        // From the screen only the chosen company's orders; the task shows its own.
        if (!$loaded || (!$fromTask && $loaded['order']['site'] !== $site)) {
            apiResponse(false, "Consumption order {$no} wasn't found for the chosen company.", null, 404);
        }
    } elseif ($access !== 'edit') {
        apiResponse(false, "You don't have access to Consumption Order.", null, 403);
    }

    [, $fr, $to] = eppCoYear();
    $today = date('Y-m-d');
    apiResponse(true, "OK", [
        'canEdit'  => $access === 'edit' && !$fromTask && $site !== '',
        'site'     => $site,
        'newDate'  => eppCoNewDate(),
        'minDate'  => $fr,
        'maxDate'  => $to !== '' && $to < $today ? $to : $today,
        'itemSers' => $site !== '' ? eppCoItemSeries($site) : [],
        'orders'   => !$fromTask && $site !== '' ? eppCoList($site) : [],
        'sizes'    => ['remarks' => EPP_CO_REMARKS_MAX],
        'order'    => $loaded['order'] ?? null,
        'lines'    => $loaded['lines'] ?? [],
    ]);
} catch (Throwable $e) {
    error_log("getConsOrder: " . $e->getMessage());
    apiResponse(false, "Unable to load the consumption order. Please try again.", null, 500);
}
