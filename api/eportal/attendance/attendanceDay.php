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
 * $dateYmd "YYYY-MM-DD", $todayYmd "YYYY-MM-DD" (later days are "Upcoming", not absent).
 * Returns the row; $row['status'] is P / A / L / W / H / U / I (today, in progress) and $row['isLate'] tells
 * whether the day counts as a late day.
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
    ", [':emp_code' => $empCode, ':attd_date' => $dateDb]));

    /* ===== Leave ===== */
    $leave = singRec("
        SELECT status, lve_code 
        FROM EPT_bcs_emp_leaves 
        WHERE emp_code=:emp_code
        AND TO_DATE(:attd_date,'DD-MON-YYYY') 
            BETWEEN TRUNC(lve_date_fr) AND TRUNC(lve_date_to)
    ", [':emp_code' => $empCode, ':attd_date' => $dateDb]);
    $leave = attdNormalizeKeys($leave ?: []);

    /* ===== Tour ===== */
   $tourReg = singRec("
        SELECT id, status 
        FROM EPT_BCS_ATTD_REGULARIZE_TOUR 
        WHERE emp_code=:emp_code 
        AND TO_DATE(:attd_date,'DD-MON-YYYY') 
            BETWEEN TRUNC(from_date) AND TRUNC(to_date)
    ", [':emp_code' => $empCode, ':attd_date' => $dateDb]);

    $tourReg = attdNormalizeKeys($tourReg ?: []);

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

    /* ===== Late ===== */
    // As the old ePortal (myspace/attendance_info.php) shows it: any punch-in after
    // the shift start is late, by (in time - shift start), and counts as a late day.
    // The old page meant to allow GRACE_HRS, but it compares "HHMM" with "HHMMSS"
    // ("0930" < "091238"), so in practice the grace never applies. Matched here;
    // only a punch before the shift start is not late.
    $late = null;
    if (!empty($att['IN_TIME']) && !empty($shift['START_TIME'])) {

        $shiftStart = strtotime($dateYmd . ' ' . $shift['START_TIME']);
        $inTime     = strtotime($dateYmd . ' ' . $att['IN_TIME']);   // to the second

        if ($inTime > $shiftStart) {
            $late = attdSecondsToHms($inTime - $shiftStart);
            $isLate = true;
        }
    }

    /* ===== Early ===== */
    $early = null;
    if (!empty($att['OUT_TIME'])) {

        $outTime = strtotime($dateYmd . ' ' . $att['OUT_TIME']);
        $shiftEnd = strtotime($dateYmd . ' ' . $shift['END_TIME']);

        if ($outTime < $shiftEnd) {
            $early = attdSecondsToHms($shiftEnd - $outTime);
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
        $status = 'H';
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

    $offDesk = attdNormalizeKeys(singRec("
        SELECT to_char(to_date(sum(time_diff_sec),'sssss'),'hh24:mi') tm 
        FROM EPT_bcs_attd_daily 
        WHERE machine_no in (4,7,8,12) 
        AND ason_date = TO_DATE(:attd_date,'DD-MON-YYYY')
        AND emp_code=:emp_code
    ", [':emp_code' => $empCode, ':attd_date' => $dateDb]));

    $terrace = attdNormalizeKeys(singRec("
        SELECT to_char(to_date(sum(time_diff_sec),'sssss'),'hh24:mi') tm 
        FROM EPT_bcs_attd_daily 
        WHERE machine_no in (13) 
        AND ason_date = TO_DATE(:attd_date,'DD-MON-YYYY')
        AND emp_code=:emp_code
    ", [':emp_code' => $empCode, ':attd_date' => $dateDb]));

    return [
        "in" => $att['IN_TIME'] ?? '-',
        "out" => $att['OUT_TIME'] ?? '-',
        "late" => $late,
        "early" => $early,
        "status" => $status,
        "leaveWoHol" => $leaveWoHol,
        "tour" => $tour,
        "workHr" => $workHr,
        "onDesk" => $onDesk['TM'] ?? '00:00',
        "offDesk" => $offDesk['TM'] ?? '00:00',
        "terrace" => $terrace['TM'] ?? '00:00',
        "extra" => $extra,
        "description" => $desc,
        "isLate" => $isLate,
    ];
}

}
