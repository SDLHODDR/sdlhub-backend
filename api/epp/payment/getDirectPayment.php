<?php
/*
 * Payment > Direct Payment (see dpCommon.php).
 * Request:  GET                          { context, access, payments, sundryTypes, payModes, banks, analyses, employees, lineAccounts, taxEnvs }
 *           GET ?id=<TRAN_ID>            the same with payment {..., lines}, parties
 *           GET ?type=<sundry>           { parties }
 *           GET ?type=&code=             { info: {bank, branch, ifsc, acNo, chqName, paidTillDate, msme} }   picking a party
 *           GET ?acct=<code>             { cctrs, analyses }   a line's account
 *           GET ?taxOf=<TRAN_ID>&env=&amount=   { tax }   a line's tax, nothing kept
 */

require_once __DIR__ . "/dpCommon.php";

try {
    $access = eppDpAccess($empCode);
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
    if (isset($_GET['acct'])) {
        apiResponse(true, "", eppVchAcctOptions(eppItemText($_GET['acct'])));
    }
    if (isset($_GET['taxOf'])) {
        $dp = eppDpRow(eppItemText($_GET['taxOf']), $ctx['site']);
        if (!$dp) {
            apiResponse(false, "Payment not found.", null, 404);
        }
        $errors = [];
        $amount = eppObAmt($errors, 'amount', $_GET['amount'] ?? '', 'amount', 15, true);
        $env = eppItemText($_GET['env'] ?? '');
        if ($errors || ($env !== '' && !eppTsIn($env, eppDpTaxEnvs([$env])))) {
            apiResponse(true, "", ['tax' => '0.00']);
        }
        $tax = eppDpPreviewTax($dp['TRAN_ID'], $dp['TRAN_DATE'], $env, $amount, $empCode);
        eppTsRollback();
        apiResponse(true, "", ['tax' => $tax]);
    }

    $id = eppItemText($_GET['id'] ?? '');
    $page = eppDpPage($ctx, $access, $id);
    if ($id !== '' && !$page['payment']) {
        apiResponse(false, "Payment {$id} isn't one of {$ctx['site']}'s.", $page, 404);
    }
    apiResponse(true, "", $page);
} catch (Throwable $e) {
    eppAcFail($e, "getDirectPayment", "Unable to load the payments.");
}
