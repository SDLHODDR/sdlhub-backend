<?php
/*
 * Voucher > Journal Voucher (see journalCommon.php).
 * Request:  GET                 { context, access, vouchers, sundryTypes, accounts }
 *           GET ?id=<TRAN_ID>   the same with voucher { id, date, ..., editable, canSend, lines }
 *           GET ?type=<sundry>  { parties }            for the line form
 *           GET ?acct=<code>    { cctrs, analyses }    for the line form
 */

require_once __DIR__ . "/journalCommon.php";

try {
    $access = eppJvAccess($empCode);
    $ctx = eppVchContext();
    if (isset($_GET['type'])) {
        $type = strtoupper(trim((string)$_GET['type']));
        apiResponse(true, "", ['parties' => eppTsIn($type, eppObSundryTypes()) ? eppObParties($ctx['site'], $type) : []]);
    }
    if (isset($_GET['acct'])) {
        apiResponse(true, "", eppVchAcctOptions(eppItemText($_GET['acct'])));
    }
    $id = eppItemText($_GET['id'] ?? '');
    $page = eppJvPage($ctx, $access, $id);
    if ($id !== '' && !$page['voucher']) {
        apiResponse(false, "Journal voucher {$id} isn't one of {$ctx['site']}'s.", $page, 404);
    }
    apiResponse(true, "", $page);
} catch (Throwable $e) {
    eppAcFail($e, "getJournal", "Unable to load the journal vouchers.");
}
