<?php
/*
 * Payment > Payment Voucher (see mpCommon.php).
 * Request:  GET                        { context, access, payments, sundryTypes, payModes, banks, tranTypes, analyses, rndAccounts, rndDefault }
 *           GET ?id=<TRAN_ID>          the same with payment {..., lines}, parties
 *           GET ?type=<sundry>         { parties }
 *           GET ?type=&code=           { info: {bank, branch, ifsc, acNo, chqName, paidTillDate, msme} }   picking a party
 *           GET ?bank=<code>           { bank: {bcName, bcCctrName, ...} }   the bank's bank charges account
 *           GET ?items=<TRAN_ID>       { items }   the party's open items (the details popup)
 *           GET ?history=<TRAN_ID>     { history }   the party's last 5 payments
 */

require_once __DIR__ . "/mpCommon.php";

try {
    $access = eppMpAccess($empCode);
    $ctx = eppVchContext();

    if (isset($_GET['type'])) {
        $type = strtoupper(trim((string)$_GET['type']));
        if (!eppTsIn($type, eppObSundryTypes())) {
            apiResponse(true, "", ['parties' => []]);
        }
        if (isset($_GET['code'])) {
            apiResponse(true, "", ['info' => eppPayPartyInfo($type, eppItemText($_GET['code']), $ctx)]);
        }
        apiResponse(true, "", ['parties' => eppObParties($ctx['site'], $type)]);
    }
    if (isset($_GET['bank'])) {
        apiResponse(true, "", ['bank' => eppPayBank(eppItemText($_GET['bank']))]);
    }
    foreach (['items', 'history'] as $what) {
        if (isset($_GET[$what])) {
            $mp = eppMpRow(eppItemText($_GET[$what]), $ctx['site']);
            if (!$mp) {
                apiResponse(false, "Payment not found.", null, 404);
            }
            if ($what === 'history') {
                apiResponse(true, "", ['history' => eppMpHistory($mp)]);
            }
            apiResponse(true, "", ['items' => eppMpOpenItems($mp, $ctx)]);
        }
    }

    $id = eppItemText($_GET['id'] ?? '');
    $page = eppMpPage($ctx, $access, $id);
    if ($id !== '' && !$page['payment']) {
        apiResponse(false, "Payment {$id} isn't one of {$ctx['site']}'s.", $page, 404);
    }
    apiResponse(true, "", $page);
} catch (Throwable $e) {
    eppAcFail($e, "getPayment", "Unable to load the payments.");
}
