<?php
/*
 * Loans page start-up (the login site's employees' loans).
 * Response: { canEdit, loans: [{code, label, empName, scheme, issueDate, loanAmt, term, emi, balance, status, ...}], options: {employees, schemes, accounts, banks, payModes}, sizes }
 */

require_once __DIR__ . "/loanCommon.php";

try {
    $mode = eppLoanAccess($empCode);
    $site = eppLoanSite();
    apiResponse(true, "OK", [
        'canEdit' => $mode === 'edit',
        'loans'   => eppLoanList($site),
        'options' => eppLoanOptions($site),
        'sizes'   => eppVndTextSizes([EPP_LOAN_TABLE])[EPP_LOAN_TABLE] ?? [],
    ]);
} catch (Throwable $e) {
    error_log("getLoanSetup: " . $e->getMessage());
    apiResponse(false, "Unable to load the page. Please try again.", null, 500);
}
