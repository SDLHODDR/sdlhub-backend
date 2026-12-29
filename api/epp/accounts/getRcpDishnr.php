<?php
/*
 * Accounts > Receipt > Receipt Dishonour (see rcpDishnrCommon.php).
 * Request:  GET [?id=<TRAN_ID>]           the site's dishonours of the EPP year [and that one]
 *           GET ?task=<user task>         the "recp_dishnr" task's dishonour, read-only (authorized in the old EPP)
 * Response: { context, list, dishonour, lines: {rows, dr, cr, advance}, receipts, sizes, canEdit, canAdd, canSend }
 */

require_once __DIR__ . "/rcpDishnrCommon.php";

try {
    $ctx = eppVchContext();
    $taskId = trim((string)($_GET['task'] ?? ''));
    if ($taskId !== '') {
        $task = eppTaskLoad($taskId, $empCode);
        if (!$task || $task['group'] !== EPP_RDH_TASK) {
            apiResponse(false, "This receipt dishonour task wasn't found.", null, 404);
        }
        $rdh = eppRdhRow($task['tranCode'], $task['site'] ?? $ctx['site']) ?? eppRdhRow($task['tranCode'], $ctx['site']);
        if (!$rdh) {
            apiResponse(false, "This task's dishonour wasn't found at your site.", null, 404);
        }
        apiResponse(true, "OK", eppRdhLoad($ctx, $rdh, false, false));
    }

    $canEdit = eppItemAccess($empCode, EPP_RDH_PROC, EPP_RDH_SCREEN, EPP_RDH_TASK) === 'edit';
    $id = trim((string)($_GET['id'] ?? ''));
    $rdh = $id === '' ? null : eppRdhRow($id, $ctx['site']);
    if ($id !== '' && !$rdh) {
        apiResponse(false, "Dishonour {$id} wasn't found at your site.", null, 404);
    }
    apiResponse(true, "OK", eppRdhLoad($ctx, $rdh, $canEdit));
} catch (Throwable $e) {
    eppAcFail($e, "getRcpDishnr", "Unable to load the receipt dishonours. Please try again.");
}
