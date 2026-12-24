<?php
/*
 * Voucher > Netting Off JV - Ac (see nettingAcCommon.php).
 * Request:  GET                          { context, access, vouchers, sundryTypes, accounts }
 *           GET ?id=<TRAN_ID>            the same with voucher { id, date, type, code, party, ..., editable, canSend, lines }
 *           GET ?type=<sundry>           { parties }                       for the header
 *           GET ?acct=<code>[&id=<TRAN>] { cctrs, analyses[, balance] }    for the line form
 */

require_once __DIR__ . "/nettingAcCommon.php";

try {
    $access = eppNaAccess($empCode);
    $ctx = eppVchContext();
    if (isset($_GET['type'])) {
        $type = strtoupper(trim((string)$_GET['type']));
        apiResponse(true, "", ['parties' => in_array($type, EPP_NA_TYPES, true) ? eppObParties($ctx['site'], $type) : []]);
    }
    if (isset($_GET['acct'])) {
        $acct = eppItemText($_GET['acct']);
        $out = eppVchAcctOptions($acct);
        $jv = eppNaRow(eppItemText($_GET['id'] ?? ''), $ctx['site']);
        if ($jv && $acct !== '' && (string)$jv['CF'] !== '') {
            $out['balance'] = eppNaBalance($jv, $acct, $ctx);
        }
        apiResponse(true, "", $out);
    }
    $id = eppItemText($_GET['id'] ?? '');
    $page = eppNaPage($ctx, $access, $id);
    if ($id !== '' && !$page['voucher']) {
        apiResponse(false, "Netting voucher {$id} isn't one of {$ctx['site']}'s.", $page, 404);
    }
    apiResponse(true, "", $page);
} catch (Throwable $e) {
    eppAcFail($e, "getNettingAc", "Unable to load the netting vouchers.");
}
