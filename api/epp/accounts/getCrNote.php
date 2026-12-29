<?php
/*
 * Accounts > Receipt > Misc Credit Note / Misc Debit Note (see crNoteCommon.php). Every request: kind=C (default) | D.
 * Request:  GET [?id=<TRAN_ID>]           the site's notes of the kind and EPP year [and that one]
 *           GET ?task=<user task>         a "misc_cr_note_rcp" / "misc_dr_note_rcp" task's note, read-only
 *                                         (authorized in the old EPP); the kind comes from the task
 *           GET ?q=<text>                 the site's customers matching it: [{value, label}]
 *           GET ?cust=<code>              the customer's AR account and cost centre: {acct, cctr, cctrs}
 *           GET ?cctrs=<account>          an account's cost centres: [{value, label}]
 *           GET ?acct=<account>           a line account's {cctrs, analyses}
 * Response: { kind, context, list, note, lines: {rows, total}, bills, adjusted, cctrs, sizes, canEdit, canAdd, canSend,
 *             canPrint, divisions, accounts, lineAccounts }
 */

require_once __DIR__ . "/crNoteCommon.php";

try {
    $ctx = eppVchContext();
    $taskId = trim((string)($_GET['task'] ?? ''));
    if ($taskId !== '') {
        $task = eppTaskLoad($taskId, $empCode);
        $kd = $task ? (array_values(array_filter(EPP_CRN_KINDS, fn($k) => $k['task'] === $task['group']))[0] ?? null) : null;
        if (!$kd) {
            apiResponse(false, "This credit / debit note task wasn't found.", null, 404);
        }
        $crn = eppCrnRow($task['tranCode'], $task['site'] ?? $ctx['site'], $kd) ?? eppCrnRow($task['tranCode'], $ctx['site'], $kd);
        if (!$crn) {
            apiResponse(false, "This task's " . strtolower($kd['name']) . " wasn't found at your site.", null, 404);
        }
        apiResponse(true, "OK", eppCrnLoad($ctx, $kd, $crn, false, false));
    }

    $kd = eppCrnKind($_GET['kind'] ?? '');
    $canEdit = eppItemAccess($empCode, $kd['proc'], $kd['screen'], $kd['task']) === 'edit';
    if (isset($_GET['q'])) {
        apiResponse(true, "OK", eppRcpCustomerSearch((string)$_GET['q'], $ctx['site']));
    }
    if (isset($_GET['cust'])) {
        apiResponse(true, "OK", eppCrnCustomer(trim((string)$_GET['cust'])));
    }
    if (isset($_GET['cctrs'])) {
        apiResponse(true, "OK", eppRcpCctrs(trim((string)$_GET['cctrs'])));
    }
    if (isset($_GET['acct'])) {
        apiResponse(true, "OK", eppVchAcctOptions(trim((string)$_GET['acct'])));
    }
    $id = trim((string)($_GET['id'] ?? ''));
    $crn = $id === '' ? null : eppCrnRow($id, $ctx['site'], $kd);
    if ($id !== '' && !$crn) {
        apiResponse(false, "{$kd['name']} {$id} wasn't found at your site.", null, 404);
    }
    apiResponse(true, "OK", eppCrnLoad($ctx, $kd, $crn, $canEdit));
} catch (Throwable $e) {
    eppAcFail($e, "getCrNote", "Unable to load the notes. Please try again.");
}
