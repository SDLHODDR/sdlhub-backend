<?php
/*
 * Op. Balance > Receivables (see opBalCommon.php): a customer's opening bills at the site.
 * Request:  GET                       -> { context, customers, tranSers, accounts }
 *           GET ?code=                -> { defaults: {acct, cctr}, rows: [{tranId, tranDate, dueDate, tranSer, acct, acctName,
 *                                        cctr, billNo, billDate, tot, adj}], accounts, tranSers }
 *           GET ?cctrs=<acct>[&keep=] -> { cctrs } (the account's cost centres)
 */

require_once __DIR__ . "/opBalCommon.php";

try {
    eppObAccess($empCode, 'rcv');
    $ctx = eppObContext();
    if (isset($_GET['cctrs'])) {
        apiResponse(true, "Loaded.", ['cctrs' => eppObAcctCctrs(eppItemText($_GET['cctrs']), [eppItemText($_GET['keep'] ?? '')])]);
    }
    if (isset($_GET['code'])) {
        $code = trim((string)$_GET['code']);
        if (!eppTsIn($code, eppObParties($ctx['site'], 'C'))) {
            eppTsErrors(['code' => "Please select a customer of {$ctx['site']}."]);
        }
        apiResponse(true, "Loaded.", eppObBillView('rcv', $ctx, 'C', $code));
    }
    apiResponse(true, "Loaded.", [
        'context'   => eppObContextOut($ctx),
        'customers' => eppObParties($ctx['site'], 'C'),
        'tranSers'  => eppObTranSers(),
        'accounts'  => eppTsAccounts(),
    ]);
} catch (Throwable $e) {
    eppAcFail($e, "getReceivables", "Unable to load the receivables.");
}
