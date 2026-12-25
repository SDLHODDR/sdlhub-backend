<?php
/*
 * Payment > Misc Debit Note / Misc Credit Note - Supplier (see mnCommon.php). kind: D or C.
 * Request:  GET ?kind=                      { kind, title, context, access, notes, sundryTypes, divisions, accounts, lineAccounts }
 *           GET ?kind=&id=<TRAN_ID>         the same with note {..., docs, lines}, parties
 *           GET ?kind=&type=<sundry>        { parties }
 *           GET ?kind=&type=&code=          { info: {acct, cctr} }   picking a party: its own account / cost centre
 *           GET ?kind=&acct=<code>          { cctrs, analyses }
 */

require_once __DIR__ . "/mnCommon.php";

try {
    $kind = eppMnKind($_GET['kind'] ?? '');
    $access = eppMnAccess($kind, $empCode);
    $ctx = eppVchContext();

    if (isset($_GET['type'])) {
        $type = strtoupper(trim((string)$_GET['type']));
        if (isset($_GET['code'])) {
            apiResponse(true, "", ['info' => in_array($type, $kind['types'], true) ? eppMnPartyAcct($type, eppItemText($_GET['code']), $ctx) : null]);
        }
        apiResponse(true, "", ['parties' => eppMnParties($kind, $type, $ctx)]);
    }
    if (isset($_GET['acct'])) {
        apiResponse(true, "", eppVchAcctOptions(eppItemText($_GET['acct'])));
    }

    $id = eppItemText($_GET['id'] ?? '');
    $page = eppMnPage($kind, $ctx, $access, $id);
    if ($id !== '' && !$page['note']) {
        apiResponse(false, ucfirst($kind['noun']) . " {$id} isn't one of {$ctx['site']}'s.", $page, 404);
    }
    apiResponse(true, "", $page);
} catch (Throwable $e) {
    eppAcFail($e, "getMiscNote", "Unable to load the notes.");
}
