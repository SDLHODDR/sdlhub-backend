<?php
/*
 * Admin > Attendance > Credit Comp Off (old attd_compoff.php / attd_comp_sv.php).
 * Comp-off days earned by an employee (BCS_ATTD_COMPOFF): entered unauthorized (N), changed
 * or deleted while unauthorized, and Confirm authorizes one (A): its days are added to the
 * employee's comp-off leave balance (leave code = sys param comp_off_code) covering the date,
 * or a balance for that calendar year is created.
 *
 * Listed: from 1 January of the EPP year's start to the EPP year's end (the old page had
 * 01-Jan-2026 written in; this is the same for 2026-27).
 */

require_once __DIR__ . "/attendanceCommon.php";

const EPP_CO_STATUS = ['A' => 'Authorized', 'N' => 'Unauthorized', 'T' => 'Unauthorized'];

/** [from, to] ISO dates the page lists. */
function eppCoWindow(): array
{
    $ctx = $_SESSION['epp_context'] ?? [];
    $fr = eppAttDate($ctx['frDate'] ?? '') ?: date('Y') . '-04-01';
    $to = eppAttDate($ctx['toDate'] ?? '') ?: date('Y-m-d');
    return [substr($fr, 0, 4) . '-01-01', $to];
}

/** Employees (of the user's sites) with comp off in the window: [{value, label}]. */
function eppCoEmployees(string $empCode): array
{
    [$fr, $to] = eppCoWindow();
    return eppItemOpts(multiRec(
        "SELECT DISTINCT C.EMP_CODE AS V, TRIM(E.EMP_FNAME || ' ' || E.EMP_LNAME) AS D
           FROM BCS_ATTD_COMPOFF C
           JOIN BCS_EMPLOYEE E ON E.EMP_CODE = C.EMP_CODE
           JOIN BCS_USER_SITE U ON U.SITE_CODE = E.PAY_SITE
          WHERE TRIM(U.USER_ID) = :p_emp AND NVL(U.STATUS, 'A') = 'A'
            AND C.CO_DATE BETWEEN TO_DATE(:p_fr, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD')
          ORDER BY 1 DESC",
        [':p_emp' => $empCode, ':p_fr' => $fr, ':p_to' => $to]
    ));
}

/** The employee's comp off in the window, by date. */
function eppCoRows(string $emp): array
{
    [$fr, $to] = eppCoWindow();
    return array_map(fn($r) => [
        'id'         => (string)$r['ID'],
        'date'       => (string)$r['CO_ISO'],
        'days'       => eppAttDays($r['NO_DAYS']),
        'remarks'    => trim((string)($r['REMARKS'] ?? '')),
        'status'     => trim((string)($r['STATUS'] ?? '')),
        'statusText' => EPP_CO_STATUS[trim((string)($r['STATUS'] ?? ''))] ?? trim((string)($r['STATUS'] ?? '')),
        'authBy'     => trim((string)($r['AUTH_NAME'] ?? '')),
        'authOn'     => (string)($r['AUTH_TXT'] ?? ''),
    ], multiRec(
        "SELECT ID, TO_CHAR(CO_DATE, 'YYYY-MM-DD') AS CO_ISO, NO_DAYS, REMARKS, STATUS,
                NVL(GET_EMP_NAME(AUTH_BY), AUTH_BY) AS AUTH_NAME, TO_CHAR(AUTH_ON, 'DD-Mon-YYYY') AS AUTH_TXT
           FROM BCS_ATTD_COMPOFF
          WHERE EMP_CODE = :p_emp AND CO_DATE BETWEEN TO_DATE(:p_fr, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD')
          ORDER BY CO_DATE, ID",
        [':p_emp' => $emp, ':p_fr' => $fr, ':p_to' => $to]
    ) ?: []);
}

/** The employee's page data, plus the header list (it changes when the first comp off is saved). */
function eppCoEmployeeData(string $empCode, array $employee): array
{
    return ['employee' => $employee, 'rows' => eppCoRows($employee['code']), 'employees' => eppCoEmployees($empCode)];
}

/** Locks one unauthorized comp off of the employee; stops (rolled back) when it isn't. Returns the row. */
function eppCoLockOpen(string $id, string $emp): array
{
    $rows = multiRec(
        "SELECT ID, STATUS, NO_DAYS, TO_CHAR(CO_DATE, 'YYYY-MM-DD') AS CO_ISO FROM BCS_ATTD_COMPOFF
          WHERE ID = TO_NUMBER(:p_id) AND EMP_CODE = :p_emp FOR UPDATE",
        [':p_id' => $id, ':p_emp' => $emp]
    );
    if (empty($rows)) {
        eppAttFail("This comp off no longer exists. Please reload.", [], 404);
    }
    if (trim((string)$rows[0]['STATUS']) !== 'N') {
        eppAttFail("This comp off was already authorized: it can't be changed.", [], 409);
    }
    return $rows[0];
}
