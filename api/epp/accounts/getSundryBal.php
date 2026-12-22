<?php
/*
 * Op. Balance > Sundry Balance (see opBalCommon.php): a party's opening balances by account for
 * the EPP year and site.
 * Request:  GET                       -> { context, types, accounts }
 *           GET ?type=                -> { parties }
 *           GET ?type=&code=          -> { defaults: {acct, cctr}, rows: [{id, acct, acctName, cctr, cctrName, dr, cr, adv}] }
 *           GET ?cctrs=<acct>[&keep=] -> { cctrs } (the account's cost centres)
 */

require_once __DIR__ . "/opBalCommon.php";

try {
    eppObAccess($empCode, 'sundry');
    $ctx = eppObContext();
    if (isset($_GET['cctrs'])) {
        apiResponse(true, "Loaded.", ['cctrs' => eppObAcctCctrs(eppItemText($_GET['cctrs']), [eppItemText($_GET['keep'] ?? '')])]);
    }
    if (isset($_GET['type'])) {
        $type = strtoupper(trim((string)$_GET['type']));
        if (!eppTsIn($type, eppObSundryTypes())) {
            eppTsErrors(['type' => "Please select the sundry type."]);
        }
        if (!isset($_GET['code'])) {
            apiResponse(true, "Loaded.", ['parties' => eppObParties($ctx['site'], $type)]);
        }
        $errors = [];
        [$type, $code] = eppObParty($errors, $_GET, $ctx);
        eppTsErrors($errors);
        $rows = eppSundryBalRows($ctx, $type, $code);
        apiResponse(true, "Loaded.", [
            'defaults' => eppObPartyDefaults($type, $code),
            'rows'     => $rows,
            'accounts' => eppTsAccounts(array_column($rows, 'acct')),
        ]);
    }
    apiResponse(true, "Loaded.", ['context' => eppObContextOut($ctx), 'types' => eppObSundryTypes(), 'accounts' => eppTsAccounts()]);
} catch (Throwable $e) {
    eppAcFail($e, "getSundryBal", "Unable to load the sundry balances.");
}
