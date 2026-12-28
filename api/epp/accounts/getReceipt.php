<?php
/*
 * Accounts > Receipt > Receipt.
 * Request:  GET [?id=<TRAN_ID>]           the site's receipts of the EPP year [and that one]
 *           GET ?task=<user task>         the "receipt" task's receipt, read-only (it is authorized in the old EPP)
 *           GET ?search=cust&q=            the customer picker: [{value, label}]
 *           GET ?cust=<code>               the customer's PDC banks / cheques: {custBanks, cheques}
 *           GET ?cctrs=<account>           the account's cost centres: [{value, label}]
 *           GET ?bills=<TRAN_ID>           Bill Details: {dr, cr}
 * Response: { context, list, receipt, lines, unadjusted, cctrs, sizes, canEdit, canAdd, canSend, canPrint, custBanks,
 *             cheques, modes, banks, accounts, analysis, divisions, rndAcct }
 */

require_once __DIR__ . "/receiptCommon.php";

try {
    $ctx = eppVchContext();
    $taskId = trim((string)($_GET['task'] ?? ''));
    if ($taskId !== '') {
        $task = eppTaskLoad($taskId, $empCode);
        if (!$task || $task['group'] !== EPP_RCP_TASK) {
            apiResponse(false, "This receipt task wasn't found.", null, 404);
        }
        $rcp = eppRcpRow($task['tranCode'], $task['site'] ?? $ctx['site']) ?? eppRcpRow($task['tranCode'], $ctx['site']);
        if (!$rcp) {
            apiResponse(false, "This task's receipt wasn't found at your site.", null, 404);
        }
        apiResponse(true, "OK", eppRcpLoad($ctx, $rcp, false, false));
    }

    $canEdit = eppItemAccess($empCode, EPP_RCP_PROC, EPP_RCP_SCREEN, EPP_RCP_TASK) === 'edit';
    if (trim((string)($_GET['search'] ?? '')) === 'cust') {
        apiResponse(true, "OK", eppRcpCustomerSearch((string)($_GET['q'] ?? ''), $ctx['site']));
    }
    if (isset($_GET['cust'])) {
        apiResponse(true, "OK", eppRcpCustRefs(trim((string)$_GET['cust']), $ctx['site']));
    }
    if (isset($_GET['cctrs'])) {
        apiResponse(true, "OK", eppRcpCctrs(trim((string)$_GET['cctrs'])));
    }
    if (isset($_GET['bills'])) {
        $rcp = eppRcpRow(trim((string)$_GET['bills']), $ctx['site']);
        if (!$rcp) {
            apiResponse(false, "This receipt wasn't found at your site.", null, 404);
        }
        apiResponse(true, "OK", eppRcpBills($rcp, $ctx));
    }
    $id = trim((string)($_GET['id'] ?? ''));
    $rcp = $id === '' ? null : eppRcpRow($id, $ctx['site']);
    if ($id !== '' && !$rcp) {
        apiResponse(false, "Receipt {$id} wasn't found at your site.", null, 404);
    }
    apiResponse(true, "OK", eppRcpLoad($ctx, $rcp, $canEdit));
} catch (Throwable $e) {
    eppAcFail($e, "getReceipt", "Unable to load the receipts. Please try again.");
}
