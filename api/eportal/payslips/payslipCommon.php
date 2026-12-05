<?php
/*
 * Payslips, shared by getPayslips.php (the list) and Payslip.pdf.php (the PDF).
 * Needs $sql___func___con = db_eportal() and config/functions.php, config/env.php.
 *
 * The EPP payslip URL is always built here, on the server, for the logged-in
 * employee: the browser only says which month (PRD_CODE, YYYYMM) it wants.
 */

/** PAY_SITE and PROC_GROUP of the employee, or [] if not found. */
function payslipEmployee(string $empCode): array
{
    return singRec(
        "SELECT PROC_GROUP, PAY_SITE FROM EPT_BCS_EMPLOYEE WHERE EMP_CODE = :emp_code",
        [':emp_code' => $empCode]
    );
}

/** True when the payroll for that month is confirmed for the employee. */
function payslipExists(string $empCode, string $prdCode): bool
{
    return !empty(singRec(
        "SELECT 1 AS FOUND
           FROM EPT_BCS_PAYROLL_VOUCHER
          WHERE CONFIRMED = 'Y'
            AND TRAN_TYPE = 'PAY'
            AND PRD_CODE = :prd_code
            AND EMP_CODE = :emp_code
            AND ROWNUM = 1",
        [':prd_code' => $prdCode, ':emp_code' => $empCode]
    ));
}

/** The EPP report URL that renders the payslip PDF. */
function payslipRemoteUrl(string $empCode, array $employee, string $prdCode): string
{
    // singRec() HTML-escapes values; undo that before they go into a URL.
    $site  = html_entity_decode($employee['PAY_SITE'] ?? '', ENT_QUOTES, 'UTF-8');
    $group = html_entity_decode($employee['PROC_GROUP'] ?? '', ENT_QUOTES, 'UTF-8');

    return rtrim($_ENV['EPP_PAYSLIP_URL'], '?') . '?' . http_build_query([
        'SITE_CODE'         => $site,
        'PRD_CODE'          => $prdCode,
        'PROC_GRP_FROM'     => $group,
        'PROC_GRP_TO'       => $group,
        'EMP_CODE'          => $empCode,
        'empportaldownload' => 1,
    ]);
}
