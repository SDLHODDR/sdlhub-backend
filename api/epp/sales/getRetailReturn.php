<?php
/*
 * Sale Return (Retail Sales).
 *   GET ?inv=<INVOICE_NO>[&list=1]    { canEdit, site, today, invoices, inv|null }  (inv: the invoice as the page shows it;
 *                                     invoices (the latest 100) and pending (their count) only with list=1)
 *   GET ?kind=find&q=<text>           invoices not returned matching the text (picker search) -> [{value, label}]
 *   GET ?kind=month&month=YYYY-MM     the site's retail returns of a month  -> [...]
 *   GET ?kind=all                     the site's retail returns of the EPP year -> [...]
 */

require_once __DIR__ . "/rsretCommon.php";

try {
    $access = eppRsrAccess($empCode);
    $site = eppPoSite();
    $kind = (string)($_GET['kind'] ?? '');
    if ($kind === 'all' || $kind === 'month') {
        $m = trim((string)($_GET['month'] ?? ''));
        if ($kind === 'month' && !preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $m)) {
            apiResponse(false, "Please choose a valid month.", null, 400);
        }
        $out = eppRsrRows($site, $kind === 'month' ? $m : '');
        oci_rollback($sql___func___con);
        apiResponse(true, "OK", $out);
    }
    if ($kind === 'find') {
        $out = eppRsrInvoices($site, '', (string)($_GET['q'] ?? ''));
        oci_rollback($sql___func___con);
        apiResponse(true, "OK", $out);
    }
    $inv = mb_strtoupper(trim((string)($_GET['inv'] ?? '')));
    $loaded = null;
    if ($inv !== '') {
        $loaded = eppRsrLoad($inv, $site);
        if (!$loaded) {
            apiResponse(false, "Invoice {$inv} isn't a retail invoice of this company.", null, 404);
        }
    }
    $canEdit = $access === 'edit';
    $list = ($_GET['list'] ?? '') === '1';
    oci_rollback($sql___func___con);
    apiResponse(true, "OK", [
        'canEdit'  => $canEdit,
        'site'     => $site,
        'today'    => eppSdpToday(),
        'invoices' => $list ? eppRsrInvoices($site, $inv) : null,
        'pending'  => $list ? eppRsrPendingCount($site) : null,
        'inv'      => $loaded,
    ]);
} catch (Throwable $e) {
    error_log("getRetailReturn: " . $e->getMessage());
    apiResponse(false, "Unable to load the retail sale return. Please try again.", null, 500);
}
