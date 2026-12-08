<?php
/*
 * EPP > Admin > Payroll Process > Salary Voucher (old salary_voucher.php): runs
 * ADMIN_PROC.CREATE_PAYROLL_VOUCH for a pay site, processing date, type (salary / arrears) and
 * period range, optionally narrowed to a process group range and an employee range. Each voucher
 * made confirms its payroll (or arrears) row with the voucher number and date and raises a
 * "payroll_vouc" task, as before.
 *
 * Changes to the old page: the periods must be in the list and Period From can't be after Period
 * To; the site must be one of the user's; the vouchers made are listed after.
 *
 * Access: users with the page's screen.
 */

require_once __DIR__ . "/salCalcCommon.php";

const EPP_SVC_PROC = 'salary_voucher.php';
const EPP_SVC_TYPES = ['PY' => 'Salary', 'AR' => 'Arrears'];
const EPP_SVC_TASK = 'payroll_vouc';

function eppSvcAccess(string $empCode): string
{
    return eppVndAccess($empCode, EPP_SVC_PROC, EPP_SVC_TASK, 'salary vouchers', true);
}

/** Periods from six months before the login year onwards, latest first (old list). */
function eppSvcMonths(): array
{
    return eppSlcMonths(6);
}

/** The site's employees in the group range (active, or left by the period's end), as the old page. */
function eppSvcEmployees(string $site, string $period, string $grpFrom, string $grpTo): array
{
    return eppVndOpts(multiRec(
        "SELECT TRIM(EMP_CODE) AS V, TRIM(EMP_FNAME) || ' ' || TRIM(EMP_LNAME) AS D
           FROM BCS_EMPLOYEE
          WHERE TRIM(PAY_SITE) = :p_site
            AND TRIM(PROC_GROUP) BETWEEN NVL(:p_gfr, TRIM(PROC_GROUP)) AND NVL(:p_gto, TRIM(PROC_GROUP))
            AND (STATUS = 'A' OR LAST_DAY(RELIEVE_DATE) <= LAST_DAY(TO_DATE(:p_prd, 'YYYYMM')))
          ORDER BY 1",
        [':p_site' => $site, ':p_prd' => $period, ':p_gfr' => $grpFrom, ':p_gto' => $grpTo]
    ) ?: []);
}
