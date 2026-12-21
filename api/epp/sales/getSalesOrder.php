<?php
/*
 * Sales Order: the pickers and one order.
 * Request:  GET [?so=<SALE_ORDER>][&task=1]   (task=1: opened from its "soposo" task)
 * Response: { canEdit, site, year: {fr, to}, defaultDate, cats, itemSers, billCustomers, crTerms, states, orders, sizes,
 *             defaults: {currency, exchRate}, ordTypes, divisions, so|null, lines }
 */

require_once __DIR__ . "/soCommon.php";

try {
    $access = eppSoAccess($empCode);
    $site = eppTaskSite();
    $soNo = mb_strtoupper(trim((string)($_GET['so'] ?? '')));
    $fromTask = ($_GET['task'] ?? '') === '1';
    [, $fr, $to] = eppPoYear();

    $loaded = null;
    if ($soNo !== '') {
        $loaded = eppSoLoad($soNo);
        if (!$loaded || (!$fromTask && $loaded['so']['site'] !== $site)) {
            apiResponse(false, "Sale order {$soNo} wasn't found for the chosen company.", null, 404);
        }
    } elseif ($access !== 'edit') {
        apiResponse(false, "You don't have access to Sales Order.", null, 403);
    }

    $pickSite = $loaded['so']['site'] ?? $site;
    [, $curr, $rt] = $pickSite !== '' ? eppSoFin($pickSite) : ['', '', ''];
    $sizes = eppSoSizes()['BCS_SALES_ORDER'] ?? [];
    $size = fn($c, $d) => ($sizes[$c] ?? 0) > 0 ? $sizes[$c] : $d;

    apiResponse(true, "OK", [
        'canEdit'       => $access === 'edit' && !$fromTask && $site !== '',
        'site'          => $site,
        'year'          => ['fr' => $fr, 'to' => $to],
        'defaultDate'   => eppSoDefaultDate(),
        'cats'          => array_map(fn($k, $v) => ['value' => $k, 'label' => $v], array_keys(EPP_SO_CATS), EPP_SO_CATS),
        'itemSers'      => $pickSite !== '' ? eppSoItemSeries($pickSite) : [],
        'billCustomers' => $pickSite !== '' && !$fromTask ? eppSoBillCustomers($pickSite) : [],
        'crTerms'       => eppSoCrTerms(),
        'states'        => eppSoStates(),
        'orders'        => !$fromTask && $site !== '' ? eppSoList($site) : [],
        'sizes'         => [
            'custPord' => $size('CUST_PORD', 50), 'remarks' => $size('REMARKS', 100),
            'add' => $size('DLV_ADD1', 40), 'city' => $size('DLV_CITY', 20), 'pin' => $size('DLV_PIN', 10),
            'email' => $size('DLV_EMAIL', 100), 'tele' => $size('DLV_TELE1', 15),
            'billAdd' => $size('BILL_ADD1', 40), 'billCity' => $size('BILL_CITY', 20), 'billPin' => $size('BILL_PIN', 10),
            'billEmail' => $size('BILL_EMAIL', 100), 'billTele' => $size('BILL_TELE1', 15),
        ],
        'defaults'      => ['currency' => $curr, 'exchRate' => $rt],
        'ordTypes'      => $loaded ? eppSoOrderTypes($pickSite, $loaded['so']['itemSer']) : [],
        'divisions'     => $loaded ? eppSoDivisions($loaded['so']['billCust']) : [],
        'so'            => $loaded['so'] ?? null,
        'lines'         => $loaded['lines'] ?? [],
    ]);
} catch (Throwable $e) {
    error_log("getSalesOrder: " . $e->getMessage());
    apiResponse(false, "Unable to load the sale order. Please try again.", null, 500);
}
