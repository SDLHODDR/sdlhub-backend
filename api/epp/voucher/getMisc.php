<?php
/*
 * Voucher > Miscellaneous / Advance Voucher (see miscCommon.php). kind = MV | AV.
 * Request:  GET ?kind=                     { kind, context, access, vouchers, sundryTypes, creditTerms, dueOn, employees, lineAccounts, taxEnvs }
 *           GET ?kind=&id=<TRAN_ID>        the same with voucher {..., lines, advances}, accounts, parties
 *           GET ?kind=&type=<sundry>       { parties }
 *           GET ?kind=&type=&code=         { info: {acct, cctr, crTerm, paidTillDate, msme}, accounts }   picking a party
 *           GET ?kind=&acct=<code>         { cctrs, analyses }   (header or line account)
 *           GET ?kind=&taxOf=<TRAN_ID>&env=&amount=   { tax }   a line's tax, nothing kept
 */

require_once __DIR__ . "/miscCommon.php";

try {
    $kind = eppMvKind($_GET['kind'] ?? '');
    $access = eppMvAccess($empCode, $kind);
    $ctx = eppVchContext();
    if (isset($_GET['type'])) {
        $type = strtoupper(trim((string)$_GET['type']));
        if (!eppTsIn($type, eppObSundryTypes())) {
            apiResponse(true, "", ['parties' => []]);
        }
        if (isset($_GET['code'])) {
            $code = eppItemText($_GET['code']);
            apiResponse(true, "", ['info' => eppMvPartyInfo($type, $code, $ctx), 'accounts' => eppMvHeaderAccounts($kind, $type)]);
        }
        apiResponse(true, "", ['parties' => eppObParties($ctx['site'], $type)]);
    }
    if (isset($_GET['acct'])) {
        apiResponse(true, "", eppVchAcctOptions(eppItemText($_GET['acct'])));
    }
    if (isset($_GET['taxOf'])) {
        $mv = eppMvRow($kind, eppItemText($_GET['taxOf']), $ctx['site']);
        if (!$mv) {
            apiResponse(false, "Voucher not found.", null, 404);
        }
        $errors = [];
        $amount = eppObAmt($errors, 'amount', $_GET['amount'] ?? '', 'amount', 15, true);
        $env = eppItemText($_GET['env'] ?? '');
        if ($errors || ($env !== '' && !eppTsIn($env, eppMvTaxEnvs($kind, [$env])))) {
            apiResponse(true, "", ['tax' => '0.00']);
        }
        $tax = eppMvPreviewTax($mv['TRAN_ID'], $mv['TRAN_DATE'], $env, $amount, $empCode);
        eppTsRollback();
        apiResponse(true, "", ['tax' => $tax]);
    }
    $id = eppItemText($_GET['id'] ?? '');
    $page = eppMvPage($kind, $ctx, $access, $id);
    if ($id !== '' && !$page['voucher']) {
        apiResponse(false, EPP_MV_KINDS[$kind]['name'] . " {$id} isn't one of {$ctx['site']}'s.", $page, 404);
    }
    apiResponse(true, "", $page);
} catch (Throwable $e) {
    eppAcFail($e, "getMisc", "Unable to load the vouchers.");
}
