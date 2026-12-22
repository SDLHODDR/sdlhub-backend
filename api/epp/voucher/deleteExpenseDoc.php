<?php
/*
 * Voucher > Expense Voucher (old exp_voucher_sv.php delDocument, see expenseCommon.php): marks a
 * document deleted (STATUS D; it stays listed as deleted, as before). The file is kept.
 * Request:  POST { tranId (the voucher's ID), id }
 * Response: the page (getExpense.php ?id=).
 */

require_once __DIR__ . "/expenseCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppExAccess($empCode, true);
    $ctx = eppVchContext();
    $ex = eppExRow(trim((string)($data['tranId'] ?? '')), $ctx['site']);
    if (!$ex) {
        apiResponse(false, "This expense voucher isn't there any more. Please reload the page.", null, 404);
    }
    if ($ex['TRAN_DATE'] < $ctx['yearStart'] || $ex['TRAN_DATE'] > $ctx['yearEnd']) {
        apiResponse(false, "Expense voucher {$ex['ID']} is dated in another year. Please choose that year to remove documents.", null, 409);
    }
    $docId = trim((string)($data['id'] ?? ''));
    $b = [':p_doc' => $docId, ':p_id' => $ex['ID']];
    if (!preg_match('/^\d{1,12}$/', $docId) || eppTaskExec(
        "UPDATE BCS_EXP_TRAN_DOC SET STATUS = 'D' WHERE ID = TO_NUMBER(:p_doc) AND EXP_TRAN_ID = TO_NUMBER(:p_id) AND STATUS <> 'D'",
        $b
    ) !== 1) {
        eppTsRollback();
        apiResponse(false, "This document isn't there any more. Please reload the page.", null, 404);
    }
    eppTsCommit();

    apiResponse(true, "Document removed.", eppExPage($ctx, 'edit', $ex['ID']));
} catch (Throwable $e) {
    eppAcFail($e, "deleteExpenseDoc", "Unable to remove the document.");
}
