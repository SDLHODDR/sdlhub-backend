<?php
/*
 * GRN Return: the pickers and one return.
 * Request:  GET [?id=<TRAN_ID>][&task=1]   (task=1: opened from its "grn_return" task)
 * Response: { canEdit, site, year: {fr, to}, today, orders, returns, sizes, ret|null, lines, grns }
 *   grns: the order's receipts that can be returned (while New); lines carry `stock` while New
 */

require_once __DIR__ . "/grnRetCommon.php";

try {
    $access = eppGrtAccess($empCode);
    $site = eppTaskSite();
    $tranId = mb_strtoupper(trim((string)($_GET['id'] ?? '')));
    $fromTask = ($_GET['task'] ?? '') === '1';
    [, $fr, $to] = eppPoYear();

    $loaded = null;
    if ($tranId !== '') {
        $loaded = eppGrtLoad($tranId, $site);
        if (!$loaded || (!$fromTask && $loaded['ret']['site'] !== $site)) {
            apiResponse(false, "GRN return {$tranId} wasn't found for the chosen company.", null, 404);
        }
    } elseif ($access !== 'edit') {
        apiResponse(false, "You don't have access to GRN Return.", null, 403);
    }
    $r = $loaded['ret'] ?? null;

    apiResponse(true, "OK", [
        'canEdit' => $access === 'edit' && !$fromTask && $site !== '',
        'site'    => $site,
        'year'    => ['fr' => $fr, 'to' => $to],
        'today'   => date('Y-m-d'),
        'orders'  => !$fromTask && $site !== '' ? eppGrtOrders($site, $r['poNo'] ?? '', $r['tranId'] ?? '') : [],
        'returns' => !$fromTask && $site !== '' ? eppGrtList($site) : [],
        'sizes'   => ['remarks' => eppPoSize('BCS_PO_RECEIPT', 'REMARKS', 100)],
        'ret'     => $r,
        'lines'   => $loaded['lines'] ?? [],
        'grns'    => $loaded['grns'] ?? [],
    ]);
} catch (Throwable $e) {
    error_log("getGrnReturn: " . $e->getMessage());
    apiResponse(false, "Unable to load the GRN return. Please try again.", null, 500);
}
