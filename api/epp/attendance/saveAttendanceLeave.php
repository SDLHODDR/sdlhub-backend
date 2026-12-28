<?php
/*
 * Leave popup: Save (old attendance_sv.php?saveLeave).
 * Request:  POST { screen, emp, lveCode, fr, to, dayType (F|H), remarks }
 * Response: { message }; field errors in errors.
 *
 * In one transaction, with the employee locked:
 *  - When the employee has leave on the dates: every approved (N) leave from fr to to is
 *    authorized (A) with the chosen code (the popup's Upto Date may take in the following days);
 *    when the code differs from the employee's request (BCS_EMP_LEAVES_TEMP), the days move from
 *    the requested code's balance to the new one (the leave's own days, so 0.5 for a half day). A
 *    one-date save of a one-date leave also takes the Day field: Full <-> Half changes NO_DAYS and
 *    the balance by the difference (the old page showed the field but ignored it). Authorized leave in the range is left as it is
 *    (named in the message); only authorized leave there stops the save ("already exists").
 *  - Otherwise a new authorized leave is added, one row per day (half day: a single day only).
 *    Codes other than the system ones (sys param LEAVE) need the balance (and the company's
 *    min / max days); each day consumes the balance covering it. The day's attendance work days
 *    go down, a regularization of that day is undone as before, and a punched day is worked
 *    out again (PROCESS_ATTD_MANUAL).
 * Changed from the old page: a day with no balance row covering it stops the save (the old page
 * created a balance from the leave itself); the half-day check and the balance check, done only
 * in the browser before, are also done here.
 */

require_once __DIR__ . "/attendancePopupCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}
$screen = eppAttPopupScreen($empCode, $data);
$employee = eppDaEditableEmployee($empCode, trim((string)($data['emp'] ?? '')), $screen === 'fieldleave');
$emp = $employee['code'];

$code = trim((string)($data['lveCode'] ?? ''));
$fr = eppAttDate($data['fr'] ?? '');
$to = eppAttDate($data['to'] ?? '');
$dayType = (string)($data['dayType'] ?? 'F');
$remarks = trim(preg_replace('/\s+/u', ' ', (string)($data['remarks'] ?? '')));

$errors = [];
if ($code === '') {
    $errors['lveCode'] = "Please select the leave code.";
} elseif (!in_array($code, array_column(eppApLeaveCodes($emp), 'value'), true)) {
    $errors['lveCode'] = "The employee can't take this leave.";
}
if ($fr === '') {
    $errors['fr'] = "Please select the from date.";
}
if ($to === '') {
    $errors['to'] = "Please select the upto date.";
} elseif ($fr !== '' && $to < $fr) {
    $errors['to'] = "Upto date can't be before the from date.";
}
if (!in_array($dayType, ['F', 'H'], true)) {
    $errors['dayType'] = "Please select the day.";
} elseif ($dayType === 'H' && $fr !== '' && $to !== '' && $fr !== $to) {
    $errors['dayType'] = "Half day is for a single date only.";
}
if ($remarks === '') {
    $errors['remarks'] = "Please enter the description.";
} elseif (mb_strlen($remarks) > ($remarksMax = eppApRemarksMax())) {
    $errors['remarks'] = "Description can be at most {$remarksMax} characters.";
}
if ($errors) {
    apiResponse(false, reset($errors), null, 400, $errors);
}

$dates = eppDaDates($fr, $to);
$total = count($dates) - ($dayType === 'H' ? 0.5 : 0);
$by = mb_substr(mb_strtoupper($empCode), 0, 10);

