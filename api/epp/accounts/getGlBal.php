<?php
/*
 * Op. Balance > GL Balance (see opBalCommon.php): the site's account opening balances for the
 * EPP year.
 * Request:  GET
 * Response: { context, accounts, cctrs, rows: [{id, acct, acctName, cctr, cctrName, dr, cr}] }
 */

require_once __DIR__ . "/opBalCommon.php";

try {
    eppObAccess($empCode, 'gl');
    $ctx = eppObContext();
    apiResponse(true, "Loaded.", eppGlBalView($ctx));
} catch (Throwable $e) {
    eppAcFail($e, "getGlBal", "Unable to load the GL balances.");
}
