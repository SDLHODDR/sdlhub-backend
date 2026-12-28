<?php
/*
 * Accounts > Receipt > Other Receipt (see otherReceiptCommon.php).
 * Request:  GET [?id=<TRAN_ID>]           the site's other receipts of the EPP year [and that one]
 *           GET ?task=<user task>         the "other_receipt" task's receipt, read-only (authorized in the old EPP)
 *           GET ?type=<sundry type>       { parties }
 *           GET ?cctrs=<account>          a line account's cost centres: [{value, label}]
 * Response: { context, list, receipt, lines: {rows, total}, parties, sizes, canEdit, canAdd, canSend, types, modes,
 *             banks, analysis, lineAccounts }
 */

require_once __DIR__ . "/otherReceiptCommon.php";

try {
    $ctx = eppVchContext();
    $taskId = trim((string)($_GET['task'] ?? ''));
    if ($taskId !== '') {
        $task = eppTaskLoad($taskId, $empCode);
        if (!$task || $task['group'] !== EPP_ORC_TASK) {
            apiResponse(false, "This other receipt task wasn't found.", null, 404);
        }
        $orc = eppMrcRow($task['tranCode'], $task['site'] ?? $ctx['site'], EPP_ORC_TYPE) ?? eppMrcRow($task['tranCode'], $ctx['site'], EPP_ORC_TYPE);
        if (!$orc) {
            apiResponse(false, "This task's receipt wasn't found at your site.", null, 404);
        }
        apiResponse(true, "OK", eppOrcLoad($ctx, $orc, false, false));
    }

    $canEdit = eppItemAccess($empCode, EPP_ORC_PROC, EPP_ORC_SCREEN, EPP_ORC_TASK) === 'edit';
    if (isset($_GET['type'])) {
        $type = strtoupper(trim((string)$_GET['type']));
        $ok = in_array($type, array_column(eppOrcTypes(), 'value'), true);
        apiResponse(true, "OK", ['parties' => $ok ? eppMrcParties($ctx['site'], $type) : []]);
    }
    if (isset($_GET['cctrs'])) {
        apiResponse(true, "OK", eppRcpCctrs(trim((string)$_GET['cctrs'])));
    }
    $id = trim((string)($_GET['id'] ?? ''));
    $orc = $id === '' ? null : eppMrcRow($id, $ctx['site'], EPP_ORC_TYPE);
    if ($id !== '' && !$orc) {
        apiResponse(false, "Other receipt {$id} wasn't found at your site.", null, 404);
    }
    apiResponse(true, "OK", eppOrcLoad($ctx, $orc, $canEdit));
} catch (Throwable $e) {
    eppAcFail($e, "getOtherReceipt", "Unable to load the other receipts. Please try again.");
}
