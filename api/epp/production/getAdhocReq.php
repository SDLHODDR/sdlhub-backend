<?php
/*
 * Adhoc Issue Request: the pickers and one request; an item search.
 * Request:  GET                       the pickers (an empty form)
 *           GET ?id=<ID>[&task=1]     with that request (task=1: opened from its "adhoc_req" task)
 *           GET ?items=1&q=           the company's active items matching q: [{ value, label, unit }]
 *           GET ?month=YYYY-MM        the requests of a month
 * Response: { canEdit, site, newDate, minDate, maxDate, orders, requests, remarksMax, request|null, operations, lines }
 */

require_once __DIR__ . "/adhocReqCommon.php";

try {
    $id = trim((string)($_GET['id'] ?? ''));
    $fromTask = ($_GET['task'] ?? '') === '1';
    $access = eppArAccess($empCode, !($id !== '' && $fromTask));

    if (isset($_GET['month'])) {
        $m = trim((string)$_GET['month']);
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $m)) {
            apiResponse(false, "Invalid month.", null, 400);
        }
        apiResponse(true, "OK", eppArMonth(eppAdiSite(), $m));
    }
    if (isset($_GET['items'])) {
        apiResponse(true, "OK", eppArItems(eppAdiSite(), mb_substr(trim((string)($_GET['q'] ?? '')), 0, 100)));
    }

    $site = eppTaskSite();
    $loaded = null;
    if ($id !== '') {
        $loaded = eppArLoad($id);
        // From the screen only the chosen company's; the task shows its own.
        if (!$loaded || (!$fromTask && $loaded['request']['site'] !== $site)) {
            apiResponse(false, "This adhoc issue request wasn't found for the chosen company.", null, 404);
        }
    }
    [, $fr, $to] = eppAdiYear();
    $pickers = !$fromTask && $site !== '';
    apiResponse(true, "OK", [
        'canEdit'    => $access === 'edit' && $pickers,
        'site'       => $site,
        'newDate'    => date('Y-m-d'),
        'minDate'    => $fr,
        'maxDate'    => $to,
        'orders'     => $pickers ? eppArOrders($site, $loaded['request']['workOrder'] ?? '') : [],
        'requests'   => $pickers ? eppArList($site) : [],
        'remarksMax' => eppArRemarksMax(),
        'request'    => $loaded['request'] ?? null,
        'operations' => $loaded['operations'] ?? [],
        'lines'      => $loaded['lines'] ?? [],
    ]);
} catch (Throwable $e) {
    error_log("getAdhocReq: " . $e->getMessage());
    apiResponse(false, "Unable to load the adhoc issue request. Please try again.", null, 500);
}
