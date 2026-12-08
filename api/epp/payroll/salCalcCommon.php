<?php
/*
 * EPP > Admin > Payroll Process > Salary Calculation (old salary_cal.php): queues
 * ADMIN_PROC.CALC_PROJ_SALARY as a database job (it runs about 20 seconds later and takes a few
 * minutes), for a pay site, processing date, type (projection / salary / arrears) and month
 * range, optionally narrowed to a process group range and an employee range, as before. The
 * group and employee lists are those of Attendance Calculation, as of Month To.
 *
 * Changes to the old page: the months must be in the lists and Month From can't be after Month
 * To; the site must be one of the user's; group and employee codes are checked before they go
 * into the job; the projection task path (TASK_ID) is not carried over, as its task is no
 * longer raised anywhere.
 *
 * Access: users with the page's screen.
 */

require_once __DIR__ . "/attdCalcCommon.php";

const EPP_SLC_PROC = 'salary_cal.php';
const EPP_SLC_TYPES = ['PP' => 'Projection', 'PY' => 'Salary', 'AR' => 'Arrears'];

function eppSlcAccess(string $empCode): string
{
    return eppVndAccess($empCode, EPP_SLC_PROC, 'salary_cal', 'salary calculation', true);
}

/** Months from $back months before the login year onwards, latest first (old Month From / To list). */
function eppSlcMonths(int $back = 12): array
{
    $ctx = $_SESSION['epp_context'] ?? [];
    $year = trim((string)($ctx['year'] ?? ''));
    $from = trim((string)($ctx['frDate'] ?? ''));
    $time = $from !== '' ? strtotime($from) : false;
    if ($year === '' || $time === false) {
        return [];
    }
    return eppVndOpts(multiRec(
        "SELECT V, D FROM (
            SELECT TRIM(CODE) AS V, TO_CHAR(TO_DATE(TRIM(CODE), 'YYYYMM'), 'MON-YYYY') AS D FROM BCS_PERIOD
             WHERE FR_DATE >= ADD_MONTHS(TO_DATE(:p_from, 'YYYY-MM-DD'), -:p_back)
            UNION
            SELECT TRIM(CODE), TO_CHAR(TO_DATE(TRIM(CODE), 'YYYYMM'), 'MON-YYYY') FROM BCS_PERIOD WHERE TRIM(ACCT_PRD) = :p_year
         ) ORDER BY V DESC",
        [':p_from' => date('Y-m-d', $time), ':p_back' => $back, ':p_year' => $year]
    ) ?: [], true);
}

/** The login year's months, latest first (old Arrears Considered In Period list). */
function eppSlcArrearMonths(): array
{
    return eppAtcPeriods();
}
