<?php
/*
 * QC Order: the picker and one order.
 * Request:  GET                     the picker (the company's completed orders of the year)
 *           GET ?no=<QORDER_NO>[&task=1]   with that order (task=1: opened from one of its tasks)
 *           GET ?month=YYYY-MM      the company's orders of a month
 * Response: { site, minDate, maxDate, today, sizes, orders, order|null, can: "entry" | "", canDocs, lotEditable,
 *             pendingInterim, hasResults, carriedFrom, specs, docs, interim }  (see eppQcoLoad)
 */

require_once __DIR__ . "/qcOrderCommon.php";

try {
    $access = eppQcoAccess($empCode);
    if (isset($_GET['month'])) {
        $m = trim((string)$_GET['month']);
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $m)) {
            apiResponse(false, "Invalid month.", null, 400);
        }
        apiResponse(true, "OK", eppQcoMonth(eppAdiSite(), $m));
    }

    $no = mb_strtoupper(trim((string)($_GET['no'] ?? '')));
    $fromTask = ($_GET['task'] ?? '') === '1';
    $site = eppTaskSite();
    $loaded = null;
    if ($no !== '') {
        $loaded = eppQcoLoad($no, $empCode, $access);
        // From the screen only the chosen company's; a task shows its own.
        if (!$loaded || (!$fromTask && $loaded['order']['site'] !== $site)) {
            apiResponse(false, "QC order {$no} wasn't found for the chosen company.", null, 404);
        }
    }
    [, $fr, $to] = eppAdiYear();
    apiResponse(true, "OK", ($loaded ?? []) + [
        'site'    => $site,
        'minDate' => $fr,
        'maxDate' => $to,
        'today'   => date('Y-m-d'),
        'sizes'   => eppQcoSizes(),
        'orders'  => $site !== '' && !$fromTask ? eppQcoList($site, $loaded['order']['no'] ?? '') : [],
        'order'   => null,
        'can'     => '',
        'canDocs' => false,
        'specs'   => [],
        'docs'    => [],
        'interim' => [],
    ]);
} catch (Throwable $e) {
    error_log("getQcOrder: " . $e->getMessage());
    apiResponse(false, "Unable to load the QC order. Please try again.", null, 500);
}
