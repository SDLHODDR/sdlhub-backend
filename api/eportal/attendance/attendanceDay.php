<?php
/*
 * One day of an employee's attendance, worked out the same way for every screen:
 * Daily Attendance Info (getAttendance.php) and the dashboard "Last 10 Days" widget.
 * Rules as the old ePortal (myspace/attendance_info.php). Needs functions.php (singRec).
 */

if (!function_exists('attdTimeToSeconds')) {

function attdTimeToSeconds($time) {
    if (!$time) return 0;
    list($h, $m) = explode(':', $time);
    return ($h * 3600) + ($m * 60);
}

// HH:MM:SS, as the old ePortal shows In / Out / Late / Early / Extra.
function attdSecondsToHms($seconds) {
    if ($seconds <= 0) return null;
    return sprintf('%02d:%02d:%02d', floor($seconds / 3600), floor(($seconds % 3600) / 60), $seconds % 60);
}

function attdNormalizeKeys($arr) {
    return $arr ? array_change_key_case($arr, CASE_UPPER) : [];
}

/** The employee's shift (START_TIME, END_TIME, FDAY_HRS ...). */
function attdShift($empCode) {
    $emp = singRec("
        SELECT WORK_SHIFT FROM EPT_bcs_employee
        WHERE emp_code = :emp_code AND status='A'
    ", [':emp_code' => $empCode]);

    return singRec("
        SELECT SHFT_LABEL,START_TIME,END_TIME,GRACE_HRS,FDAY_HRS
        FROM EPT_BCS_ATTD_SHIFT
        WHERE SHFT_CODE = :shift_code
    ", [':shift_code' => $emp['WORK_SHIFT'] ?? '']) ?: [];
}

/**
 * The hours the employee must attend that day, as [start, end] timestamps.
 * A half-day leave covers half of the shift, split in its middle (09:00 - 17:00: the first
 * half is 9 to 1, the second 1 to 5), and the other half must be attended.
 * The same goes for the half days the system deducts for a late mark (LVE_TYPE LT, saved as
 * first half): the leave already covers the late arrival, so it is not counted as late again.
 */
function attdDutyHours($dateYmd, array $shift, array $leave, $isHalfDay, $inTime) {
    $start = strtotime($dateYmd . ' ' . $shift['START_TIME']);
    $end   = strtotime($dateYmd . ' ' . $shift['END_TIME']);

    if (!$isHalfDay) return [$start, $end];

    $middle = $start + intdiv($end - $start, 2);
    $from = trim($leave['LEAVE_STARTS']);   // B = beginning of the day, M = middle of the day
    if ($from === '') {
        // Older leaves do not say which half: take it from the time the person came.
        $from = $inTime && $inTime >= $start + intdiv($end - $start, 4) ? 'B' : 'M';
    }
    return $from === 'B' ? [$middle, $end] : [$start, $middle];
}

/**
 * $dateYmd "YYYY-MM-DD", $todayYmd "YYYY-MM-DD" (later days are "Upcoming", not absent).
 * Returns the row; $row['status'] is P / A / L / W / H / U / I (today, in progress) / T (approved tour, worked) and $row['isLate'] tells
 * whether the day counts as a late day. $row['leaveDays'] is the part of the day on leave: 1, 0.5 (half day) or 0.
 */
function attdDayRow($empCode, $dateYmd, array $shift, $todayYmd) {
    $dateDb = date('d-M-Y', strtotime($dateYmd));
    $isLate = false;

    /* ===== Attendance ===== */
    $att = attdNormalizeKeys(singRec("
        SELECT 
            to_char(in_time,'HH24:MI:SS') IN_TIME,
            to_char(out_time,'HH24:MI:SS') OUT_TIME,
            to_char(in_time,'DD-Mon-YYYY HH24:MI:SS') IN_DT,
            to_char(out_time,'DD-Mon-YYYY HH24:MI:SS') OUT_DT,
            WORK_HOUR
        FROM EPT_bcs_attd_reg 
        WHERE attd_date = TO_DATE(:attd_date,'DD-MON-YYYY') 
        AND emp_code=:emp_code
    ", [':emp_code' => $empCode, ':attd_date' => $dateDb]));

    /* ===== Holiday ===== */
    $hol = attdNormalizeKeys(singRec("
        SELECT hol_type, descr 
        FROM EPT_BCS_HOLIDAYS hol 
        JOIN EPT_bcs_employee emp ON hol.hol_grp=emp.hol_tblno
        WHERE emp.emp_code=:emp_code 
        AND hol.hol_date = TO_DATE(:attd_date,'DD-MON-YYYY')
        AND hol.status='A'
        AND NVL(TRIM(hol.hol_type), 'H') <> 'O'   -- optional holidays (O) are working days unless taken as leave
    ", [':emp_code' => $empCode, ':attd_date' => $dateDb]));

    /* ===== Leave ===== */
    $leave = singRec("
        SELECT status, lve_code, no_days, leave_starts,
               TRUNC(lve_date_to) - TRUNC(lve_date_fr) + 1 AS date_days
        FROM EPT_bcs_emp_leaves 
        WHERE emp_code=:emp_code
        AND TO_DATE(:attd_date,'DD-MON-YYYY') 
            BETWEEN TRUNC(lve_date_fr) AND TRUNC(lve_date_to)
    ", [':emp_code' => $empCode, ':attd_date' => $dateDb]);
    $leave = attdNormalizeKeys($leave ?: []);
    // A half-day leave is one date with NO_DAYS 0.5.
    $isHalfDay = ($leave['STATUS'] ?? '') === 'A'
        && (int)$leave['DATE_DAYS'] === 1 && (float)$leave['NO_DAYS'] === 0.5;

    /* ===== Tour ===== */
   $tourReg = singRec("
        SELECT id, status 
        FROM EPT_BCS_ATTD_REGULARIZE_TOUR 
        WHERE emp_code=:emp_code 
        AND TO_DATE(:attd_date,'DD-MON-YYYY') 
            BETWEEN TRUNC(from_date) AND TRUNC(to_date)
    ", [':emp_code' => $empCode, ':attd_date' => $dateDb]);

    $tourReg = attdNormalizeKeys($tourReg ?: []);

    /* ===== Regularization (approved), e.g. a missed punch ===== */
    $regl = attdNormalizeKeys(singRec("
        SELECT id, TRIM(reg_type) AS reg_type
        FROM EPT_BCS_ATTD_REGULARIZE
        WHERE emp_code=:emp_code
        AND TRUNC(attd_date) = TO_DATE(:attd_date,'DD-MON-YYYY')
        AND status='A'
        AND ROWNUM = 1
    ", [':emp_code' => $empCode, ':attd_date' => $dateDb]) ?: []);

    /* ===== Work Hr (always reliable from IN/OUT) ===== */
    $workHr = '00:00';

    if (!empty($att['IN_DT']) && !empty($att['OUT_DT'])) {

        $in  = DateTime::createFromFormat('d-M-Y H:i:s', $att['IN_DT']);
        $out = DateTime::createFromFormat('d-M-Y H:i:s', $att['OUT_DT']);

        if ($in && $out) {
            $diff = $in->diff($out);

            $hours = $diff->h + ($diff->days * 24);
            $minutes = $diff->i;

            $workHr = str_pad($hours, 2, '0', STR_PAD_LEFT) . ':' .
                    str_pad($minutes, 2, '0', STR_PAD_LEFT);
        }
    }

    /* ===== Duty hours: the shift, or its other half on a half-day leave ===== */
    $dutyStart = $dutyEnd = null;
    if (!empty($shift['START_TIME']) && !empty($shift['END_TIME'])) {
        $punchIn = !empty($att['IN_TIME']) ? strtotime($dateYmd . ' ' . $att['IN_TIME']) : null;
        [$dutyStart, $dutyEnd] = attdDutyHours($dateYmd, $shift, $leave, $isHalfDay, $punchIn);
    }

    /* ===== Late ===== */
    // Late only once the shift's grace (GRACE_HRS, e.g. 00:30) is used up: for a 09:00
    // shift, 09:29:59 is on time and 09:30:00 is late. The time shown is counted from the
    // start of the duty hours. (The old ePortal meant to allow the grace too, but its check never worked.)
    $late = null;
    if (!empty($att['IN_TIME']) && $dutyStart) {

        $inTime     = strtotime($dateYmd . ' ' . $att['IN_TIME']);   // to the second

        $graceSec   = attdTimeToSeconds($shift['GRACE_HRS'] ?? '');

        if ($inTime > $dutyStart && $inTime >= $dutyStart + $graceSec) {
            $late = attdSecondsToHms($inTime - $dutyStart);
            $isLate = true;
        }
    }

    /* ===== Early ===== */
    $early = null;
    if (!empty($att['OUT_TIME']) && $dutyEnd) {

        $outTime = strtotime($dateYmd . ' ' . $att['OUT_TIME']);

        if ($outTime < $dutyEnd) {
            $early = attdSecondsToHms($dutyEnd - $outTime);
        }
    }

    /* ===== Extra ===== */
    $extra = null;
    $workSec = attdTimeToSeconds($workHr);
    $fullSec = attdTimeToSeconds($shift['FDAY_HRS']);

    if ($workSec > $fullSec) {
        $extra = attdSecondsToHms($workSec - $fullSec);
    }

    /* ===== Status ===== */
    $status = 'A';
    $desc   = 'Absent';

    if (!empty($hol['HOL_TYPE'])) {
        // The table holds weekly offs too: type W (SATURDAY / SUNDAY), holidays are H (optional ones, O, are left out above).
        $status = trim($hol['HOL_TYPE']) === 'W' ? 'W' : 'H';
        $desc = $hol['DESCR'];
    }
    elseif (!empty($leave['STATUS']) && $leave['STATUS'] == 'A') {
        $status = 'L';
        $desc = $leave['LVE_CODE'];
    }
    elseif (date('D', strtotime($dateYmd)) == 'Sun') {
        $status = 'W';
        $desc = 'Sunday';
    }
    elseif (!empty($att['IN_TIME'])) {
        $status = 'P';
        $desc = 'Present';
    }
    elseif ($dateYmd > $todayYmd) {
        $status = 'U';
        $desc = 'Upcoming';
    }
    elseif ($dateYmd === $todayYmd) {
        // Today's punches reach the register only after the day is processed:
        // the day is still going on, not "Absent" (not counted in the summary).
        $status = 'I';
        $desc = 'In progress';
    }

    // A day on an approved tour is a tour day, T, worked - weekly offs and holidays too, as the EPP attendance
    // page (not a leave day). An approved regularization makes a working day without punches present.
    $onDuty = in_array($status, ['A', 'I', 'P'], true);
    if (($onDuty || $status === 'W' || $status === 'H') && ((!empty($tourReg['ID']) && ($tourReg['STATUS'] ?? '') == 'A') || ($regl['REG_TYPE'] ?? '') === 'T')) {
        $status = 'T';
        $desc = 'Tour Regularized';
    } elseif ($onDuty && $status !== 'P' && !empty($regl['ID'])) {
        $status = 'P';
        $desc = 'Regularized';
    }

    $leaveDays = $status === 'L' ? ($isHalfDay ? 0.5 : 1) : 0;

    /* ===== Leave / Week Off / Holiday column ===== */
    $leaveWoHol = '';
    if ($status === 'L')      $leaveWoHol = $leave['LVE_CODE'] ?? 'L';
    elseif ($status === 'W')  $leaveWoHol = 'W';
    elseif ($status === 'H')  $leaveWoHol = $hol['HOL_TYPE'] ?? 'H';

    /* ===== Tour ===== */
    $tour = '';
    if (!empty($tourReg['ID'])) {
        $tour = ($tourReg['STATUS'] == 'A') ? 'T' : 'R';
    }

    /* ===== Desk ===== */
    $onDesk = attdNormalizeKeys(singRec("
        SELECT to_char(to_date(sum(time_diff_sec),'sssss'),'hh24:mi') tm 
        FROM EPT_bcs_attd_daily 
        WHERE machine_no in (5,6,11) 
        AND ason_date = TO_DATE(:attd_date,'DD-MON-YYYY')
        AND emp_code=:emp_code
    ", [':emp_code' => $empCode, ':attd_date' => $dateDb]));

    /* Off Desk / Terrace: from the punches (seconds), see getTerraceOffDeskSeconds(). */
    $trcOff = getTerraceOffDeskSeconds($empCode, $dateDb, 'DD-MON-YYYY');

    return [
        "in" => $att['IN_TIME'] ?? '-',
        "out" => $att['OUT_TIME'] ?? '-',
        "late" => $late,
        "early" => $early,
        "status" => $status,
        "leaveWoHol" => $leaveWoHol,
        "leaveDays" => $leaveDays,
        "tour" => $tour,
        "workHr" => $workHr,
        "onDesk" => $onDesk['TM'] ?? '00:00',
        "offDesk" => secondsToHhMm($trcOff['offDesk']),
        "terrace" => secondsToHhMm($trcOff['terrace']),
        "extra" => $extra,
        "description" => $desc,
        "isLate" => $isLate,
    ];
}

}
