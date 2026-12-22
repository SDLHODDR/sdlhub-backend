<?php
/*
 * Chart of Account: the page's data.
 * Request:  GET ?kind=setup (default) | account&code=<ACCT_CODE>
 * Response: setup   { groups, subGroups, accounts, options, sizes: {TABLE: {COLUMN: size}} }
 *           account { code, currency, values: {ACCT_CODE, ...}, cctrs: [code], analysis: [code], udfs: [...] }
 */

require_once __DIR__ . "/chartCommon.php";

try {
    if (($_GET['kind'] ?? '') === 'account') {
        $acct = trim((string)($_GET['code'] ?? ''));
        $account = $acct === '' ? null : eppCoaAccount($acct);
        if (!$account) {
            apiResponse(false, "This account no longer exists. Please reload.", null, 404);
        }
        apiResponse(true, "Account", $account);
    }
    apiResponse(true, "Chart of Account", [
        'groups'    => eppCoaGroups(),
        'subGroups' => eppCoaSubGroups(),
        'accounts'  => eppCoaAccounts(),
        'options'   => eppCoaOptions(),
        'sizes'     => eppCoaSizes(),
    ]);
} catch (Throwable $e) {
    eppAcFail($e, "getChart", "Unable to load the chart of account. Please try again.");
}
