<?php
/*
 * Op. Balance > Payables (see opBalCommon.php): a party's opening bills at the site.
 * Request:  GET                       -> { context, types (no Customer), tranSers, accounts }
 *           GET ?type=                -> { parties }
 *           GET ?type=&code=          -> { defaults: {acct, cctr}, rows: [{tranId, tranDate, dueDate, tranSer, acct, acctName,
 *                                        cctr, billNo, billDate, tot, adj}], accounts, tranSers }
 *           GET ?cctrs=<acct>[&keep=] -> { cctrs } (the account's cost centres)
 */

require_once __DIR__ . "/opBalCommon.php";

try {
    eppObAccess($empCode, 'pay');
    $ctx = eppObContext();
    if (isset($_GET['cctrs'])) {
        apiResponse(true, "Loaded.", ['cctrs' => eppObAcctCctrs(eppItemText($_GET['cctrs']), [eppItemText($_GET['keep'] ?? '')])]);
    }
    if (isset($_GET['type'])) {
        $type = strtoupper(trim((string)$_GET['type']));
        if (!eppTsIn($type, eppObSundryTypes(['C']))) {
            eppTsErrors(['type' => "Please select the sundry type."]);
        }
        if (!isset($_GET['code'])) {
            apiResponse(true, "Loaded.", ['parties' => eppObParties($ctx['site'], $type)]);
        }
        $errors = [];
        [$type, $code] = eppObParty($errors, $_GET, $ctx, ['C']);
        eppTsErrors($errors);
        apiResponse(true, "Loaded.", eppObBillView('pay', $ctx, $type, $code));
    }
    apiResponse(true, "Loaded.", [
        'context'  => eppObContextOut($ctx),
        'types'    => eppObSundryTypes(['C']),
        'tranSers' => eppObTranSers(),
        'accounts' => eppTsAccounts(),
    ]);
} catch (Throwable $e) {
    eppAcFail($e, "getPayables", "Unable to load the payables.");
}
