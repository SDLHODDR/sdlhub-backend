<?php
/*
 * Voucher > Netting of Journal Voucher (see nettingCommon.php).
 * Request:  GET                       { context, access, vouchers, typesFrom, typesTo, accounts, cctrs }
 *           GET ?id=<TRAN_ID>         the same with voucher { ..., sides, lines }
 *           GET ?type=<sundry type>   { parties } of the site
 *           GET ?id=&tab=1|2          { items } of the side, for the details popup
 *           GET ?acct=                { cctrs } (all active cost centres: General Ledger lines, as before)
 */

require_once __DIR__ . "/nettingCommon.php";

try {
    $access = eppNjAccess($empCode);
    $ctx = eppVchContext();
    if (isset($_GET['type'])) {
        $type = strtoupper(trim((string)$_GET['type']));
        $ok = in_array($type, array_merge(EPP_NJ_FROM, EPP_NJ_TO), true);
        apiResponse(true, "", ['parties' => $ok ? eppObParties($ctx['site'], $type) : []]);
    }
    $id = eppItemText($_GET['id'] ?? '');
    if (isset($_GET['tab'])) {
        $jv = eppNjRow($id, $ctx['site']);
        if (!$jv) {
            apiResponse(false, "Voucher {$id} isn't one of {$ctx['site']}'s.", null, 404);
        }
        $side = eppNjSide($jv, trim((string)$_GET['tab']));
        apiResponse(true, "", ['items' => $side && $side['type'] !== 'G' ? eppNjOpenItems($jv, $side, $ctx) : []]);
    }
    $page = eppNjPage($ctx, $access, $id);
    if ($id !== '' && !$page['voucher']) {
        apiResponse(false, "Voucher {$id} isn't one of {$ctx['site']}'s netting vouchers.", $page, 404);
    }
    apiResponse(true, "", $page);
} catch (Throwable $e) {
    eppAcFail($e, "getNetting", "Unable to load the netting vouchers.");
}
