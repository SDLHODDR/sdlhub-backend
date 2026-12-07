<?php
/*
 * Daily Attendance: "Attendance" popup, an employee's in / out time and shift for a day
 * (old emp_attd_daily.php -> attendance_sv.php?saveAttd).
 * Request:  POST { screen ('day' | 'emp' | 'fieldleave'), emp, date, inTime "HH:MM", outTime "HH:MM" or '', shift }
 * Response: { message } ; field errors in errors.
 *
 * In one transaction: the day's BCS_ATTD_REG row is updated or added (status A); with an out
 * time, PROCESS_ATTD_MANUAL works out the day (it doesn't commit). In = out deletes the
 * day's attendance row, as before.
 */

require_once __DIR__ . "/dailyAttendanceCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}
$screen = eppAttPopupScreen($empCode, $data);

$date = eppAttDate($data['date'] ?? '');
$in = trim((string)($data['inTime'] ?? ''));
$out = trim((string)($data['outTime'] ?? ''));
$shift = trim((string)($data['shift'] ?? ''));
$employee = eppDaEditableEmployee($empCode, trim((string)($data['emp'] ?? '')), $screen === 'fieldleave');

$hm = '/^([01]\d|2[0-3]):[0-5]\d$/';
$errors = [];
if ($date === '') {
    $errors['date'] = "Invalid date.";
}
if ($in === '') {
    $errors['inTime'] = "Please select the in time.";
} elseif (!preg_match($hm, $in)) {
    $errors['inTime'] = "Invalid in time.";
}
if ($out !== '' && !preg_match($hm, $out)) {
    $errors['outTime'] = "Invalid out time.";
} elseif ($out !== '' && $in !== '' && $out < $in) {
    $errors['outTime'] = "Out time can't be before the in time.";
}
if ($shift === '') {
    $errors['shift'] = "Please select the shift.";
} elseif (!in_array($shift, array_column(eppDaShifts(), 'value'), true)) {
    $errors['shift'] = "Unknown shift.";
}
if ($errors) {
    apiResponse(false, reset($errors), null, 400, $errors);
}

try {
    $kb = [':p_emp' => $employee['code'], ':p_dt' => $date];
    $row = multiRec(
        "SELECT ID FROM BCS_ATTD_REG WHERE EMP_CODE = :p_emp AND ATTD_DATE = TO_DATE(:p_dt, 'YYYY-MM-DD') AND ROWNUM = 1 FOR UPDATE",
        $kb
    );
    $id = (string)($row[0]['ID'] ?? '');

    if ($in === $out) {
        if ($id !== '') {
            $db = [':p_id' => $id];
            eppItemExec("DELETE FROM BCS_ATTD_REG WHERE ID = TO_NUMBER(:p_id)", $db);
        }
        oci_commit($sql___func___con);
        apiResponse(true, $id !== '' ? "Attendance deleted (in and out time were the same)." : "Nothing to save: in and out time are the same.");
    }

    $b = [
        ':p_dt' => $date, ':p_in' => "{$date} {$in}", ':p_out' => $out === '' ? null : "{$date} {$out}", ':p_shift' => $shift,
    ];
    if ($id !== '') {
        $b[':p_id'] = $id;
        eppItemExec(
            "UPDATE BCS_ATTD_REG SET ATTD_DATE = TO_DATE(:p_dt, 'YYYY-MM-DD'), IN_TIME = TO_DATE(:p_in, 'YYYY-MM-DD HH24:MI'),
                    OUT_TIME = TO_DATE(:p_out, 'YYYY-MM-DD HH24:MI'), STATUS = 'A', SHIFT = :p_shift
              WHERE ID = TO_NUMBER(:p_id)",
            $b
        );
    } else {
        $b += [':p_emp' => $employee['code'], ':p_by' => mb_substr(mb_strtoupper($empCode), 0, 15)];
        eppItemExec(
            "INSERT INTO BCS_ATTD_REG (EMP_CODE, ATTD_DATE, SHIFT, IN_TIME, OUT_TIME, STATUS, CHG_ON, CHG_BY)
             VALUES (:p_emp, TO_DATE(:p_dt, 'YYYY-MM-DD'), :p_shift, TO_DATE(:p_in, 'YYYY-MM-DD HH24:MI'),
                     TO_DATE(:p_out, 'YYYY-MM-DD HH24:MI'), 'A', SYSDATE, :p_by)",
            $b
        );
    }
    if ($out !== '') {
        $pb = [':p_emp' => $employee['code'], ':p_dt' => $date, ':p_shift' => $shift];
        eppItemExec("BEGIN PROCESS_ATTD_MANUAL(:p_emp, TO_DATE(:p_dt, 'YYYY-MM-DD'), :p_shift); END;", $pb);
    }
    oci_commit($sql___func___con);
    apiResponse(true, "Attendance saved.");
} catch (Throwable $e) {
    oci_rollback($sql___func___con);
    error_log("saveDailyAttendance: " . $e->getMessage());
    apiResponse(false, "Unable to save the attendance. Nothing was changed.", null, 500);
}
