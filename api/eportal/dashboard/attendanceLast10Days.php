<?php
ob_start();

require_once __DIR__ . "/../../config/session.php";
require_once __DIR__ . "/../../cors.php";
require_once __DIR__ . "/../../config/db.php";

$sql___func___con = db_eportal();

require_once __DIR__ . "/../../config/functions.php";
require_once __DIR__ . "/../../config/utils.php";
require_once __DIR__ . "/../attendance/attendanceDay.php";

header("Content-Type: application/json");

try {

    /*====================================================
      SESSION
    ====================================================*/

    $empCode = $_SESSION['emp_code'] ?? null;
    // Release the session lock: the dashboard calls run in parallel instead of one after another.
    session_write_close();

    if (!$empCode) {
        apiResponse(false, "Unauthorized Access", null, 401);
    }

    /* Release session lock */
    session_write_close();

    /*====================================================
      CACHE (OPTIONAL)
    ====================================================*/

    $cacheFile = sys_get_temp_dir() . "/att10_" . $empCode . ".json";

    /*====================================================
      BUILD LAST 10 DAYS
    ====================================================*/

    $dates   = [];
    $dateMap = [];

    for ($i = 9; $i >= 0; $i--) {

        $date = date("d-M-Y", strtotime("-{$i} days"));

        $dates[] = $date;

        $dateMap[$date] = [
            "date"        => date("d-M", strtotime($date)),
            "in"          => "--:--",
            "out"         => "--:--",
            "workingHrs"  => "Day Off",
            "onDesk"      => "00:00",
            "offDesk"     => "00:00",
            "terrace"     => "00:00",
            "leaveType"   => "--",
            "remarks"     => ""
        ];
    }

    $dateList = "'" . implode("','", $dates) . "'";


    // On Desk / Off Desk / Terrace come from attdDayRow() below (same as Daily Attendance Info).


    /* =============================
       2. PUNCH DATA
    ============================== */

    $punchRows = multiRec("
        SELECT
            ATTD_DATE,
            TO_CHAR(IN_TIME,'HH24:MI:SS') AS IN_TIME,
            TO_CHAR(OUT_TIME,'HH24:MI:SS') AS OUT_TIME,
            WORK_HOUR
        FROM EPT_BCS_ATTD_REG
        WHERE EMP_CODE = :emp_code
        AND ATTD_DATE IN ($dateList)
    ", [':emp_code' => $empCode]);

    foreach ($punchRows as $row) {

        $key = date('d-M-Y', strtotime($row['ATTD_DATE']));

        if (!isset($dateMap[$key])) {
            continue;
        }

        $dateMap[$key]['in'] = $row['IN_TIME'] ?: '--:--';
        $dateMap[$key]['out'] = $row['OUT_TIME'] ?: '--:--';

        // WORK_HOUR is hours.minutes as a NUMBER (8.45 = 8 h 45 min), so 9 h 10 min
        // comes back as "9.1": pad the minutes to two digits -> "09:10".
        if ($row['WORK_HOUR'] !== null && $row['WORK_HOUR'] !== '') {
            $hm = explode('.', number_format((float)$row['WORK_HOUR'], 2, '.', ''));
            $dateMap[$key]['workingHrs'] = sprintf('%02d:%02d', (int)$hm[0], (int)$hm[1]);
        }
    }
    /* =============================
   3. LEAVE (BULK)
============================= */

$leaveRows = multiRec("
    SELECT
        LVE_CODE,
        NO_DAYS,
        REMARKS,
        LVE_DATE_FR,
        LVE_DATE_TO
    FROM EPT_BCS_EMP_LEAVES
    WHERE EMP_CODE = :emp_code
", [':emp_code' => $empCode]);

foreach ($leaveRows as $leave) {

    $fromDate = strtotime($leave['LVE_DATE_FR']);
    $toDate   = strtotime($leave['LVE_DATE_TO']);

    foreach ($dates as $displayDate) {

        $currentDate = strtotime($displayDate);

        if ($currentDate >= $fromDate && $currentDate <= $toDate) {

            if (isset($dateMap[$displayDate])) {

                $dateMap[$displayDate]['leaveType'] =
                    $leave['LVE_CODE'] .
                    '(' .
                    number_format((float)$leave['NO_DAYS'], 1) .
                    ')';

                $dateMap[$displayDate]['remarks'] =
                    $leave['REMARKS'] ?? '';
            }
        }
    }
}

/* =============================
   4. HOLIDAYS (BULK)
============================= */

$holidayRows = multiRec("
    SELECT
        HOL_DATE,
        DESCR
    FROM EPT_BCS_HOLIDAYS
    WHERE HOL_GRP = (
        SELECT HOL_TBLNO
        FROM EPT_BCS_EMPLOYEE
        WHERE EMP_CODE = :emp_code
    )
    AND HOL_DATE IN ($dateList)
", [':emp_code' => $empCode]);

foreach ($holidayRows as $holiday) {

    $holidayKey = date('d-M-Y', strtotime($holiday['HOL_DATE']));

    if (
        isset($dateMap[$holidayKey]) &&
        $dateMap[$holidayKey]['leaveType'] === '--'
    ) {
        $dateMap[$holidayKey]['leaveType'] = $holiday['DESCR'] ?? 'Holiday';
    }
}

/* =============================
   5. LATE / EARLY / TOUR / EXTRA / STATUS
   Same rules as Daily Attendance Info (attendance/attendanceDay.php), so both
   screens show the same values; the desk times are taken from there too.
============================= */

$shift    = attdShift($empCode);
$todayYmd = (new DateTime('now', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');

foreach ($dates as $displayDate) {
    $day = attdDayRow($empCode, date('Y-m-d', strtotime($displayDate)), $shift, $todayYmd);

    $dateMap[$displayDate]['late']        = $day['late'];
    $dateMap[$displayDate]['early']       = $day['early'];
    $dateMap[$displayDate]['tour']        = $day['tour'];          // T approved / R requested
    $dateMap[$displayDate]['extra']       = $day['extra'];
    $dateMap[$displayDate]['status']      = $day['status'];        // P A L W H U I T
    $dateMap[$displayDate]['description'] = $day['description'];
    $dateMap[$displayDate]['leaveDays']   = $day['leaveDays'];     // 0.5 = half-day leave
    // Hours as on Daily Attendance Info: Out - In ("HH:MM"); register value only if no punches.
    if (!empty($day['workHr']) && $day['workHr'] !== '00:00') {
        $dateMap[$displayDate]['workingHrs'] = $day['workHr'];
    }
    $dateMap[$displayDate]['onDesk']      = $day['onDesk'] ?: '00:00';
    $dateMap[$displayDate]['offDesk']     = $day['offDesk'] ?: '00:00';
    $dateMap[$displayDate]['terrace']     = $day['terrace'] ?: '00:00';
}

/* =============================
   FINAL RESPONSE
============================= */

// $dateMap is built oldest to newest above; show the latest day first.
// Do not ksort it: its keys are "DD-Mon-YYYY" text, so ksort put 01-Dec before 23-Nov.
$response = array_reverse(array_values($dateMap));

/* Cache Response */
$output = json_encode([
    "status" => true,
    "data"   => $response
]);

file_put_contents($cacheFile, $output);

ob_clean();

/* Standard API Response */
apiResponse(true, "Attendance fetched successfully", $response, 200 );

} catch (Throwable $e) {

    ob_clean();
    // The Oracle error goes to the error log (Reports > Application Error Logs),
    // not to the browser.
    logOracleError(
        ["message" => $e->getMessage(), "file" => $e->getFile(), "line" => $e->getLine()],
        "attendanceLast10Days.php"
    );
    apiResponse(false, "Unable to load the attendance.", null, 500);
}