<?php
/*
 * EPP > Admin > Payroll > Monthly AD (old emp_month_ad.php, BCS_EMP_MONTH_AD): an employee's
 * allowances / deductions for single periods (month code), each with its type and amount.
 *
 * Rows are saved un-authorized (STATUS N); Send For Authorization raises the employee's
 * "month_ad" task and sets them in process (T); authorizing confirms them (STATUS / CONFIRMED Y,
 * CONF_DATE, CONF_BY), rejecting sets them back to N (eppMoaDecided, called by
 * tasks/decideEppTask.php). Rows from Upload Month AD File are saved confirmed.
 *
 * Changes to the old page:
 *   - editing a row sends it for authorization again (the old update kept its status, so an
 *     authorized amount could be changed without authorization)
 *   - the same AD code can't be added twice for a period (the old page only warned when the
 *     period was picked, and saved anyway)
 *   - nothing can be changed while rows are awaiting authorization
 *   - un-authorized rows can be deleted (the old page had no delete)
 *
 * Access: users with the page's screen; checkers of the month_ad task may view.
 */

require_once __DIR__ . "/../vendor/vendorCommon.php";

const EPP_MOA_PROC = 'emp_month_ad.php';
const EPP_MOA_TASK = 'month_ad';
const EPP_MOA_TABLE = 'BCS_EMP_MONTH_AD';
const EPP_MOA_TYPES = ['F' => 'Fixed', 'P' => 'Percent', 'N' => 'Not Applicable'];

/** 'edit' / 'view' (403 otherwise). */
function eppMoaAccess(string $empCode, bool $needEdit = false): string
{
    return eppVndAccess($empCode, EPP_MOA_PROC, EPP_MOA_TASK, 'monthly AD', $needEdit);
}

function eppMoaNum($value): string
{
    $value = trim((string)($value ?? ''));
    return str_starts_with($value, '.') ? "0{$value}" : $value;
}

/** Periods of the login year: [{value, label}]. */
function eppMoaPeriods(): array
{
    $year = trim((string)($_SESSION['epp_context']['year'] ?? ''));
    return $year === '' ? [] : eppVndOpts(multiRec(
        "SELECT TRIM(CODE) AS V, TRIM(CODE) AS D FROM BCS_PERIOD WHERE TRIM(ACCT_PRD) = :p_year ORDER BY CODE",
        [':p_year' => $year]
    ) ?: [], true);
}

/** Active employees paid at the site: [{value, label}]. */
function eppMoaEmployees(string $site): array
{
    return eppVndOpts(multiRec(
        "SELECT TRIM(EMP_CODE) AS V, TRIM(EMP_FNAME || ' ' || EMP_MNAME) || ' ' || EMP_LNAME AS D
           FROM BCS_EMPLOYEE WHERE TRIM(PAY_SITE) = :p_site AND STATUS = 'A' ORDER BY EMP_CODE",
        [':p_site' => $site]
    ) ?: []);
}

/** The employee (any status): {code, name, site, active}; null when not found. */
function eppMoaEmployee(string $code): ?array
{
    $r = $code === '' ? null : (multiRec(
        "SELECT TRIM(EMP_CODE) AS CODE, TRIM(EMP_FNAME || ' ' || EMP_MNAME) || ' ' || EMP_LNAME AS NAME,
                TRIM(PAY_SITE) AS SITE, TRIM(STATUS) AS STATUS
           FROM BCS_EMPLOYEE WHERE TRIM(EMP_CODE) = :p_emp",
        [':p_emp' => $code]
    )[0] ?? null);
    return $r ? ['code' => $r['CODE'], 'name' => trim((string)$r['NAME']), 'site' => (string)($r['SITE'] ?? ''), 'active' => $r['STATUS'] === 'A'] : null;
}

function eppMoaRequireEmployee($raw): array
{
    $employee = eppMoaEmployee(mb_strtoupper(trim((string)($raw ?? ''))));
    if (!$employee) {
        apiResponse(false, "Please select the employee.", null, 400);
    }
    return $employee;
}

