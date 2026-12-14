<?php
/*
 * Allocation Order: choices.
 * Request:  GET ?kind=addr&cust=<code>                       -> [{ value, label }]  the customer's delivery addresses
 *           GET ?kind=line&id=<order>                        -> { employees, items }  for a New order's line
 *           GET ?kind=empAddr&id=<order>&emp=<code>          -> { address }  the employee's address on the order ('' if none)
 *           GET ?kind=stock&id=<order>&task=<task>&item=<c>  -> { unit, lots: [{ lot, bin, balance, allocated, net, rate,
 *                                                               mfgDate, expDate }], lines: [order lines of the item] }
 *             the item's lots / bins with stock today at its approved location; allocated: given on orders, not yet issued
 */

require_once __DIR__ . "/allocOrderCommon.php";

try {
    $kind = (string)($_GET['kind'] ?? '');
    $id = trim((string)($_GET['id'] ?? ''));

    if ($kind === 'addr') {
        eppAloAccess($empCode, true);
        apiResponse(true, "OK", eppAloCustAddrs(mb_strtoupper(trim((string)($_GET['cust'] ?? '')))));
    }
    if ($kind === 'line' || $kind === 'empAddr') {
        eppAloAccess($empCode, true);
        $o = eppAloEditable($id, eppAdiSite());
        if ($kind === 'line') {
            apiResponse(true, "OK", [
                'employees' => eppAloEmployees(),
                'items'     => eppAloItems(trim((string)$o['SITE_CODE']), trim((string)$o['ITEM_SER'])),
            ]);
        }
        $r = multiRec(
            "SELECT ADDRESS FROM BCS_ITEM_ORDER_ADDR WHERE ORDER_ID = TO_NUMBER(:p_id) AND EMP_CODE = :p_emp",
            [':p_id' => $id, ':p_emp' => mb_strtoupper(trim((string)($_GET['emp'] ?? '')))]
        );
        apiResponse(true, "OK", ['address' => trim((string)($r[0]['ADDRESS'] ?? ''))]);
    }
    if ($kind === 'stock') {
        eppAloAccess($empCode);
        $o = eppAloTaskFor(trim((string)($_GET['task'] ?? '')), $empCode, $id);
        $site = trim((string)$o['SITE_CODE']);
        $item = mb_strtoupper(trim((string)($_GET['item'] ?? '')));
        $lines = array_values(array_filter(eppAloLoad($id)['lines'], fn($l) => $l['itemCode'] === $item));
        if (!$lines) {
            apiResponse(false, "{$item} isn't on this order.", null, 400);
        }
        [$unit, $loc] = eppAloSiteItem($site, $item);
        apiResponse(true, "OK", ['unit' => $unit, 'lots' => eppAloItemStock($site, $item, $loc), 'lines' => $lines]);
    }
    apiResponse(false, "Invalid request.", null, 400);
} catch (Throwable $e) {
    error_log("getAllocOrderOptions: " . $e->getMessage());
    apiResponse(false, "Unable to load the choices. Please try again.", null, 500);
}
