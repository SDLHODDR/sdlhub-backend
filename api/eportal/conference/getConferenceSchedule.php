<?php
/*
 * Conference Room page: the calendar overview (Day / Week / Month).
 * Every active room, and every booking that holds a room in the range the
 * calendar shows, for all employees (so people can see when a room is free).
 *
 * GET ?from=YYYY-MM-DD&to=YYYY-MM-DD   (to is exclusive, as FullCalendar sends it)
 *
 * Bookings shown: A (Confirmed), T (Confirmation Pending), N (Planned).
 * Not shown: R (Rejected), X (Cancelled), D (Deleted): they don't hold the room.
 * The booking reason is not returned: other people's meeting reasons are not
 * everyone's business; the page shows room, time, booked by, division, attendees.
 */

require_once __DIR__ . "/../../config/session.php";
require_once __DIR__ . "/../../config/guest.php";   // guestName(): guest users are not in the employee tables
require_once __DIR__ . "/../../cors.php";
require_once __DIR__ . "/../../config/db.php";

$sql___func___con = db_eportal();

require_once __DIR__ . "/../../config/functions.php";
require_once __DIR__ . "/../../config/utils.php";
require_once __DIR__ . "/../common/masterData.php";

header("Content-Type: application/json");

$stmt = null;

try {

    if ($_SERVER["REQUEST_METHOD"] !== "GET") {
        apiResponse(false, "Invalid request method", null, 405);
    }

    if (!isset($_SESSION["emp_code"])) {
        apiResponse(false, "Unauthorized Access", null, 401);
    }

    $me = (string)$_SESSION["emp_code"];
    session_write_close();

    /* ---------- Range ---------- */

    $from = DateTime::createFromFormat("!Y-m-d", substr(trim($_GET["from"] ?? ""), 0, 10));
    $to   = DateTime::createFromFormat("!Y-m-d", substr(trim($_GET["to"] ?? ""), 0, 10));

    if (!$from || !$to || $to <= $from) {
        apiResponse(false, "Invalid date range.", null, 400);
    }

    // A month view spans 6 weeks; anything much longer is not a calendar request.
    if ($from->diff($to)->days > 62) {
        apiResponse(false, "Date range too long (max 62 days).", null, 400);
    }

    $fromStr = $from->format("Y-m-d");
    $toStr   = $to->format("Y-m-d");

    /* ---------- Rooms ---------- */

    $rooms = multiRec("
        SELECT ID, ROOM_LABEL, " . masterDataLabelSql(MASTER_CONF_ROOM_LOCATION, 'ROOM_LOCATION') . " AS ROOM_LOCATION, ROOM_CAPACITY
        FROM EPT_CONF_ROOMS
        WHERE STATUS = 'A'
        ORDER BY ID
    ");

    /* ---------- Bookings ---------- */

    $sql = "
        SELECT
            C.ID,
            C.ROOM_ID,
            R.ROOM_LABEL,
            TO_CHAR(C.START_TIME, 'YYYY-MM-DD\"T\"HH24:MI') AS START_AT,
            TO_CHAR(C.END_TIME,   'YYYY-MM-DD\"T\"HH24:MI') AS END_AT,
            TO_CHAR(C.START_TIME, 'HH24:MI') AS STARTTIME,
            TO_CHAR(C.END_TIME,   'HH24:MI') AS ENDTIME,
            C.STATUS,
            C.BOOK_BY_EMP,
            C.CHG_BY,
            INITCAP(E.FNAME || ' ' || E.LNAME) AS BOOK_BY_NAME,
            C.NOOF_ATTD,
            HD.DIVSN_DESC
        FROM EPT_CONF_ROOM_TRAN C
        LEFT JOIN EPT_CONF_ROOMS R
            ON R.ID = C.ROOM_ID
        LEFT JOIN EPT_HR_EMPLOYEE_INFO E
            ON E.EMP_CODE = C.BOOK_BY_EMP
        LEFT JOIN EPT_HR_DIVISIONS HD
            ON HD.DIVSN_ID = C.DIVSN_ID
        WHERE C.STATUS IN ('A', 'T', 'N')
          AND C.START_TIME <  TO_DATE(:to_date,   'YYYY-MM-DD')
          AND C.END_TIME   >  TO_DATE(:from_date, 'YYYY-MM-DD')
        ORDER BY C.START_TIME, C.ROOM_ID
    ";

    // The same query without the HR joins: used when EPORTAL cannot read the HR
    // tables (missing grant), so the calendar still shows, with employee codes.
    $sqlNoHr = preg_replace(
        '/\s+LEFT JOIN EPT_HR_EMPLOYEE_INFO E.*?C\.DIVSN_ID/s',
        '',
        str_replace(
            ["INITCAP(E.FNAME || ' ' || E.LNAME) AS BOOK_BY_NAME", "HD.DIVSN_DESC"],
            ["NULL AS BOOK_BY_NAME", "NULL AS DIVSN_DESC"],
            $sql
        )
    );

    $runQuery = function (string $query) use ($sql___func___con, $fromStr, $toStr) {
        $st = @oci_parse($sql___func___con, $query);
        if (!$st) {
            return [null, oci_error($sql___func___con)];
        }
        oci_bind_by_name($st, ":from_date", $fromStr);
        oci_bind_by_name($st, ":to_date", $toStr);
        if (!@oci_execute($st)) {
            $err = oci_error($st);
            oci_free_statement($st);
            return [null, $err];
        }
        return [$st, null];
    };

    [$stmt, $err] = $runQuery($sql);
    if (!$stmt) {
        logOracleError($err, $sql);           // logged, then retried without HR tables
        [$stmt, $err] = $runQuery($sqlNoHr);
        if (!$stmt) {
            throw new Exception($err["message"] ?? "Query failed");
        }
    }

    $bookings = [];
    while ($row = oci_fetch_assoc($stmt)) {
        $bookings[] = [
            "id"         => $row["ID"],
            "roomId"     => $row["ROOM_ID"],
            "room"       => $row["ROOM_LABEL"] ?? "",
            "start"      => $row["START_AT"],
            "end"        => $row["END_AT"],
            "startTime"  => $row["STARTTIME"],
            "endTime"    => $row["ENDTIME"],
            "status"     => $row["STATUS"],
            "bookedBy"   => trim($row["BOOK_BY_NAME"] ?? "") ?: (guestName($row["BOOK_BY_EMP"] ?? "") ?: ($row["BOOK_BY_EMP"] ?? "")),   // guests: config/guest.php
            "empCode"    => $row["BOOK_BY_EMP"] ?? "",
            "attendees"  => (int)($row["NOOF_ATTD"] ?? 0),
            "division"   => $row["DIVSN_DESC"] ?? "",
            // booked by me, or booked by me for someone else (same rule as the "My bookings" list)
            "mine"       => ($row["BOOK_BY_EMP"] ?? "") === $me || ($row["CHG_BY"] ?? "") === $me,
        ];
    }

    apiResponse(true, "Conference schedule fetched successfully.", [
        "rooms" => array_map(fn($r) => [
            "id"       => $r["ID"],
            "label"    => $r["ROOM_LABEL"],
            "location" => $r["ROOM_LOCATION"] ?? "",
            "capacity" => (int)($r["ROOM_CAPACITY"] ?? 0),
        ], $rooms),
        "bookings" => $bookings,
    ]);

} catch (Throwable $e) {

    logOracleError($e);
    apiResponse(false, "Unable to load the conference schedule.", null, 500);

} finally {

    if ($stmt) {
        oci_free_statement($stmt);
    }
}
