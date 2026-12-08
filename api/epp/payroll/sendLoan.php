<?php
/*
 * Sends an un-authorized loan for authorization (old loans_sv.php?sendAuth): raises its
 * "loans" task and sets it pending (T).
 * Request: POST { loanNo }
 * Response: { loan (as getLoan), loans }
 */

require_once __DIR__ . "/loanCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppLoanAccess($empCode, true);
    $site = eppLoanSite();
    $loan = eppLoanGet(trim((string)($data['loanNo'] ?? '')), $site);
    if (!$loan) {
        apiResponse(false, "This loan no longer exists. Please reload.", null, 404);
    }
    if ($loan['status'] !== 'N') {
        apiResponse(false, $loan['status'] === 'T' ? "This loan was already sent for authorization." : "This loan is already authorized.", null, 409);
    }
    $binds = [':p_loan' => $loan['code']];
    eppTaskExec("UPDATE " . EPP_LOAN_TABLE . " SET STATUS = 'T' WHERE TRIM(LOAN_NO) = :p_loan AND TRIM(STATUS) = 'N'", $binds);
    if (eppTaskRaise(EPP_LOAN_TASK, $loan['code'], $loan['empName'], $empCode) === null) {
        oci_rollback($sql___func___con);
        apiResponse(false, "The authorization task (loans) isn't set up. Please contact the administrator.", null, 500);
    }
    oci_commit($sql___func___con);

    apiResponse(true, "Sent for authorization.", ['loan' => eppLoanGet($loan['code'], $site), 'loans' => eppLoanList($site)]);
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("sendLoan: " . $e->getMessage());
    apiResponse(false, "Unable to send for authorization. Please try again.", null, 500);
}
