<?php
/*
 * EPP > Admin > Payroll > Salary Structure (old employee_ad.php, BCS_EMPLOYEE_AD): an
 * employee's allowances / deductions, each with its type, amount and period.
 *
 * Rows are saved un-authorized (CONFIRMED N); Send For Authorization raises the employee's
 * "emp_ad" task and sets them in process (T); authorizing the task confirms them (Y, with
 * CONF_DATE and EMP_CODE_APRV), rejecting sets them back to N (eppSalDecided, called by
 * tasks/decideEppTask.php).
 *
 * Changes to the old page:
 *   - while rows are in process (task open) the structure can't be changed (the old page let
 *     an edit drop a row back to N under an open task, so the task authorized only part of it)
 *   - only un-authorized rows can be deleted (the old page deleted authorized rows, unasked)
 *   - adding a row ends the overlapping row of the same AD code the day before, as before, but
 *     only when that row starts earlier; otherwise the dates are refused
 *   - the reject step's BCS_HR_USER_TASKS insert isn't carried over: it ran only for tasks with
 *     UDF_1, and the old page hid Reject for exactly those tasks
 *
 * Access: users with the page's screen; checkers of the emp_ad task may view.
 */

require_once __DIR__ . "/../vendor/vendorCommon.php";

const EPP_SAL_PROC = 'employee_ad.php';
const EPP_SAL_TASK = 'emp_ad';
const EPP_SAL_TABLE = 'BCS_EMPLOYEE_AD';
const EPP_SAL_TYPES = ['F' => 'Fixed', 'P' => 'Percent'];

/** 'edit' / 'view' (403 otherwise). */
function eppSalAccess(string $empCode, bool $needEdit = false): string
{
    return eppVndAccess($empCode, EPP_SAL_PROC, EPP_SAL_TASK, 'salary structures', $needEdit);
}

/** Number as text, 0.5 not .5. */
function eppSalNum($value): string
{
    $value = trim((string)($value ?? ''));
    return str_starts_with($value, '.') ? "0{$value}" : $value;
}

/** Active sites: [{value, label}]. */
function eppSalSites(): array
{
    return eppVndOpts(multiRec("SELECT TRIM(SITE_CODE) AS V, NVL(SH_DESCR, DESCR) AS D FROM BCS_SITE WHERE STATUS = 'A' ORDER BY SITE_CODE") ?: []);
}

/** Active employees paid at the site: [{value, label}]. */
function eppSalEmployees(string $site): array
{
    return eppVndOpts(multiRec(
        "SELECT TRIM(EMP_CODE) AS V, TRIM(EMP_FNAME || ' ' || EMP_MNAME) || ' ' || EMP_LNAME AS D
           FROM BCS_EMPLOYEE WHERE TRIM(PAY_SITE) = :p_site AND STATUS = 'A' ORDER BY EMP_CODE",
        [':p_site' => $site]
    ) ?: []);
}

/**
 * AD codes that can be set per employee (as the old page): active ones without a result
 * formula, plus the company's PAY_AD_CODE_EXCLUDE codes.
 */
function eppSalAdCodes(): array
{
    $site = trim(eppTaskSite());
    $company = $site === '' ? '' : trim((string)(multiRec(
        "SELECT FIN_ENTITY FROM BCS_SITE WHERE TRIM(SITE_CODE) = :p_site",
        [':p_site' => $site]
    )[0]['FIN_ENTITY'] ?? ''));
    $param = $company === '' ? '' : (string)(multiRec(
        "SELECT PARAM_VALUE FROM BCS_FINENT_PARAMS WHERE PARAM_NAME = 'PAY_AD_CODE_EXCLUDE' AND STATUS = 'A' AND TRIM(FIN_ENTITY) = :p_fin",
        [':p_fin' => $company]
    )[0]['PARAM_VALUE'] ?? '');

    $binds = [];
    foreach (array_values(array_filter(array_map('trim', explode(',', $param)), 'strlen')) as $i => $code) {
        $binds[":p_ad{$i}"] = mb_strtoupper($code);
    }
    $extra = $binds ? " OR TRIM(AD_CODE) IN (" . implode(', ', array_keys($binds)) . ")" : '';

    return eppVndOpts(multiRec(
        "SELECT TRIM(AD_CODE) AS V, DESCR AS D FROM BCS_ALLW_DEDN
          WHERE STATUS = 'A' AND (RES_FORMULA IS NULL{$extra})
          ORDER BY DESCR",
        $binds
    ) ?: []);
}

