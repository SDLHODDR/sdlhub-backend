<?php
/*
 * Voucher > Expense Voucher (old exp_voucher_sv.php delAccdet, see expenseCommon.php): removes an
 * account line and sets the voucher's amount / tax / net.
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
    $ex = eppExMustEdit(eppExRow(trim((string)($data['tranId'] ?? '')), $ctx['site']), $ctx);
    $lineId = trim((string)($data['id'] ?? ''));
    if (!preg_match('/^\d{1,12}$/', $lineId)) {
        apiResponse(false, "This line isn't there any more. Please reload the page.", null, 404);
    }
    eppExLock($ex);
    $b = [':p_id' => $lineId, ':p_tran' => $ex['ID']];
    if (eppTaskExec("DELETE FROM BCS_EXP_TRAN_DET WHERE ID = TO_NUMBER(:p_id) AND EXP_TRAN_ID = TO_NUMBER(:p_tran)", $b) !== 1) {
        eppTsRollback();
        apiResponse(false, "This line isn't there any more. Please reload the page.", null, 404);
    }
    eppExTotals($ex['ID'], $empCode);
    eppTsCommit();

    apiResponse(true, "Line removed.", eppExPage($ctx, 'edit', $ex['ID']));
} catch (Throwable $e) {
    eppAcFail($e, "deleteExpenseLine", "Unable to remove the line.");
}
