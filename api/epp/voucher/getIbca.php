<?php
/*
 * Voucher > IBCA Payable / IBCA Receivable (see ibcaCommon.php). kind: P | R.
 * Request:  GET ?kind=                         { context, access, ibcas, sites, sundryTypes }
 *           GET ?kind=&id=<TRAN_ID>            the same with ibca {..., lines}
 *           GET ?kind=&siteTo=<site>           { ctrl: {acctFrom, acctFromName, cctrFrom, ...} | null }   picking Site To
 *           GET ?kind=&type=<sundry>           { parties }
 *           GET ?kind=&id=&type=&code=         { items }   the party's items for the details popup
 */

require_once __DIR__ . "/ibcaCommon.php";

try {
    $kind = eppIbcaKind($_GET['kind'] ?? '');
    $k = eppIbcaCfg($kind);
    $access = eppIbcaAccess($empCode, $kind);
    $ctx = eppVchContext();
    if (isset($_GET['siteTo'])) {
        apiResponse(true, "", ['ctrl' => eppIbcaCtrl($ctx, eppItemText($_GET['siteTo']))]);
    }
    $id = eppItemText($_GET['id'] ?? '');
    if (isset($_GET['type'])) {
        $type = strtoupper(trim((string)$_GET['type']));
        if (!eppTsIn($type, eppIbcaSundryTypes($kind))) {
            apiResponse(true, "", ['parties' => [], 'items' => []]);
        }
        if (isset($_GET['code'])) {
            if (!eppIbcaRow($kind, $id, $ctx['site'])) {
                apiResponse(false, "{$k['title']} {$id} isn't one of {$ctx['site']}'s.", null, 404);
            }
            apiResponse(true, "", ['items' => eppIbcaOpenItems($kind, $id, $type, eppItemText($_GET['code']), $ctx)]);
        }
        apiResponse(true, "", ['parties' => eppObParties($ctx['site'], $type)]);
    }
    $page = eppIbcaPage($kind, $ctx, $access, $id);
    if ($id !== '' && !$page['ibca']) {
        apiResponse(false, "{$k['title']} {$id} isn't one of {$ctx['site']}'s.", $page, 404);
    }
    apiResponse(true, "", $page);
} catch (Throwable $e) {
    eppAcFail($e, "getIbca", "Unable to load the IBCAs.");
}
