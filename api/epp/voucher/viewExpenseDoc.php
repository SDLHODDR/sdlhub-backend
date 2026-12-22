<?php
/*
 * Voucher > Expense Voucher: opens one of a voucher's documents (the path comes from the database).
 * Request: GET ?tranId=<voucher ID>&id=<document ID>
 */

require_once __DIR__ . "/expenseCommon.php";

try {
    eppExAccess($empCode);
    $ctx = eppVchContext();
    $ex = eppExRow(trim((string)($_GET['tranId'] ?? '')), $ctx['site']);
    $docId = trim((string)($_GET['id'] ?? ''));
    if (!$ex || !preg_match('/^\d{1,12}$/', $docId)) {
        apiResponse(false, "Document not found.", null, 404);
    }
    $doc = multiRec(
        "SELECT DOC_LBL, DOC_PATH FROM BCS_EXP_TRAN_DOC WHERE ID = TO_NUMBER(:p_doc) AND EXP_TRAN_ID = TO_NUMBER(:p_id) AND STATUS <> 'D'",
        [':p_doc' => $docId, ':p_id' => $ex['ID']]
    )[0] ?? null;
    eppUploadSend((string)($doc['DOC_PATH'] ?? ''), (string)($doc['DOC_LBL'] ?? '') ?: "exp_{$ex['ID']}");
} catch (Throwable $e) {
    eppAcFail($e, "viewExpenseDoc", "Unable to open the document.");
}
