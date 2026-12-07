<?php
/*
 * Admin > Attendance > Leave Balance (old leave_balance.php / leave_balance_sv.php).
 * An employee's current leave balances (BCS_LEAVE_BALANCE rows in force today): add, edit
 * and delete while nothing of the balance was consumed. When the employee has an open
 * "Update Employees Leaves" task (emp_leaves, raised for new employees), Submit closes it.
 */

require_once __DIR__ . "/attendanceCommon.php";

/** Leave codes of the login company: [{value, label}]. */
function eppLbLeaveCodes(): array
{
    return eppItemOpts(multiRec(
        "SELECT B.LVE_CODE AS V, MAX(A.LVE_DESC) AS D FROM BCS_FINENT_LEAVES B JOIN BCS_LEAVES A ON A.LVE_CODE = B.LVE_CODE
          WHERE B.FIN_ENTITY = :p_fe GROUP BY B.LVE_CODE ORDER BY 2",
        [':p_fe' => eppAttFinEntity()]
    ));
}

/** The employee's balances in force today, latest first. */
function eppLbRows(string $emp): array
{
    return array_map(fn($r) => [
        'id'       => (string)$r['ID'],
        'lveCode'  => trim((string)$r['LVE_CODE']),
        'lveDesc'  => trim((string)($r['LVE_DESC'] ?? '')),
        'effDate'  => (string)$r['EFF_ISO'],
        'uptoDate' => (string)$r['UPTO_ISO'],
        'avail'    => eppAttDays($r['AVAIL_DAYS']),
        'cons'     => eppAttDays($r['CONS_DAYS']),
        'bal'      => eppAttDays($r['BAL_DAYS']),
        // Edit / delete only while nothing was consumed (as the old page).
        'canEdit'  => (float)($r['CONS_DAYS'] ?? 0) == 0,
    ], multiRec(
        "SELECT B.ID, B.LVE_CODE, B.AVAIL_DAYS, B.CONS_DAYS, B.BAL_DAYS,
                TO_CHAR(B.EFF_DATE, 'YYYY-MM-DD') AS EFF_ISO, TO_CHAR(B.UPTO_DATE, 'YYYY-MM-DD') AS UPTO_ISO,
                (SELECT MAX(L.LVE_DESC) FROM BCS_LEAVES L WHERE L.LVE_CODE = B.LVE_CODE) AS LVE_DESC
           FROM BCS_LEAVE_BALANCE B
          WHERE B.EMP_CODE = :p_emp AND TRUNC(SYSDATE) BETWEEN B.EFF_DATE AND B.UPTO_DATE
          ORDER BY B.EFF_DATE DESC, B.LVE_CODE",
        [':p_emp' => $emp]
    ) ?: []);
}

/** The employee's open "Update Employees Leaves" task id, or ''. */
function eppLbTask(string $emp): string
{
    $rows = multiRec(
        "SELECT MAX(ID) AS ID FROM BCS_USER_TASKS WHERE TRAN_CODE = :p_emp AND STATUS = 'O' AND TASK_ID = " . EPP_ATT_LEAVE_TASK_ID,
        [':p_emp' => $emp]
    );
    return (string)($rows[0]['ID'] ?? '');
}

/** The employee's page data: {employee, rows, taskId}. */
function eppLbEmployeeData(array $employee): array
{
    return ['employee' => $employee, 'rows' => eppLbRows($employee['code']), 'taskId' => eppLbTask($employee['code'])];
}