/** The employee (any status): {code, name, site, active}; null when not found. */
function eppSalEmployee(string $code): ?array
{
    if ($code === '') {
        return null;
    }
    $r = multiRec(
        "SELECT TRIM(EMP_CODE) AS CODE, TRIM(EMP_FNAME || ' ' || EMP_MNAME) || ' ' || EMP_LNAME AS NAME,
                TRIM(PAY_SITE) AS SITE, TRIM(STATUS) AS STATUS
           FROM BCS_EMPLOYEE WHERE TRIM(EMP_CODE) = :p_emp",
        [':p_emp' => $code]
    )[0] ?? null;
    return $r ? [
        'code'   => (string)$r['CODE'],
        'name'   => trim((string)$r['NAME']),
        'site'   => (string)($r['SITE'] ?? ''),
        'active' => $r['STATUS'] === 'A',
    ] : null;
}

/** The employee's rows (by AD code sequence, newest period first, as the old page). */
function eppSalRows(string $emp): array
{
    return array_map(fn($r) => [
        'id'        => (string)$r['ID'],
        'AD_CODE'   => trim((string)$r['AD_CODE']),
        'DESCR'     => trim((string)($r['DESCR'] ?? '')),
        'PAYABLE'   => trim((string)($r['PAYABLE'] ?? '')),
        'TYPE'      => trim((string)($r['TYPE'] ?? '')),
        'EFF_DATE'  => (string)($r['EFF_DATE'] ?? ''),
        'EXP_DATE'  => (string)($r['EXP_DATE'] ?? ''),
        'AMOUNT'    => eppSalNum($r['AMOUNT']),
        'confirmed' => trim((string)($r['CONFIRMED'] ?? '')) ?: 'N',
        // Past rows (ended before today) are history: no edit.
        'past'      => $r['PAST'] === 'Y',
    ], multiRec(
        "SELECT TO_CHAR(E.ID) AS ID, E.AD_CODE, A.DESCR, A.PAYABLE, E.TYPE,
                TO_CHAR(E.EFF_DATE, 'YYYY-MM-DD') AS EFF_DATE, TO_CHAR(E.EXP_DATE, 'YYYY-MM-DD') AS EXP_DATE,
                E.AMOUNT, E.CONFIRMED,
                CASE WHEN E.EXP_DATE < TRUNC(SYSDATE) THEN 'Y' ELSE 'N' END AS PAST
           FROM " . EPP_SAL_TABLE . " E
           LEFT JOIN BCS_ALLW_DEDN A ON TRIM(A.AD_CODE) = TRIM(E.AD_CODE)
          WHERE TRIM(E.EMP_CODE) = :p_emp
          ORDER BY A.SEQ_NO, E.AD_CODE, E.EFF_DATE DESC",
        [':p_emp' => $emp]
    ) ?: []);
}

/** Monthly allowances / deductions as of today (old page: GET_CTC_ALLW / GET_CTC_DEDN over 12). */
function eppSalTotals(string $emp): array
{
    $r = multiRec(
        "SELECT GET_CTC_ALLW(:p_emp, SYSDATE) AS ALLW, GET_CTC_DEDN(:p_emp, SYSDATE) AS DEDN FROM DUAL",
        [':p_emp' => $emp]
    )[0] ?? [];
    return [
        'allowances' => round(((float)($r['ALLW'] ?? 0)) / 12, 2),
        'deductions' => round(((float)($r['DEDN'] ?? 0)) / 12, 2),
    ];
}

/** The page's data for an employee. */
function eppSalGet(array $employee): array
{
    $rows = eppSalRows($employee['code']);
    $states = array_column($rows, 'confirmed');
    return [
        'employee'  => $employee,
        'rows'      => $rows,
        'inProcess' => in_array('T', $states, true),
        'unsent'    => in_array('N', $states, true),
        'openTask'  => eppVndOpenTask(EPP_SAL_TASK, $employee['code']),
    ] + eppSalTotals($employee['code']);
}

