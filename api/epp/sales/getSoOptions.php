<?php
/*
 * Sales Order: data the form loads as it is filled.
 *   GET ?kind=ordTypes&itemSer=                 order types of the item series       -> [{value, label}]
 *   GET ?kind=customer&cust=&cat=               what the bill-to customer fills in   -> {priceList.., crTerm, divisions, bill*, dlv*, outstanding, pdc}
 *   GET ?kind=dlvCustomers&q=[&exact=]          deliver-to customers (search)        -> [{value, label}]
 *   GET ?kind=dlvAddress&cust=                  the deliver-to customer's address    -> {dlvAdd1.., dlvState..}
 *   GET ?kind=addresses&cust=                   the customer's addresses (Add Address) -> [{id, text, fields}]
 *   GET ?kind=items&so=                         items that can be ordered            -> [{value, label}]
 *   GET ?kind=lineOptions&so=                   each line's tax environments / schemes (Update Item) -> {lineId: {taxEnvs, schemes}}
 *   GET ?kind=item&so=&item=                    an item on the order                 -> {unit, taxEnvs, taxEnv}
 *   GET ?kind=schemes&so=&item=&qty=            schemes fitting the quantity          -> {schemes, scheme, chargeable, free}
 *   GET ?kind=split&so=&item=&qty=&scheme=      the quantity split by a scheme        -> {chargeable, free}
 *   GET ?kind=month&month=YYYY-MM               the site's orders of a month (list)  -> [...]
 *   GET ?kind=all                               the site's orders of the EPP year (table view) -> [...]
 */

require_once __DIR__ . "/soCommon.php";

try {
    $kind = (string)($_GET['kind'] ?? '');
    eppSoAccess($empCode, true);
    $site = eppPoSite();
    $up = fn($k) => mb_strtoupper(trim((string)($_GET[$k] ?? '')));

    if ($kind === 'ordTypes') {
        apiResponse(true, "OK", eppSoOrderTypes($site, $up('itemSer')));
    }
    if ($kind === 'customer') {
        $cust = $up('cust');
        if (!in_array($cust, array_column(eppSoBillCustomers($site), 'value'), true)) {
            apiResponse(false, "This customer can't be billed from this company (inactive, or KYC not done).", null, 400);
        }
        apiResponse(true, "OK", eppSoCustomerInfo($site, $cust, $up('cat')));
    }
    if ($kind === 'dlvCustomers') {
        apiResponse(true, "OK", eppSoDlvCustomers($site, (string)($_GET['q'] ?? ''), $up('exact')));
    }
    if ($kind === 'dlvAddress') {
        apiResponse(true, "OK", eppSoDlvAddress($up('cust')));
    }
    if ($kind === 'addresses') {
        apiResponse(true, "OK", array_map(function ($a) {
            $f = eppSoAddrFields($a, 'dlv');
            $parts = array_filter([$f['dlvAdd1'], $f['dlvAdd2'], $f['dlvAdd3'], $f['dlvCity'], $f['dlvPin'], $f['dlvStateText']]);
            return [
                'id'     => (string)$a['ID'],
                'text'   => implode(', ', $parts),
                'extra'  => implode(' | ', array_filter([$f['dlvEmail'], eppSoT($a['GST_NO']), implode(', ', array_filter([$f['dlvTele1'], $f['dlvTele2'], $f['dlvTele3']]))])),
                'bill'   => $a['BILL_ADDR_FLAG'] === 'Y',
                'fields' => $f,
            ];
        }, eppSoAddresses($up('cust'))));
    }
    if ($kind === 'all') {
        apiResponse(true, "OK", eppSoYearList($site));
    }
    if ($kind === 'month') {
        $m = trim((string)($_GET['month'] ?? ''));
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $m)) {
            apiResponse(false, "Invalid month.", null, 400);
        }
        apiResponse(true, "OK", eppSoMonth($site, $m));
    }

    $so = eppSoEditable($up('so'), $site);
    $item = $up('item');
    if ($kind === 'items') {
        apiResponse(true, "OK", eppSoItemOptions($so));
    }
    if ($kind === 'lineOptions') {
        $out = [];
        foreach (multiRec(
            "SELECT TO_CHAR(ID) AS ID, ITEM_CODE, TO_CHAR(NVL(QUANTITY, 0)) AS QTY FROM BCS_SO_DETAILS WHERE SALE_ORDER = :p_so ORDER BY ID",
            [':p_so' => eppSoT($so['SALE_ORDER'])]
        ) ?: [] as $l) {
            $it = eppSoT($l['ITEM_CODE']);
            $q = eppSoInt(eppPoNumText($l['QTY']));
            $out[(string)$l['ID']] = [
                'taxEnvs' => eppSoTaxEnvs($so, $it),
                'schemes' => array_map(fn($s) => ['value' => $s['value'], 'label' => $s['label']], eppSoSchemesFor($site, $it, (string)$so['ORD_ISO'], $q)),
            ];
        }
        apiResponse(true, "OK", $out);
    }
    if ($item === '' || !in_array($item, array_column(eppSoItemOptions($so), 'value'), true)) {
        apiResponse(false, "This item can't be ordered on this order.", null, 400);
    }
    if ($kind === 'item') {
        $envs = eppSoTaxEnvs($so, $item);
        apiResponse(true, "OK", [
            'unit'    => eppSoSiteItem($site, $item)['unit'],
            'taxEnvs' => $envs,
            'taxEnv'  => count($envs) === 1 ? $envs[0]['value'] : '',
        ]);
    }
    $qty = eppSoInt($_GET['qty'] ?? '');
    if ($kind === 'schemes') {
        $list = $qty > 0 ? eppSoSchemesFor($site, $item, (string)$so['ORD_ISO'], $qty) : [];
        $pick = count($list) === 1 ? $list[0]['value'] : '';
        $split = $pick !== '' ? eppSoSplit($site, $item, (string)$so['ORD_ISO'], $qty, $pick) : [$qty, 0];
        apiResponse(true, "OK", [
            'schemes'    => array_map(fn($s) => ['value' => $s['value'], 'label' => $s['label']], $list),
            'scheme'     => $pick,
            'chargeable' => $split[0],
            'free'       => $split[1],
        ]);
    }
    if ($kind === 'split') {
        $split = $qty > 0 ? eppSoSplit($site, $item, (string)$so['ORD_ISO'], $qty, $up('scheme')) : null;
        if (!$split) {
            apiResponse(false, "This scheme doesn't fit the quantity.", null, 400);
        }
        apiResponse(true, "OK", ['chargeable' => $split[0], 'free' => $split[1]]);
    }
    apiResponse(false, "Invalid request.", null, 400);
} catch (Throwable $e) {
    error_log("getSoOptions: " . $e->getMessage());
    apiResponse(false, "Unable to load. Please try again.", null, 500);
}
