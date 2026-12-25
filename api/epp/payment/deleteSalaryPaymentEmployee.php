<?php
/*
 * Payment > Salary Payment (old payment_salary_sv.php delpay, see spCommon.php): takes one
 * employee (all their bills) off the payment and works out the net amount.
 * Request:  POST { tranId, emp }
 * Response: the page (getSalaryPayment.php ?id=).
 */

require_once __DIR__ . "/spCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppSpAccess($empCode, true);
    $ctx = eppVchContext();
    $sp = eppSpMustEdit(eppSpRow(eppItemText($data['tranId'] ?? ''), $ctx['site']), $ctx);
    $b = [':p_id' => $sp['TRAN_ID'], ':p_emp' => eppItemText($data['emp'] ?? '')];
    if ($b[':p_emp'] === '' || eppTaskExec("DELETE FROM BCS_MISC_PAYMENT_DET WHERE TRAN_ID = :p_id AND SUNDRY_CODE = :p_emp", $b) < 1) {
        eppTsRollback();
        apiResponse(false, "This employee isn't on the payment any more. Please reload the page.", null, 404);
    }
    eppSpChanged($sp, $empCode);
    eppTsCommit();
    apiResponse(true, "Employee removed from the payment.", eppSpPage($ctx, 'edit', $sp['TRAN_ID']));
} catch (Throwable $e) {
    eppAcFail($e, "deleteSalaryPaymentEmployee", "Unable to remove the employee.");
}
