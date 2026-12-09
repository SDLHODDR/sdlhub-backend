<?php
/*
 * Purchase Receipt: the pickers and one receipt.
 * Request:  GET [?id=<TRAN_ID>][&task=1]   (task=1: opened from its "po_receipt" task)
 * Response: { canEdit, site, year: {fr, to}, today, orders, receipts, currencies, analCodes, analSeries,
 *             defaults: {currency, exchRate}, sizes, receipt|null, items, docs }
 */

require_once __DIR__ . "/prcCommon.php";

try {
    $access = eppPrcAccess($empCode);
    $site = eppTaskSite();
    $tranId = mb_strtoupper(trim((string)($_GET['id'] ?? '')));
    $fromTask = ($_GET['task'] ?? '') === '1';
    [, $fr, $to] = eppPoYear();

    $loaded = null;
    if ($tranId !== '') {
        $loaded = eppPrcLoad($tranId, $site);
        if (!$loaded || (!$fromTask && $loaded['receipt']['site'] !== $site)) {
            apiResponse(false, "Receipt {$tranId} wasn't found for the chosen company.", null, 404);
        }
    } elseif ($access !== 'edit') {
        apiResponse(false, "You don't have access to Purchase Receipt.", null, 403);
    }
    $r = $loaded['receipt'] ?? null;
    $size = fn($col, $fb) => eppPoSize('BCS_PO_RECEIPT', $col, $fb);
    $dsize = fn($col, $fb) => eppPoSize('BCS_PO_RECEIPT_DETAILS', $col, $fb);

    apiResponse(true, "OK", [
        'canEdit'    => $access === 'edit' && !$fromTask && $site !== '',
        'site'       => $site,
        'year'       => ['fr' => $fr, 'to' => $to],
        'today'      => date('Y-m-d'),
        'orders'     => !$fromTask && $site !== '' ? eppPrcOrders($site, $r['poNo'] ?? '') : [],
        'receipts'   => !$fromTask && $site !== '' ? eppPrcList($site) : [],
        'currencies' => eppPoCurrencies(),
        'analCodes'  => eppPrcAnalCodes(),
        'analSeries' => eppPrcAnalSeries(),
        'defaults'   => $site !== '' ? eppPrcCurrency($site) : ['currency' => '', 'exchRate' => '1'],
        'sizes'      => [
            'lorryNo' => $size('LORRY_NO', 20), 'dcNo' => $size('DC_NO', 15), 'lrNo' => $size('LR_NO', 25),
            'ewaybNo' => $size('EWAYB_NO', 16), 'remarks' => $size('REMARKS', 100),
            'batchNo' => $dsize('BATCH_NO', 15), 'lotRemarks' => $dsize('REMARKS', 120),
        ],
        'receipt'    => $r,
        'items'      => $loaded['items'] ?? [],
        'docs'       => $loaded['docs'] ?? ['invoice' => null, 'others' => []],
    ]);
} catch (Throwable $e) {
    error_log("getPoReceipt: " . $e->getMessage());
    apiResponse(false, "Unable to load the receipt. Please try again.", null, 500);
}
