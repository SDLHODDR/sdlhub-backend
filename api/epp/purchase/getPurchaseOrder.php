<?php
/*
 * Purchase Order: the pickers and one order.
 * Request:  GET [?po=<PURC_ORDER>][&task=1]   (task=1: opened from its "purc_order" task)
 * Response: { canEdit, site, year: {fr, to}, today, itemSers, suppliers, ordTypes, sites, dlvTerms, currencies,
 *             taxChaps, taxClasses, taxEnvs, termOptions, orders, sizes, defaults: {site, currency, exchRate},
 *             po|null, lines, terms }
 */

require_once __DIR__ . "/poCommon.php";

try {
    $access = eppPoAccess($empCode);
    $site = eppTaskSite();
    $poNo = mb_strtoupper(trim((string)($_GET['po'] ?? '')));
    $fromTask = ($_GET['task'] ?? '') === '1';
    [, $fr, $to] = eppPoYear();

    $loaded = null;
    if ($poNo !== '') {
        $loaded = eppPoLoad($poNo);
        if (!$loaded || (!$fromTask && $loaded['po']['site'] !== $site)) {
            apiResponse(false, "Purchase order {$poNo} wasn't found for the chosen company.", null, 404);
        }
    } elseif ($access !== 'edit') {
        apiResponse(false, "You don't have access to Purchase Order.", null, 403);
    }

    $pickSite = $loaded['po']['site'] ?? $site;
    $fin = $pickSite !== '' ? (multiRec(
        "SELECT F.CURR_CODE FROM BCS_SITE X JOIN BCS_FINENT F ON F.FIN_ENTITY = X.FIN_ENTITY WHERE X.SITE_CODE = :p_s",
        [':p_s' => $pickSite]
    )[0]['CURR_CODE'] ?? '') : '';
    $finCurr = trim((string)$fin);

    apiResponse(true, "OK", [
        'canEdit'     => $access === 'edit' && !$fromTask && $site !== '',
        'site'        => $site,
        'year'        => ['fr' => $fr, 'to' => $to],
        'today'       => date('Y-m-d'),
        'itemSers'    => $pickSite !== '' ? eppPoItemSeries($pickSite) : [],
        'suppliers'   => $pickSite !== '' ? eppPoSuppliers($pickSite) : [],
        'ordTypes'    => $loaded ? eppPoOrderTypes($pickSite, $loaded['po']['itemSer']) : [],
        'sites'       => $pickSite !== '' ? eppPoSites($pickSite) : [],
        'dlvTerms'    => eppPoDlvTerms(),
        'currencies'  => eppPoCurrencies(),
        'taxChaps'    => eppPoTaxChaps(),
        'taxClasses'  => eppPoTaxClasses(),
        'taxEnvs'     => eppPoTaxEnvs(),
        'termOptions' => eppPoTermOptions(),
        'orders'      => !$fromTask && $site !== '' ? eppPoList($site) : [],
        'sizes'       => [
            'remarks' => eppPoSize('BCS_PURCHASE_ORDER', 'REMARKS', 300),
            'term'    => eppPoSize('BCS_PO_TERMS', 'DESCR', 500),
            'specs'   => eppPoSize('BCS_PO_ITEM_SPECS', 'SPECS', 100),
        ],
        'defaults'    => ['site' => $pickSite, 'currency' => $finCurr, 'exchRate' => eppPoExchRate($finCurr)],
        'po'          => $loaded['po'] ?? null,
        'lines'       => $loaded['lines'] ?? [],
        'terms'       => $loaded['terms'] ?? [],
    ]);
} catch (Throwable $e) {
    error_log("getPurchaseOrder: " . $e->getMessage());
    apiResponse(false, "Unable to load the purchase order. Please try again.", null, 500);
}
