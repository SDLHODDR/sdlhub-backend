<?php
/*
 * Accounts > Receipt > Misc Receipt (see miscReceiptCommon.php).
 * Request:  GET [?id=<TRAN_ID>]           the site's misc receipts of the EPP year [and that one]
 *           GET ?task=<user task>         the "misc_receipt" task's receipt, read-only (authorized in the old EPP)
 *           GET ?type=<sundry type>       { parties, accounts }   picking a sundry type
 *           GET ?type=&code=<party>       { acct, cctr, cctrs }    picking a party: its account and cost center
 *           GET ?cctrs=<account>          the account's cost centres: [{value, label}]
 * Response: { context, list, receipt, advances, adjusted, unadjusted, parties, accounts, cctrs, sizes, canEdit, canAdd,
 *             canSend, canPrint, types, modes, banks, analysis, rndAccounts, rndAcct }
 */

require_once __DIR__ . "/miscReceiptCommon.php";

try {
    $ctx = eppVchContext();
    $taskId = trim((string)($_GET['task'] ?? ''));
    if ($taskId !== '') {
        $task = eppTaskLoad($taskId, $empCode);
        if (!$task || $task['group'] !== EPP_MRC_TASK) {
            apiResponse(false, "This misc receipt task wasn't found.", null, 404);
        }
        $mrc = eppMrcRow($task['tranCode'], $task['site'] ?? $ctx['site']) ?? eppMrcRow($task['tranCode'], $ctx['site']);
        if (!$mrc) {
            apiResponse(false, "This task's receipt wasn't found at your site.", null, 404);
        }
        apiResponse(true, "OK", eppMrcLoad($ctx, $mrc, false, false));
    }

    $canEdit = eppItemAccess($empCode, EPP_MRC_PROC, EPP_MRC_SCREEN, EPP_MRC_TASK) === 'edit';
    if (isset($_GET['type'])) {
        $type = strtoupper(trim((string)$_GET['type']));
        if (!in_array($type, array_column(eppObSundryTypes(), 'value'), true)) {
            apiResponse(true, "OK", ['parties' => [], 'accounts' => []]);
        }
        if (isset($_GET['code'])) {
            $info = eppMvPartyInfo($type, trim((string)$_GET['code']), $ctx);
            apiResponse(true, "OK", ['acct' => $info['acct'], 'cctr' => $info['cctr'], 'cctrs' => eppRcpCctrs($info['acct'])]);
        }
        apiResponse(true, "OK", ['parties' => eppMrcParties($ctx['site'], $type), 'accounts' => eppMrcAccounts($type)]);
    }
    if (isset($_GET['cctrs'])) {
        apiResponse(true, "OK", eppRcpCctrs(trim((string)$_GET['cctrs'])));
    }
    $id = trim((string)($_GET['id'] ?? ''));
    $mrc = $id === '' ? null : eppMrcRow($id, $ctx['site']);
    if ($id !== '' && !$mrc) {
        apiResponse(false, "Misc receipt {$id} wasn't found at your site.", null, 404);
    }
    apiResponse(true, "OK", eppMrcLoad($ctx, $mrc, $canEdit));
} catch (Throwable $e) {
    eppAcFail($e, "getMiscReceipt", "Unable to load the misc receipts. Please try again.");
}
