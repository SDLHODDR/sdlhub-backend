<?php
/*
 * Voucher > Expense Voucher (see expenseCommon.php).
 * Request:  GET                               { context, access, vouchers, setups, sundryTypes, creditTerms }
 *           GET ?id=<ID>                      the same with voucher {..., lines, columns, rows, docs}, accounts, parties, lineAccounts
 *           GET ?type=<sundry>                { parties }
 *           GET ?type=&code=                  { info: {acct, cctr, crTerm, ...}, accounts }   picking a party
 *           GET ?acct=<code>                  { cctrs, analyses }   the header account's
 *           GET ?setup=<ID>                   { lineAccounts, columns }   a kind's
 *           GET ?setup=&lineAcct=<code>       { cctrs, analyses, taxEnvs }   a line account's for the kind
 *           GET ?taxOf=<ID>&env=&amount=      { tax }   a line's tax, nothing kept
 */

require_once __DIR__ . "/expenseCommon.php";

try {
    $access = eppExAccess($empCode);
    $ctx = eppVchContext();
    if (isset($_GET['type'])) {
        $type = strtoupper(trim((string)$_GET['type']));
        if (!eppTsIn($type, eppObSundryTypes())) {
            apiResponse(true, "", ['parties' => []]);
        }
        if (isset($_GET['code'])) {
            $code = eppItemText($_GET['code']);
            apiResponse(true, "", ['info' => eppMvPartyInfo($type, $code, $ctx), 'accounts' => eppMvHeaderAccounts('AV', $type)]);
        }
        apiResponse(true, "", ['parties' => eppObParties($ctx['site'], $type)]);
    }
    if (isset($_GET['setup'])) {
        $setup = trim((string)$_GET['setup']);
        if (isset($_GET['lineAcct'])) {
            apiResponse(true, "", eppExLineOptions($setup, eppItemText($_GET['lineAcct'])));
        }
        apiResponse(true, "", ['lineAccounts' => eppExLineAccounts($setup), 'columns' => eppExColumns($setup)]);
    }
    if (isset($_GET['acct'])) {
        apiResponse(true, "", eppVchAcctOptions(eppItemText($_GET['acct'])));
    }
    if (isset($_GET['taxOf'])) {
        $ex = eppExRow(trim((string)$_GET['taxOf']), $ctx['site']);
        if (!$ex) {
            apiResponse(false, "Expense voucher not found.", null, 404);
        }
        $errors = [];
        $amount = eppObAmt($errors, 'amount', $_GET['amount'] ?? '', 'amount', 15, true);
        $env = eppItemText($_GET['env'] ?? '');
        if ($errors || $env === '') {
            apiResponse(true, "", ['tax' => '0.00']);
        }
        $tax = eppMvPreviewTax($ex['ID'], $ex['TRAN_DATE'], $env, $amount, $empCode);
        eppTsRollback();
        apiResponse(true, "", ['tax' => $tax]);
    }
    $id = trim((string)($_GET['id'] ?? ''));
    $page = eppExPage($ctx, $access, $id);
    if ($id !== '' && !$page['voucher']) {
        apiResponse(false, EPP_EX_NAME . " {$id} isn't one of {$ctx['site']}'s.", $page, 404);
    }
    apiResponse(true, "", $page);
} catch (Throwable $e) {
    eppAcFail($e, "getExpense", "Unable to load the expense vouchers.");
}
