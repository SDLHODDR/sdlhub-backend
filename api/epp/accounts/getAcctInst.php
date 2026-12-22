<?php
/*
 * A/c Instruction: the search lists, or the rows of a search.
 * Request:  GET                                          -> { options, accounts }
 *           GET ?site=&series=&tranRef=&ordType=         -> { filter, rows, accounts }
 * accounts: active accounts, with those the rows use.
 */

require_once __DIR__ . "/acctInstCommon.php";

try {
    $opts = eppAciOptions();
    if (($_GET['site'] ?? '') === '' && ($_GET['series'] ?? '') === '' && ($_GET['tranRef'] ?? '') === '') {
        apiResponse(true, "Loaded.", ['options' => $opts, 'accounts' => eppTsAccounts()]);
    }
    $f = eppAciFilter($_GET, $opts);
    $rows = eppAciRows($f);
    apiResponse(true, "Loaded.", ['filter' => $f, 'rows' => $rows, 'accounts' => eppTsAccounts(array_column($rows, 'acct'))]);
} catch (Throwable $e) {
    eppAcFail($e, "getAcctInst", "Unable to load the account instructions.");
}
