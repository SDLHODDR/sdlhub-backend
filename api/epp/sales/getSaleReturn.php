<?php
/*
 * Sale Return: a return (or the empty form) with what the page needs.
 * Request:  GET ?id=<TRAN_ID>[&task=1]
 * Response: { canEdit, site, today, list, invoices, bins, ret|null, lines, summary, items }
 */

require_once __DIR__ . "/sretCommon.php";

try {
    $access = eppSrtAccess($empCode);
    $site = eppTaskSite();
    $id = mb_strtoupper(trim((string)($_GET['id'] ?? '')));
    $fromTask = ($_GET['task'] ?? '') === '1';

    $loaded = null;
    if ($id !== '') {
        $loaded = eppSrtLoad($id, $site);
        if (!$loaded || (!$fromTask && $loaded['ret']['site'] !== $site)) {
            apiResponse(false, "Sale return {$id} wasn't found for the chosen company.", null, 404);
        }
    } elseif ($access !== 'edit') {
        apiResponse(false, "You don't have access to Sale Return.", null, 403);
    }
    $editable = $access === 'edit' && !$fromTask && $site !== '';
    oci_rollback($sql___func___con);
    apiResponse(true, "OK", [
        'canEdit'  => $editable,
        'site'     => $site,
        'today'    => eppSdpToday(),
        'list'     => $editable ? eppSrtList($site) : [],
        'invoices' => $editable ? eppSrtInvoices($site, $loaded['ret']['invoiceId'] ?? '') : [],
        'bins'     => eppSrtBins(),
        'ret'      => $loaded['ret'] ?? null,
        'lines'    => $loaded['lines'] ?? [],
        'summary'  => $loaded['summary'] ?? null,
        'items'    => $loaded['items'] ?? [],
    ]);
} catch (Throwable $e) {
    error_log("getSaleReturn: " . $e->getMessage());
    apiResponse(false, "Unable to load the sale return. Please try again.", null, 500);
}
