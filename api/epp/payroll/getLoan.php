<?php
/*
 * One loan of the login site's employees.
 * Request: GET ?loanNo=
 * Response: { code, status (N / T / A), empName, values: {form fields, BALANCE_AMT}, cctrs, document,
 *             changedOn, changedBy, openTask }
 */

require_once __DIR__ . "/loanCommon.php";

try {
    eppLoanAccess($empCode);
    $loan = eppLoanGet(trim((string)($_GET['loanNo'] ?? '')), eppLoanSite());
    if (!$loan) {
        apiResponse(false, "Loan not found.", null, 404);
    }
    apiResponse(true, "OK", $loan);
} catch (Throwable $e) {
    error_log("getLoan: " . $e->getMessage());
    apiResponse(false, "Unable to load the loan. Please try again.", null, 500);
}
