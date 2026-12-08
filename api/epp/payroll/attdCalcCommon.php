<?php
/*
 * EPP > Admin > Payroll Process > Attendance Calculation (old attd_summery.php): runs
 * ADMIN_PROC.POP_ATTD_MON for a month and pay site, optionally narrowed to a process group
 * range and an employee range, as before.
 *
 * Changes to the old page: the month must be one of the login year's, the site one of the
 * user's, and a "from" can't be after its "to".
 *
 * Access: users with the page's screen.
 */

require_once __DIR__ . "/../vendor/vendorCommon.php";

const EPP_ATC_PROC = 'attd_summery.php';

function eppAtcAccess(string $empCode): string
{
    return eppVndAccess($empCode, EPP_ATC_PROC, 'attd_summery', 'attendance calculation', true);
}

/** Months of the login year, latest first: [{value, label}] (label MON-YYYY). */
function eppAtcPeriods(): array
{
    $year = trim((string)($_SESSION['epp_context']['year'] ?? ''));
    return $year === '' ? [] : eppVndOpts(multiRec(
        "SELECT TRIM(CODE) AS V, TO_CHAR(TO_DATE(TRIM(CODE), 'YYYYMM'), 'MON-YYYY') AS D FROM BCS_PERIOD
          WHERE TRIM(ACCT_PRD) = :p_year ORDER BY CODE DESC",
        [':p_year' => $year]
    ) ?: [], true);
}

/** Process groups of the site's employees (active, or left by the month's end), as the old page. */
function eppAtcGroups(string $site, string $period): array
{
    return eppVndOpts(multiRec(
        "SELECT DISTINCT TRIM(E.PROC_GROUP) AS V, TRIM(P.PGRP_DESC) AS D
           FROM BCS_EMPLOYEE E JOIN BCS_PAYROLL_GROUPS P ON TRIM(P.PGRP_CODE) = TRIM(E.PROC_GROUP)
          WHERE TRIM(E.PAY_SITE) = :p_site
            AND (E.STATUS = 'A' OR E.RELIEVE_DATE <= LAST_DAY(TO_DATE(:p_prd, 'YYYYMM')))
          ORDER BY 1",
        [':p_site' => $site, ':p_prd' => $period]
    ) ?: []);
}

/** The site's employees in the group range (active, or leaving in or after the month), as the old page. */
function eppAtcEmployees(string $site, string $period, string $grpFrom, string $grpTo): array
{
    return eppVndOpts(multiRec(
        "SELECT TRIM(EMP_CODE) AS V, TRIM(EMP_FNAME) || ' ' || TRIM(EMP_LNAME) AS D
           FROM BCS_EMPLOYEE
          WHERE TRIM(PAY_SITE) = :p_site
            AND TRIM(PROC_GROUP) BETWEEN NVL(:p_gfr, TRIM(PROC_GROUP)) AND NVL(:p_gto, TRIM(PROC_GROUP))
            AND (STATUS = 'A' OR LAST_DAY(TO_DATE(:p_prd, 'YYYYMM')) <= LAST_DAY(RELIEVE_DATE))
          ORDER BY 1",
        [':p_site' => $site, ':p_prd' => $period, ':p_gfr' => $grpFrom, ':p_gto' => $grpTo]
    ) ?: []);
}

/** Month and site from a request; 400 unless in the lists. Returns [period, site]. */
function eppAtcScope(array $in, string $empCode): array
{
    $period = trim((string)($in['period'] ?? ''));
    $site = mb_strtoupper(trim((string)($in['site'] ?? '')));
    $errors = [];
    if (!in_array($period, array_column(eppAtcPeriods(), 'value'), true)) {
        $errors['period'] = "Please select the month.";
    }
    if (!in_array($site, array_column(eppVndUserSites($empCode), 'value'), true)) {
        $errors['site'] = "Please select the site code.";
    }
    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }
    return [$period, $site];
}