/** The employee from a request value; 404 when not found. */
function eppSalRequireEmployee($raw): array
{
    $employee = eppSalEmployee(mb_strtoupper(trim((string)($raw ?? ''))));
    if (!$employee) {
        apiResponse(false, "Please select the employee.", null, 400);
    }
    return $employee;
}

/** Stops when the employee's rows are awaiting authorization. */
function eppSalStopInProcess(string $emp): void
{
    $rows = multiRec(
        "SELECT 1 AS OK FROM " . EPP_SAL_TABLE . " WHERE TRIM(EMP_CODE) = :p_emp AND TRIM(CONFIRMED) = 'T' AND ROWNUM = 1",
        [':p_emp' => $emp]
    );
    if (!empty($rows)) {
        apiResponse(false, "This salary structure is awaiting authorization. It can be changed once it's authorized or rejected.", null, 409);
    }
}

/** One row of the employee: {ID, AD_CODE, CONFIRMED, PAST}; null when not found. */
function eppSalRow(string $emp, string $id): ?array
{
    if (!ctype_digit($id)) {
        return null;
    }
    return multiRec(
        "SELECT TO_CHAR(ID) AS ID, TRIM(AD_CODE) AS AD_CODE, NVL(TRIM(CONFIRMED), 'N') AS CONFIRMED,
                CASE WHEN EXP_DATE < TRUNC(SYSDATE) THEN 'Y' ELSE 'N' END AS PAST
           FROM " . EPP_SAL_TABLE . " WHERE ID = :p_id AND TRIM(EMP_CODE) = :p_emp",
        [':p_id' => $id, ':p_emp' => $emp]
    )[0] ?? null;
}

/** Rows of the employee + AD code whose period overlaps [from, to] (but $skipId). */
function eppSalOverlaps(string $emp, string $adCode, string $from, string $to, string $skipId = ''): array
{
    return multiRec(
        "SELECT TO_CHAR(ID) AS ID, TO_CHAR(EFF_DATE, 'YYYY-MM-DD') AS EFF_DATE, TO_CHAR(EXP_DATE, 'YYYY-MM-DD') AS EXP_DATE
           FROM " . EPP_SAL_TABLE . "
          WHERE TRIM(EMP_CODE) = :p_emp AND TRIM(AD_CODE) = :p_ad AND TO_CHAR(ID) <> :p_skip
            AND EFF_DATE <= TO_DATE(:p_to, 'YYYY-MM-DD') AND NVL(EXP_DATE, DATE '9999-12-31') >= TO_DATE(:p_from, 'YYYY-MM-DD')
          ORDER BY EFF_DATE",
        [':p_emp' => $emp, ':p_ad' => $adCode, ':p_skip' => $skipId === '' ? '-' : $skipId, ':p_from' => $from, ':p_to' => $to]
    ) ?: [];
}

/** dd-Mon-yyyy for messages. */
function eppSalShow(string $ymd): string
{
    $d = DateTime::createFromFormat('Y-m-d', $ymd);
    return $d ? $d->format('d-M-Y') : $ymd;
}

/**
 * The emp_ad task was decided (tasks/decideEppTask.php, inside its transaction):
 * authorized confirms the employee's in-process rows, rejected sets them back to N.
 */
function eppSalDecided(string $emp, string $decision, string $empCode): void
{
    $binds = [':p_emp' => $emp];
    if ($decision === 'C') {
        $binds[':p_aprv'] = mb_substr(mb_strtoupper($empCode), 0, 10);
        eppTaskExec(
            "UPDATE " . EPP_SAL_TABLE . " SET CONFIRMED = 'Y', CONF_DATE = SYSDATE, EMP_CODE_APRV = :p_aprv
              WHERE TRIM(EMP_CODE) = :p_emp AND TRIM(CONFIRMED) = 'T'",
            $binds
        );
    } else {
        eppTaskExec("UPDATE " . EPP_SAL_TABLE . " SET CONFIRMED = 'N' WHERE TRIM(EMP_CODE) = :p_emp AND TRIM(CONFIRMED) = 'T'", $binds);
    }
}
