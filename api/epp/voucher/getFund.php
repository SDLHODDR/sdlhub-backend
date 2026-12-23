<?php
/*
 * Voucher > Fund Transfer (see fundCommon.php).
 * Request:  GET                     { context, access, transfers, modes, banksFrom, banksTo, bcAccounts, analyses }
 *           GET ?id=<TRAN_ID>       the same with transfer {...}, names, bcCctrs
 *           GET ?bank=<code>        { bank: {sites, acct, acctName, cctr, cctrName, acctBc, cctrBc} }   picking a bank
 *           GET ?acct=<code>        { cctrs }   the bank charges account's cost centres
 */

require_once __DIR__ . "/fundCommon.php";

try {
    $access = eppFtAccess($empCode);
    $ctx = eppVchContext();
    if (isset($_GET['bank'])) {
        apiResponse(true, "", ['bank' => eppFtBank(eppItemText($_GET['bank']))]);
    }
    if (isset($_GET['acct'])) {
        apiResponse(true, "", ['cctrs' => eppObAcctCctrs(eppItemText($_GET['acct']))]);
    }
    $id = eppItemText($_GET['id'] ?? '');
    $page = eppFtPage($ctx, $access, $id);
    if ($id !== '' && !$page['transfer']) {
        apiResponse(false, "Fund transfer {$id} isn't one of {$ctx['site']}'s.", $page, 404);
    }
    apiResponse(true, "", $page);
} catch (Throwable $e) {
    eppAcFail($e, "getFund", "Unable to load the fund transfers.");
}
