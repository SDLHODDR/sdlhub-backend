<?php
/*
 * Attendance popups shared by Daily Attendance, Employee Attendance and Field Leave (old
 * emp_attd_leave.php, emp_attd_regularize.php, emp_attd_regularize_tour.php and their
 * attendance_sv.php handlers):
 *
 *   Leave       authorize the employee's approved (N) leave for the dates, or add an
 *               authorized leave (one row per day; the balance is consumed); Delete gives
 *               the balance back.
 *   Regularize  mark days present (half / full) with a reason (outdoor, permission ...).
 *   Tour        mark days on tour (present, regularized as transit).
 *
 * Saves run in one transaction, with the employee locked so two people can't change the same
 * days at once. Dates are ISO. Old quirks that wrote the wrong rows are noted where fixed.
 */

require_once __DIR__ . "/dailyAttendanceCommon.php";

const EPP_AP_DAY_TYPES = [['value' => 'F', 'label' => 'Full Day'], ['value' => 'H', 'label' => 'Half Day']];
const EPP_AP_REG_DAY_TYPES = [
    ['value' => 'H', 'label' => 'Half Day'], ['value' => 'F', 'label' => 'Full Day'], ['value' => 'R', 'label' => 'Regularize'],
];

/** Stops (rolled back) with a message, field errors optional. */
function eppApFail(string $message, array $errors = [], int $code = 400): void
{
    eppAttFail($message, $errors, $code);
}

/** Locks the employee's row: changes to the same employee's days wait for each other. */
function eppApLockEmployee(string $emp): void
{
    $b = [':p_emp' => $emp];
    eppItemExec("UPDATE BCS_EMPLOYEE SET EMP_CODE = EMP_CODE WHERE EMP_CODE = :p_emp", $b);
}

/** Leave codes that need no balance (sys param LEAVE, e.g. "LWP"). */
function eppApSystemLeaves(): array
{
    $r = multiRec("SELECT VALUE FROM BCS_SYS_PARAMS WHERE KEY = 'LEAVE' AND STATUS = 'A'");
    return array_values(array_filter(array_map('trim', explode(',', (string)($r[0]['VALUE'] ?? '')))));
}

/** Leave codes for the employee: the system ones and those the employee has a balance of. */
function eppApLeaveCodes(string $emp): array
{
    $sys = eppApSystemLeaves();
    $b = [':p_emp' => $emp];
    $sysIn = 'NULL';
    if ($sys) {
        $names = [];
        foreach ($sys as $i => $c) {
            $b[":p_s{$i}"] = $c;
            $names[] = ":p_s{$i}";
        }
        $sysIn = implode(', ', $names);
    }
    return eppItemOpts(multiRec(
        "SELECT V, MAX(D) AS D FROM (
            SELECT FLV.LVE_CODE AS V, LV.LVE_DESC AS D FROM BCS_FINENT_LEAVES FLV JOIN BCS_LEAVES LV ON FLV.LVE_CODE = LV.LVE_CODE
             WHERE LV.LVE_CODE IN ({$sysIn})
            UNION
            SELECT LVE_CODE, LVE_DESC FROM BCS_LEAVES
             WHERE LVE_CODE IN (SELECT LVE_CODE FROM BCS_LEAVE_BALANCE WHERE EMP_CODE = :p_emp AND STATUS = 'A')
         ) GROUP BY V ORDER BY V",
        $b
    ));
}

/**
 * Balance of a leave code on a date: {balance, unapproved, net, min, max, system}
 * (ADMIN_PROC.GET_EMP_LEAVE_BALANCE / GET_EMP_UNAUTH_LEAVES; min / max days of the company).
 */
function eppApLeaveBalance(string $emp, string $date, string $code): array
{
    if ($code === '') {
        return ['balance' => '', 'unapproved' => '', 'net' => '', 'min' => '', 'max' => '', 'system' => false];
    }
    $r = multiRec(
        "SELECT ADMIN_PROC.GET_EMP_LEAVE_BALANCE(:p_emp, TO_DATE(:p_dt, 'YYYY-MM-DD'), :p_code) AS BAL,
                ADMIN_PROC.GET_EMP_UNAUTH_LEAVES(:p_emp, TO_DATE(:p_dt, 'YYYY-MM-DD'), :p_code) AS UNAUTH,
                (SELECT MAX(MIN_ALLOWED) FROM BCS_FINENT_LEAVES WHERE LVE_CODE = :p_code AND FIN_ENTITY = :p_fe) AS MIN_A,
                (SELECT MAX(MAX_ALLOWED) FROM BCS_FINENT_LEAVES WHERE LVE_CODE = :p_code AND FIN_ENTITY = :p_fe) AS MAX_A
           FROM DUAL",
        [':p_emp' => $emp, ':p_dt' => $date, ':p_code' => $code, ':p_fe' => eppAttFinEntity()]
    );
    $bal = (float)($r[0]['BAL'] ?? 0);
    $un = (float)($r[0]['UNAUTH'] ?? 0);
    return [
        'balance'    => eppAttDays($bal),
        'unapproved' => eppAttDays($un),
        'net'        => eppAttDays($bal - $un),
        'min'        => eppAttDays($r[0]['MIN_A'] ?? ''),
        'max'        => eppAttDays($r[0]['MAX_A'] ?? ''),
        'system'     => in_array($code, eppApSystemLeaves(), true),
    ];
}

