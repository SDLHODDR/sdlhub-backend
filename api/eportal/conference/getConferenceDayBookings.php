<?php
/*
 * Conference Booking Authorization popup: every room's bookings on one day, so the
 * approver sees which rooms are occupied without picking each room in the dropdown.
 *
 * GET ?date=DD-MM-YYYY (or YYYY-MM-DD, DD-MON-YY) &transactionId=<booking being authorized, left out>
 *
 * Bookings that hold a room (same rule as the calendar, getConferenceSchedule.php):
 * A (Confirmed), T (Confirmation Pending), N (Planned).
 */

require_once __DIR__ . "/../../config/session.php";
require_once __DIR__ . "/../../config/guest.php";   // guestName(): guest users are not in the employee tables
require_once __DIR__ . "/../../cors.php";
require_once __DIR__ . "/../../config/db.php";

$sql___func___con = db_eportal();

require_once __DIR__ . "/../../config/functions.php";
require_once __DIR__ . "/../../config/utils.php";
require_once __DIR__ . "/../common/masterData.php";

header("Content-Type: application/json; charset=utf-8");

if (empty($_SESSION['emp_code'])) {
    apiResponse(false, "Unauthorized access", null, 401);
}
session_write_close();

if (!$sql___func___con) {
    apiResponse(false, "Database connection failed.", null, 500);
}

$date = trim((string)($_GET['date'] ?? ''));
if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m)) {
    $date = "{$m[3]}-{$m[2]}-{$m[1]}";
}
// Oracle style as the popup has it: 11-DEC-26 / 11-Dec-2026
$months = ['JAN' => '01', 'FEB' => '02', 'MAR' => '03', 'APR' => '04', 'MAY' => '05', 'JUN' => '06',
           'JUL' => '07', 'AUG' => '08', 'SEP' => '09', 'OCT' => '10', 'NOV' => '11', 'DEC' => '12'];
if (preg_match('/^(\d{1,2})-([A-Za-z]{3})-(\d{2}|\d{4})$/', $date, $m) && isset($months[strtoupper($m[2])])) {
    $year = strlen($m[3]) === 2 ? '20' . $m[3] : $m[3];
    $date = str_pad($m[1], 2, '0', STR_PAD_LEFT) . '-' . $months[strtoupper($m[2])] . '-' . $year;
}
if (!preg_match('/^(\d{2})-(\d{2})-(\d{4})$/', $date, $m) || !checkdate((int)$m[2], (int)$m[1], (int)$m[3])) {
    apiResponse(false, "Invalid date.", null, 400);
}

$transactionId = trim((string)($_GET['transactionId'] ?? ''));
if ($transactionId !== '' && !ctype_digit($transactionId)) {
    apiResponse(false, "Invalid booking.", null, 400);
}

try {
    $rows = multiRec("
        SELECT C.ID,
               C.ROOM_ID,
               R.ROOM_LABEL,
               " . masterDataLabelSql(MASTER_CONF_ROOM_LOCATION, 'R.ROOM_LOCATION') . " AS ROOM_LOCATION,
               TO_CHAR(C.START_TIME, 'HH24:MI') START_TIME,
               TO_CHAR(C.END_TIME, 'HH24:MI') END_TIME,
               C.NOOF_ATTD,
               C.BOOK_BY_EMP,
               (SELECT INITCAP(E.SHORT_NAME) FROM EPT_BCS_EMPLOYEE E
                 WHERE E.EMP_CODE = C.BOOK_BY_EMP AND ROWNUM = 1) BOOK_BY_NAME,
               C.STATUS
          FROM EPT_CONF_ROOM_TRAN C
          LEFT JOIN EPT_CONF_ROOMS R ON R.ID = C.ROOM_ID
         WHERE TRUNC(C.ASON_DATE) = TO_DATE(:booking_date, 'DD-MM-YYYY')
           AND C.STATUS IN ('A', 'T', 'N')
           AND C.ROOM_ID IS NOT NULL
           AND C.ID <> NVL(:tran_id, -1)
         ORDER BY R.ROOM_LABEL, C.START_TIME
    ", [
        ':booking_date' => $date,
        ':tran_id'      => $transactionId === '' ? null : $transactionId,
    ]);

    $bookings = [];
    foreach ($rows ?: [] as $r) {
        $bookings[] = [
            "id"         => $r['ID'],
            "roomId"     => $r['ROOM_ID'],
            "room"       => $r['ROOM_LABEL'] ?? '',
            "location"   => $r['ROOM_LOCATION'] ?? '',
            "start"      => $r['START_TIME'] ?? '',
            "end"        => $r['END_TIME'] ?? '',
            "attendees"  => $r['NOOF_ATTD'] ?? '',
            "bookByEmp"  => $r['BOOK_BY_EMP'] ?? '',
            "bookByName" => ($r['BOOK_BY_NAME'] ?? '') ?: guestName($r['BOOK_BY_EMP'] ?? ''),   // guests: config/guest.php
            "status"     => $r['STATUS'] ?? '',
        ];
    }

    apiResponse(true, "Bookings fetched successfully.", $bookings);
} catch (Throwable $e) {
    logOracleError(["message" => $e->getMessage()], "getConferenceDayBookings.php");
    apiResponse(false, "Unable to load the day's bookings.", null, 500);
}
