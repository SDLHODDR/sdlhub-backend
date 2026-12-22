<?php
/*
 * Sale Return options.
 *   GET ?kind=invoice&inv=<INVOICE_ID>[&id=<return>]  the invoice's details for the form  -> {...}
 *   GET ?kind=lots&id=<return>&item=<code>            Partial: the item's invoice lots    -> [...]
 *   GET ?kind=month&month=YYYY-MM                     the site's returns of a month       -> [...]
 *   GET ?kind=all                                     the site's returns of the EPP year  -> [...]
 */

require_once __DIR__ . "/sretCommon.php";

try {
    eppSrtAccess($empCode);
    $site = eppPoSite();
    $kind = (string)($_GET['kind'] ?? '');
    $id = mb_strtoupper(trim((string)($_GET['id'] ?? '')));
    if ($kind === 'invoice') {
        $inv = mb_strtoupper(trim((string)($_GET['inv'] ?? '')));
        $out = eppSrtInvoiceInfo($inv, $site, $id);
        if (!$out) {
            apiResponse(false, "Invoice {$inv} isn't an authorized invoice of this company.", null, 404);
        }
    } elseif ($kind === 'lots') {
        $out = eppSrtItemLots($id, $site, trim((string)($_GET['item'] ?? '')));
    } elseif ($kind === 'all') {
        $out = eppSrtYearList($site);
    } elseif ($kind === 'month') {
        $m = trim((string)($_GET['month'] ?? ''));
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $m)) {
            apiResponse(false, "Please choose a valid month.", null, 400);
        }
        $out = eppSrtMonth($site, $m);
    } else {
        apiResponse(false, "Unknown option.", null, 400);
    }
    oci_rollback($sql___func___con);
    apiResponse(true, "OK", $out);
} catch (Throwable $e) {
    error_log("getSretOptions: " . $e->getMessage());
    apiResponse(false, "Unable to load. Please try again.", null, 500);
}
