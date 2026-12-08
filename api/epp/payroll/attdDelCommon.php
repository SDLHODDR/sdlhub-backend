<?php
/*
 * EPP > Admin > Payroll > Delete Attd-Payroll (old emp_attd_del.php): a period's monthly
 * attendance, payroll and arrears of chosen employees, deleted so they can be done again.
 * An employee whose payroll voucher is made can't be picked, as before.
 *
 * Changes to the old page: the server checks the voucher again before deleting (the old page
 * only hid the tick box), the period must be one of the list, and an employee with several
 * rows is listed once.
 *
 * Access: users with the page's screen.
 */

require_once __DIR__ . "/../vendor/vendorCommon.php";

const EPP_ADL_PROC = 'emp_attd_del.php';

function eppAdlAccess(string $empCode): string
{
    return eppVndAccess($empCode, EPP_ADL_PROC, 'emp_attd_del', 'attendance and payroll', true);
}

/** Periods of the login year up to this month: [{value, label}]. */
function eppAdlPeriods(): array
{
    $year = trim((string)($_SESSION['epp_context']['year'] ?? ''));
    return $year === '' ? [] : eppVndOpts(multiRec(
        "SELECT TRIM(CODE) AS V, TRIM(CODE) AS D FROM BCS_PERIOD
          WHERE TRIM(ACCT_PRD) = :p_year AND TRIM(CODE) <= :p_now ORDER BY CODE",
        [':p_year' => $year, ':p_now' => date('Ym')]
    ) ?: [], true);
}

/** The period from a request value; 400 unless it's in the list. */
function eppAdlPeriod($raw): string
{
    $period = trim((string)($raw ?? ''));
    if (!in_array($period, array_column(eppAdlPeriods(), 'value'), true)) {
        apiResponse(false, "Please select the period code.", null, 400, ['period' => "Please select the period code."]);
    }
    return $period;
}

/** Employees with attendance, payroll or arrears for the period, with their voucher. */
function eppAdlRows(string $period): array
{
    return array_map(fn($r) => [
        'code'       => trim((string)$r['EMP_CODE']),
        'name'       => trim((string)$r['NAME']),
        'site'       => trim((string)($r['WORK_SITE'] ?? '')),
        'procGroup'  => trim((string)($r['PGRP_DESC'] ?? $r['PROC_GROUP'] ?? '')),
        'department' => trim((string)($r['DEPT_DESC'] ?? '')),
        'attendance' => $r['HAS_ATTD'] === 'Y',
        'payroll'    => $r['HAS_PAY'] === 'Y',
        'arrears'    => $r['HAS_ARR'] === 'Y',
        'voucher'    => trim((string)($r['VOUCHER'] ?? '')),
    ], multiRec(
        "SELECT * FROM (
            SELECT E.EMP_CODE, TRIM(E.EMP_FNAME) || ' ' || TRIM(E.EMP_LNAME) AS NAME, E.WORK_SITE, E.PROC_GROUP, E.DEPT_CODE,
                   G.PGRP_DESC, D.DESCR AS DEPT_DESC,
                   CASE WHEN EXISTS (SELECT 1 FROM BCS_ATTENDANCE_MON A WHERE TRIM(A.EMP_CODE) = TRIM(E.EMP_CODE) AND TRIM(A.PRD_CODE) = :p_prd) THEN 'Y' END AS HAS_ATTD,
                   CASE WHEN EXISTS (SELECT 1 FROM BCS_PAYROLL P WHERE TRIM(P.EMP_CODE) = TRIM(E.EMP_CODE) AND TRIM(P.PRD_CODE) = :p_prd) THEN 'Y' END AS HAS_PAY,
                   CASE WHEN EXISTS (SELECT 1 FROM BCS_PAYROLL_ARREARS R WHERE TRIM(R.EMP_CODE) = TRIM(E.EMP_CODE) AND TRIM(R.PRD_CODE) = :p_prd) THEN 'Y' END AS HAS_ARR,
                   (SELECT MAX(V.TRAN_ID) FROM BCS_PAYROLL_VOUCHER V WHERE TRIM(V.EMP_CODE) = TRIM(E.EMP_CODE) AND TRIM(V.PRD_CODE) = :p_prd) AS VOUCHER
              FROM BCS_EMPLOYEE E
              LEFT JOIN BCS_PAYROLL_GROUPS G ON TRIM(G.PGRP_CODE) = TRIM(E.PROC_GROUP)
              LEFT JOIN BCS_DEPARTMENT D ON TRIM(D.DEPT_CODE) = TRIM(E.DEPT_CODE)
         ) WHERE HAS_ATTD = 'Y' OR HAS_PAY = 'Y' OR HAS_ARR = 'Y'
         ORDER BY WORK_SITE, PROC_GROUP, DEPT_CODE, EMP_CODE",
        [':p_prd' => $period]
    ) ?: []);
}