/** Leaves (N or A) of the employee touching [fr, to] (the old overlap test). */
/** Size of the leave description (BCS_EMP_LEAVES.REMARKS); 60 if it can't be read, as the old page. */
function eppApRemarksMax(): int
{
    $r = multiRec(
        "SELECT CHAR_LENGTH FROM ALL_TAB_COLUMNS
          WHERE TABLE_NAME = 'BCS_EMP_LEAVES' AND COLUMN_NAME = 'REMARKS'
            AND OWNER = SYS_CONTEXT('USERENV', 'CURRENT_SCHEMA')"
    );
    return (int)($r[0]['CHAR_LENGTH'] ?? 0) ?: 60;
}

function eppApLeavesIn(string $emp, string $fr, string $to): array
{
    return multiRec(
        "SELECT ID, LVE_CODE, STATUS, NVL(NO_DAYS, 0) AS NO_DAYS,
                TO_CHAR(LVE_DATE_FR, 'YYYY-MM-DD') AS FR, TO_CHAR(LVE_DATE_TO, 'YYYY-MM-DD') AS TOD
           FROM BCS_EMP_LEAVES
          WHERE EMP_CODE = :p_emp AND STATUS IN ('N', 'A')
            AND (LVE_DATE_FR BETWEEN TO_DATE(:p_fr, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD')
                 OR LVE_DATE_TO BETWEEN TO_DATE(:p_fr, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD')
                 OR TO_DATE(:p_fr, 'YYYY-MM-DD') BETWEEN LVE_DATE_FR AND LVE_DATE_TO)
          ORDER BY LVE_DATE_FR, ID",
        [':p_emp' => $emp, ':p_fr' => $fr, ':p_to' => $to]
    ) ?: [];
}

/** Changes the balance of $code covering $date by $days consumed (negative gives back); returns rows changed. */
function eppApConsume(string $emp, string $code, string $date, float $days, bool $count = false): int
{
    $b = [':p_emp' => $emp, ':p_code' => trim($code), ':p_dt' => $date, ':p_n' => (string)$days];
    return eppItemExec(
        "UPDATE BCS_LEAVE_BALANCE SET CONS_DAYS = NVL(CONS_DAYS, 0) + " . eppItemNumSql(':p_n') . ",
                BAL_DAYS = NVL(BAL_DAYS, 0) - " . eppItemNumSql(':p_n') . ($count ? ", APPLY_COUNT = NVL(APPLY_COUNT, 0) + 1" : '') . "
          WHERE EMP_CODE = :p_emp AND TRIM(LVE_CODE) = :p_code AND TO_DATE(:p_dt, 'YYYY-MM-DD') BETWEEN EFF_DATE AND UPTO_DATE",
        $b
    );
}

/** dd-Mon-yyyy of an ISO date, for messages. */
function eppApShow(string $iso): string
{
    return $iso === '' ? '' : date('d-M-Y', strtotime($iso));
}

/**
 * Marks an EPORTAL outdoor duty / tour gate pass cancelled (X) when its tour or
 * regularization is deleted here, and closes its open ePortal tasks: the manager's
 * approval (349), the employee's post meeting remarks (22) and the manager's review (21).
 * Without that the tasks stayed open in ePortal for a cancelled request.
 */
function eppApCancelGatePass(string $gpassId, string $by): void
{
    $b = [':p_id' => $gpassId, ':p_by' => $by];
    eppItemExec("UPDATE EPORTAL.EPT_EMPLOYEE_GPASS SET STATUS = 'X', CHG_BY = :p_by, CHG_ON = SYSDATE WHERE ID = TO_NUMBER(:p_id)", $b);
    $t = [':p_id' => $gpassId, ':p_by' => $by];
    eppItemExec(
        "UPDATE EPORTAL.EPT_USER_TASKS
            SET STATUS = 'C', AUTH_BY = :p_by, AUTH_ON = SYSDATE, CHG_ON = SYSDATE,
                REMARKS = 'Closed: outdoor duty cancelled in EPP attendance'
          WHERE TASK_ID IN ('349', '22', '21') AND TRAN_CODE = :p_id AND STATUS = 'O'",
        $t
    );
}