try {
    eppApLockEmployee($emp);
    $existing = eppApLeavesIn($emp, $fr, $to);

    if ($existing) {
        $span = fn($l) => eppApShow($l['FR']) . ($l['TOD'] !== $l['FR'] ? ' to ' . eppApShow($l['TOD']) : '');
        $done = array_values(array_filter($existing, fn($l) => trim((string)$l['STATUS']) === 'A'));
        $pending = array_values(array_filter($existing, fn($l) => trim((string)$l['STATUS']) === 'N'));
        if (!$pending) {
            $list = implode(', ', array_map($span, $done));
            eppApFail("Leave already exists for {$list}.", ['fr' => "Leave already exists for {$list}."], 409);
        }
        // Authorize the approved leave in the range (the Upto Date may take in the following
        // days); leave already authorized there is left as it is, as on the old page.
        foreach ($pending as $l) {
            $old = multiRec(
                "SELECT TRIM(LVE_CODE) AS LVE_CODE FROM BCS_EMP_LEAVES_TEMP
                  WHERE EMP_CODE = :p_emp
                    AND (LVE_DATE_FR BETWEEN TO_DATE(:p_fr, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD')
                         OR LVE_DATE_TO BETWEEN TO_DATE(:p_fr, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD')
                         OR TO_DATE(:p_fr, 'YYYY-MM-DD') BETWEEN LVE_DATE_FR AND LVE_DATE_TO)
                  ORDER BY ID",
                [':p_emp' => $emp, ':p_fr' => $l['FR'], ':p_to' => $l['TOD']]
            );
            // E-Portal's approval already took the row's NO_DAYS off the requested code's balance.
            $oldDays = (float)$l['NO_DAYS'] ?: (float)count(eppDaDates($l['FR'], $l['TOD']));
            // A one-date save may change a one-date leave between Full and Half day (Day field).
            $newDays = $fr === $to && $l['FR'] === $l['TOD'] ? ($dayType === 'H' ? 0.5 : 1.0) : $oldDays;
            $ub = [':p_code' => $code, ':p_by' => $by, ':p_days' => (string)$newDays, ':p_id' => (string)$l['ID']];
            eppItemExec(
                "UPDATE BCS_EMP_LEAVES SET LVE_CODE = :p_code, NO_DAYS = " . eppItemNumSql(':p_days') . ", STATUS = 'A',
                        STATUS_DATE = SYSDATE, CHG_BY = :p_by
                  WHERE ID = TO_NUMBER(:p_id) AND STATUS = 'N'",
                $ub
            );
            $oldCode = trim((string)($old[0]['LVE_CODE'] ?? '')) ?: trim((string)$l['LVE_CODE']);
            if ($oldCode !== '' && $oldCode !== $code) {
                // The requested code's days move to the chosen code (the leave's own days, so 0.5 for a half day).
                eppApConsume($emp, $oldCode, $l['FR'], -$oldDays);
                eppApConsume($emp, $code, $l['FR'], $newDays, true);
            } elseif ($newDays != $oldDays) {
                // Same code, Full <-> Half day: only the difference.
                eppApConsume($emp, $code, $l['FR'], $newDays - $oldDays);
            }
        }
        oci_commit($sql___func___con);
        $message = count($pending) === 1 ? "Leave authorized." : count($pending) . " leaves authorized.";
        if ($done) {
            $message .= " Already authorized: " . implode(', ', array_map($span, $done)) . ".";
        }
        apiResponse(true, $message);
    }

    // New leave.
    $info = eppApLeaveBalance($emp, $fr, $code);
    if (!$info['system']) {
        if ((float)$info['balance'] < $total) {
            eppApFail("Leave balance is less: {$info['balance']} day(s) of {$code} left.", ['lveCode' => "Leave balance is less: {$info['balance']} day(s) left."]);
        }
        if ($info['min'] !== '' && (float)$info['min'] > 0 && $total < (float)$info['min']) {
            eppApFail("{$code} needs at least {$info['min']} day(s).", ['to' => "{$code} needs at least {$info['min']} day(s)."]);
        }
        if ($info['max'] !== '' && (float)$info['max'] > 0 && $total > (float)$info['max']) {
            eppApFail("{$code} allows at most {$info['max']} day(s).", ['to' => "{$code} allows at most {$info['max']} day(s)."]);
        }
    }

    foreach ($dates as $d) {
        $n = count($dates) === 1 ? (float)$total : 1.0;
        $att = multiRec(
            "SELECT ID, SHIFT FROM BCS_ATTD_REG WHERE EMP_CODE = :p_emp AND ATTD_DATE = TO_DATE(:p_dt, 'YYYY-MM-DD') AND ROWNUM = 1",
            [':p_emp' => $emp, ':p_dt' => $d]
        );
        $lb = [':p_emp' => $emp, ':p_dt' => $d, ':p_code' => $code, ':p_n' => (string)$n, ':p_rem' => $remarks, ':p_by' => $by];
        eppItemExec(
            "INSERT INTO BCS_EMP_LEAVES (EMP_CODE, LVE_DATE_FR, LVE_DATE_TO, LVE_CODE, EMP_CODE_APRV, APRV_DATE, USE_FLAG, NO_DAYS,
                    STATUS, STATUS_DATE, PRD_CODE, CHG_ON, CHG_BY, REMARKS)
             VALUES (:p_emp, TO_DATE(:p_dt, 'YYYY-MM-DD'), TO_DATE(:p_dt, 'YYYY-MM-DD'), :p_code, :p_by, SYSDATE, 'C', " . eppItemNumSql(':p_n') . ",
                    'A', SYSDATE,
                    (SELECT MAX(CODE) FROM BCS_PERIOD WHERE TO_DATE(:p_dt, 'YYYY-MM-DD') BETWEEN FR_DATE AND TO_DATE),
                    SYSDATE, :p_by, :p_rem)",
            $lb
        );
        $wb = [':p_emp' => $emp, ':p_dt' => $d, ':p_n' => (string)$n];
        $minusDays = "UPDATE BCS_ATTD_REG SET WORK_DAYS = WORK_DAYS - " . eppItemNumSql(':p_n') . "
                       WHERE EMP_CODE = :p_emp AND ATTD_DATE = TO_DATE(:p_dt, 'YYYY-MM-DD')";
        if (!empty($att)) {
            eppItemExec($minusDays, $wb);
        }
        if (!$info['system'] && eppApConsume($emp, $code, $d, $n, true) === 0) {
            eppApFail("No {$code} balance covers " . eppApShow($d) . ". Please add it in Leave Balance first.", ['lveCode' => "No {$code} balance covers " . eppApShow($d) . "."]);
        }

        // A regularization of the day, as before.
        $regl = multiRec(
            "SELECT ID, ATTD_TYPE FROM BCS_ATTD_REGULARIZE WHERE EMP_CODE = :p_emp AND ATTD_DATE = TO_DATE(:p_dt, 'YYYY-MM-DD') AND ROWNUM = 1",
            [':p_emp' => $emp, ':p_dt' => $d]
        );
        $rType = trim((string)($regl[0]['ATTD_TYPE'] ?? ''));
        $kb = [':p_emp' => $emp, ':p_dt' => $d];
        $delDay = function () use ($kb) {
            $a = $kb;
            eppItemExec("DELETE FROM BCS_ATTD_REG WHERE EMP_CODE = :p_emp AND ATTD_DATE = TO_DATE(:p_dt, 'YYYY-MM-DD')", $a);
            $c = $kb;
            eppItemExec("DELETE FROM BCS_ATTD_REGULARIZE WHERE EMP_CODE = :p_emp AND ATTD_DATE = TO_DATE(:p_dt, 'YYYY-MM-DD')", $c);
        };
        if ($rType === 'F') {
            if ($n == 1) {
                $delDay();
            } else {
                $w2 = $wb;
                eppItemExec($minusDays, $w2);
                $rb = [':p_id' => (string)$regl[0]['ID']];
                eppItemExec("UPDATE BCS_ATTD_REGULARIZE SET ATTD_TYPE = 'H' WHERE ID = TO_NUMBER(:p_id)", $rb);
            }
        } elseif ($rType === 'H') {
            if ($n == 1) {
                $delDay();
            } else {
                $p = multiRec(
                    "SELECT IN_TIME FROM BCS_ATTD_REG WHERE EMP_CODE = :p_emp AND ATTD_DATE = TO_DATE(:p_dt, 'YYYY-MM-DD') AND IN_TIME IS NOT NULL",
                    $kb
                );
                if (!empty($p)) {
                    $c = $kb;
                    eppItemExec("DELETE FROM BCS_ATTD_REGULARIZE WHERE EMP_CODE = :p_emp AND ATTD_DATE = TO_DATE(:p_dt, 'YYYY-MM-DD')", $c);
                }
            }
        }
        $shift = trim((string)($att[0]['SHIFT'] ?? ''));
        if ($shift !== '') {
            $pb = [':p_emp' => $emp, ':p_dt' => $d, ':p_shift' => $shift];
            eppItemExec("BEGIN PROCESS_ATTD_MANUAL(:p_emp, TO_DATE(:p_dt, 'YYYY-MM-DD'), :p_shift); END;", $pb);
        }
    }
    oci_commit($sql___func___con);
    apiResponse(true, "Leave saved: " . eppAttDays($total) . " day(s) of {$code}.");
} catch (Throwable $e) {
    oci_rollback($sql___func___con);
    error_log("saveAttendanceLeave: " . $e->getMessage());
    apiResponse(false, "Unable to save the leave. Nothing was changed.", null, 500);
}
