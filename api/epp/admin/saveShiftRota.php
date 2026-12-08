<?php
/*
 * Saves changed rota cells (old emp_shift_rota_sv.php?saveShift, which re-saved every cell):
 * a shift sets the employee's shift of the day; '' (Not Assigned) removes it. Days on leave or
 * already marked present can't be changed, and only active employees of the groups.
 * Request: POST { from, to, groups, cells: [{ emp, date, shift }] }
 * Response: the rota reloaded (as getShiftRota).
 */

require_once __DIR__ . "/shiftRotaCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppRotaAccess($empCode, true);
    [$from, $to, $groups, $dates] = eppRotaRange($data);
    $cells = is_array($data['cells'] ?? null) ? $data['cells'] : [];
    if (!$cells) {
        apiResponse(false, "No shift was changed.", null, 400);
    }
    $rota = eppRotaGet($from, $to, $groups, $dates);
    $byEmp = array_column($rota['employees'], null, 'code');
    $shifts = array_flip(array_column(eppRotaShifts(), 'value'));
    $by = mb_substr($empCode, 0, 10);
    $done = 0;
    foreach ($cells as $cell) {
        $emp = trim((string)($cell['emp'] ?? ''));
        $date = (string)($cell['date'] ?? '');
        $shift = mb_strtoupper(trim((string)($cell['shift'] ?? '')));
        $day = $byEmp[$emp]['days'][$date] ?? null;
        if (!$day) {
            apiResponse(false, "Employee {$emp} / {$date} isn't in the rota. Please get the data again.", null, 400);
        }
        if ($day['state'] !== 'open') {
            apiResponse(false, "{$byEmp[$emp]['name']}'s shift of {$date} can't be changed (" . ($day['state'] === 'leave' ? "on leave" : "attendance already marked") . ").", null, 400);
        }
        if ($shift !== '' && !isset($shifts[$shift])) {
            apiResponse(false, "Shift {$shift} isn't valid. Please reload.", null, 400);
        }
        $where = [':p_emp' => $emp, ':p_dt' => $date];
        $ids = multiRec(
            "SELECT TO_CHAR(ID) AS ID FROM BCS_EMPLOYEE_SHIFTS WHERE TRIM(EMP_CODE) = :p_emp AND TRUNC(ASON_DATE) = TO_DATE(:p_dt, 'YYYY-MM-DD')",
            $where
        ) ?: [];
        if ($shift === '') {
            if ($ids) {
                $b = $where;
                eppTaskExec("DELETE FROM BCS_EMPLOYEE_SHIFTS WHERE TRIM(EMP_CODE) = :p_emp AND TRUNC(ASON_DATE) = TO_DATE(:p_dt, 'YYYY-MM-DD')", $b);
            }
        } elseif ($ids) {
            $b = $where + [':p_shift' => $shift, ':p_chg_by' => $by];
            eppTaskExec(
                "UPDATE BCS_EMPLOYEE_SHIFTS SET SHFT_CODE = :p_shift, CHG_ON = SYSDATE, CHG_BY = :p_chg_by
                  WHERE TRIM(EMP_CODE) = :p_emp AND TRUNC(ASON_DATE) = TO_DATE(:p_dt, 'YYYY-MM-DD')",
                $b
            );
        } else {
            $b = $where + [':p_shift' => $shift, ':p_chg_by' => $by];
            eppTaskExec(
                "INSERT INTO BCS_EMPLOYEE_SHIFTS (EMP_CODE, ASON_DATE, SHFT_CODE, CHG_ON, CHG_BY)
                 VALUES (:p_emp, TO_DATE(:p_dt, 'YYYY-MM-DD'), :p_shift, SYSDATE, :p_chg_by)",
                $b
            );
        }
        $done++;
    }
    oci_commit($sql___func___con);

    apiResponse(true, "{$done} shift(s) saved.", eppRotaGet($from, $to, $groups, $dates));
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("saveShiftRota: " . $e->getMessage());
    apiResponse(false, "Unable to save. Please try again.", null, 500);
}
