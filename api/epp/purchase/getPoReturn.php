<?php
/*
 * Purchase Return: the pickers and one return.
 * Request:  GET [?id=<TRAN_ID>][&task=1]   (task=1: opened from its "po_return" task)
 * Response: { canEdit, site, year: {fr, to}, today, orders, returns, sizes, ret|null, lines, grns, lots }
 *   grns: the order's GRNs (while New); lots: the GRN's lots that can still be returned (while New)
 */

require_once __DIR__ . "/pretCommon.php";

try {
    $access = eppPrtAccess($empCode);
    $site = eppTaskSite();
    $tranId = mb_strtoupper(trim((string)($_GET['id'] ?? '')));
    $fromTask = ($_GET['task'] ?? '') === '1';
    [, $fr, $to] = eppPoYear();

    $loaded = null;
    if ($tranId !== '') {
        $loaded = eppPrtLoad($tranId, $site);
        if (!$loaded || (!$fromTask && $loaded['ret']['site'] !== $site)) {
            apiResponse(false, "Return {$tranId} wasn't found for the chosen company.", null, 404);
        }
    } elseif ($access !== 'edit') {
        apiResponse(false, "You don't have access to Purchase Return.", null, 403);
    }
    $r = $loaded['ret'] ?? null;

    apiResponse(true, "OK", [
        'canEdit' => $access === 'edit' && !$fromTask && $site !== '',
        'site'    => $site,
        'year'    => ['fr' => $fr, 'to' => $to],
        'today'   => date('Y-m-d'),
        'orders'  => !$fromTask && $site !== '' ? eppPrtOrders($site, $r['poNo'] ?? '') : [],
        'returns' => !$fromTask && $site !== '' ? eppPrtList($site) : [],
        'sizes'   => ['remarks' => eppPoSize('BCS_PO_RECEIPT', 'REMARKS', 100)],
        'ret'     => $r,
        'lines'   => $loaded['lines'] ?? [],
        'grns'    => $loaded['grns'] ?? [],
        'lots'    => $loaded['lots'] ?? [],
    ]);
} catch (Throwable $e) {
    error_log("getPoReturn: " . $e->getMessage());
    apiResponse(false, "Unable to load the return. Please try again.", null, 500);
}