/** The employee's rows, newest period first. status: N (un-authorized) / T (in process) / Y (authorized). */
function eppMoaRows(string $emp): array
{
    return array_map(function ($r) {
        $status = trim((string)($r['STATUS'] ?? ''));
        return [
            'id'         => (string)$r['ID'],
            'AD_CODE'    => trim((string)$r['AD_CODE']),
            'DESCR'      => trim((string)($r['DESCR'] ?? '')),
            'MONTH_CODE' => trim((string)$r['MONTH_CODE']),
            'TYPE'       => trim((string)($r['TYPE'] ?? '')),
            'AMOUNT'     => eppMoaNum($r['AMOUNT']),
            'status'     => $status === 'T' ? 'T' : ($status === 'Y' || $status === 'A' ? 'Y' : 'N'),
        ];
    }, multiRec(
        "SELECT TO_CHAR(M.ID) AS ID, M.AD_CODE, A.DESCR, M.MONTH_CODE, M.TYPE, M.AMOUNT, M.STATUS
           FROM " . EPP_MOA_TABLE . " M LEFT JOIN BCS_ALLW_DEDN A ON TRIM(A.AD_CODE) = TRIM(M.AD_CODE)
          WHERE TRIM(M.EMP_CODE) = :p_emp
          ORDER BY M.MONTH_CODE DESC, M.AD_CODE",
        [':p_emp' => $emp]
    ) ?: []);
}

/** The page's data for an employee. */
function eppMoaGet(array $employee): array
{
    $rows = eppMoaRows($employee['code']);
    $states = array_column($rows, 'status');
    return [
        'employee'  => $employee,
        'rows'      => $rows,
        'inProcess' => in_array('T', $states, true),
        'unsent'    => in_array('N', $states, true),
        'openTask'  => eppVndOpenTask(EPP_MOA_TASK, $employee['code']),
    ];
}

/** Stops when the employee's rows are awaiting authorization. */
function eppMoaStopInProcess(string $emp): void
{
    if (multiRec("SELECT 1 AS OK FROM " . EPP_MOA_TABLE . " WHERE TRIM(EMP_CODE) = :p_emp AND TRIM(STATUS) = 'T' AND ROWNUM = 1", [':p_emp' => $emp])) {
        apiResponse(false, "This employee's monthly AD is awaiting authorization. It can be changed once it's authorized or rejected.", null, 409);
    }
}

/** One row of the employee: {ID, AD_CODE, MONTH_CODE, STATUS}; null when not found. */
function eppMoaRow(string $emp, string $id): ?array
{
    return !ctype_digit($id) ? null : (multiRec(
        "SELECT TO_CHAR(ID) AS ID, TRIM(AD_CODE) AS AD_CODE, TRIM(MONTH_CODE) AS MONTH_CODE, NVL(TRIM(STATUS), 'N') AS STATUS
           FROM " . EPP_MOA_TABLE . " WHERE ID = :p_id AND TRIM(EMP_CODE) = :p_emp",
        [':p_id' => $id, ':p_emp' => $emp]
    )[0] ?? null);
}

/** The month_ad task was decided (inside decideEppTask.php's transaction). */
function eppMoaDecided(string $emp, string $decision, string $empCode): void
{
    $binds = [':p_emp' => $emp];
    if ($decision === 'C') {
        $binds[':p_by'] = mb_substr(mb_strtoupper($empCode), 0, 10);
        eppTaskExec(
            "UPDATE " . EPP_MOA_TABLE . " SET STATUS = 'Y', CONFIRMED = 'Y', CONF_DATE = SYSDATE, CONF_BY = :p_by
              WHERE TRIM(EMP_CODE) = :p_emp AND TRIM(STATUS) = 'T'",
            $binds
        );
    } else {
        eppTaskExec("UPDATE " . EPP_MOA_TABLE . " SET STATUS = 'N', CONFIRMED = 'N' WHERE TRIM(EMP_CODE) = :p_emp AND TRIM(STATUS) = 'T'", $binds);
    }
}
