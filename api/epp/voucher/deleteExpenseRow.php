<?php
/*
 * Voucher > Expense Voucher (old exp_voucher_sv.php delExpenseDet, see expenseCommon.php): removes a detail row.
 * Request:  POST { tranId (the voucher's ID), line }
 * Response: the page (getExpense.php ?id=).
 */

require_once __DIR__ . "/expenseCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppExAccess($empCode, true);
    $ctx = eppVchContext();
    $ex = eppExMustEdit(eppExRow(trim((string)($data['tranId'] ?? '')), $ctx['site']), $ctx);
    $line = trim((string)($data['line'] ?? ''));
    if (!preg_match('/^\d{1,9}$/', $line)) {
        apiResponse(false, "This row isn't there any more. Please reload the page.", null, 404);
    }
    eppExLock($ex);
    $b = [':p_id' => $ex['ID'], ':p_line' => $line];
    if (eppTaskExec("DELETE FROM BCS_EXP_TRAN_COL WHERE EXP_TRAN_ID = TO_NUMBER(:p_id) AND LINE_NO = TO_NUMBER(:p_line)", $b) < 1) {
        eppTsRollback();
        apiResponse(false, "This row isn't there any more. Please reload the page.", null, 404);
    }
    eppTsCommit();

    apiResponse(true, "Row removed.", eppExPage($ctx, 'edit', $ex['ID']));
} catch (Throwable $e) {
    eppAcFail($e, "deleteExpenseRow", "Unable to remove the row.");
}
