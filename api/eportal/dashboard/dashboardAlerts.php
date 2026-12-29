<?php

require_once __DIR__ . "/../../config/session.php";
require_once __DIR__ . "/../../cors.php";
require_once __DIR__ . "/../../config/db.php";

$sql___func___con = db_eportal();

require_once __DIR__ . "/../../config/functions.php";
require_once __DIR__ . "/../../config/utils.php";
require_once __DIR__ . "/../itreturn/itrCommon.php"; // itrEditWindowError()

header("Content-Type: application/json");

/* The month end reminder shows from this day of the month to its last day. */
const MONTH_END_REMINDER_DAY = 25;

try {

    /*
    |--------------------------------------------------------------------------
    | METHOD CHECK
    |--------------------------------------------------------------------------
    */

    if ($_SERVER["REQUEST_METHOD"] !== "GET") {
        apiResponse(false, "Invalid request method.", null, 405);
    }

    /*
    |--------------------------------------------------------------------------
    | SESSION CHECK
    |--------------------------------------------------------------------------
    */

    if (!isset($_SESSION["emp_code"])) {
        apiResponse(false, "Unauthorized Access.", null, 401);
    }

    $empCode = trim($_SESSION["emp_code"]);
    // Release the session lock: the dashboard calls run in parallel instead of one after another.
    session_write_close();

    /*
    |--------------------------------------------------------------------------
    | VERIFY EMPLOYEE
    |--------------------------------------------------------------------------
    */

    $employee = singRec("
        SELECT ID
        FROM EPT_BCS_EMPLOYEE
        WHERE EMP_CODE = :emp_code
    ", [':emp_code' => (string)$empCode]);

    $empId = $employee["ID"] ?? null;

    if (!$empId) {
        // Not in the payroll employee master (EPT_BCS_EMPLOYEE), e.g. not yet created in EPP:
        // show the widget empty instead of an error popup on every dashboard load.
        apiResponse(true, "No payroll record for this employee.", ["alerts" => [], "meetings" => []]);
    }

    /*
    |--------------------------------------------------------------------------
    | IT DECLARATION CHECK
    |--------------------------------------------------------------------------
    | Reminded only while it can still be filled in: inside the dates of EPT_SYS_PARAM
    | IT_RETURN_EDIT_DATES, the same window as the IT Return page. The financial year is the
    | accounting period's code ("26-27"), as saveRegime.php stores it.
    */

    $remindDeclaration = false;

    if (itrEditWindowError() === "") {
        $period = singRec("
            SELECT CODE
            FROM EPT_BCS_ACCT_PERIOD
            WHERE SYSDATE BETWEEN FR_DATE AND TO_DATE
        ");
        $fy = trim((string)($period["CODE"] ?? ""));

        if ($fy !== "") {
            $declared = singRec("
                SELECT EMP_ID
                FROM EPT_BCS_ITAX_EMP_REGIME
                WHERE EMP_ID = :emp_id
                AND FY = :fy
            ", [':emp_id' => (string)$empId, ':fy' => $fy]);

            $remindDeclaration = empty($declared);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | ALERTS
    |--------------------------------------------------------------------------
    */

    $alerts = [];

    if ($remindDeclaration) {

        $alerts[] = [
            "type" => "danger",
            "message" => "You have not completed IT Declaration for current financial year.",
            "actionText" => "Click here to proceed",
            "actionUrl" => "/eportal/it-return"
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | TODAY'S MEETINGS (info)
    |--------------------------------------------------------------------------
    | Conference bookings made by or for the employee, today and not over yet:
    | confirmed (A) and those still waiting for a conference admin (T). Lower-case
    | keys for MeetingsWidget.jsx. Times from the database clock (IST; PHP runs UTC).
    | The alert names the next confirmed one that starts within the hour.
    */

    $meetings = [];
    foreach (multiRec("
        SELECT
            c.ID,
            r.ROOM_LABEL,
            TO_CHAR(c.START_TIME, 'HH24:MI') AS START_TIME,
            TO_CHAR(c.END_TIME, 'HH24:MI') AS END_TIME,
            c.STATUS,
            ROUND((c.START_TIME - SYSDATE) * 1440) AS STARTS_IN
        FROM EPT_CONF_ROOM_TRAN c
        LEFT JOIN EPT_CONF_ROOMS r
            ON r.ID = c.ROOM_ID
        WHERE
            (c.CHG_BY = :emp_code OR c.BOOK_BY_EMP = :emp_code2)
        AND c.STATUS IN ('A', 'T')
        AND c.START_TIME >= TRUNC(SYSDATE)
        AND c.START_TIME < TRUNC(SYSDATE) + 1
        AND c.END_TIME > SYSDATE
        ORDER BY c.START_TIME
    ", [':emp_code' => (string)$empCode, ':emp_code2' => (string)$empCode]) ?: [] as $m) {
        $meetings[] = [
            "id"         => $m["ID"],
            "room_label" => $m["STATUS"] === 'A' ? (string)$m["ROOM_LABEL"] : "Room not confirmed yet",
            "start_time" => $m["START_TIME"],
            "end_time"   => $m["END_TIME"],
            "confirmed"  => $m["STATUS"] === 'A',
            "starts_in"  => (int)$m["STARTS_IN"],
        ];
    }

    $soon = array_values(array_filter($meetings,
        fn($m) => $m["confirmed"] && $m["starts_in"] >= 0 && $m["starts_in"] <= 60));

    if ($soon) {
        $first = $soon[0];
        $when = $first["starts_in"] <= 1 ? "now" : "in " . $first["starts_in"] . " min";
        $message = "Your meeting in " . $first["room_label"] . " starts at " . $first["start_time"] . " (" . $when . ").";
        if (count($soon) > 1) {
            $message .= " " . (count($soon) - 1) . " more in the next hour.";
        }
        $alerts[] = [
            "type" => "info",
            "message" => $message,
            "actionText" => "View Schedule",
            "actionUrl" => "/eportal/conference-room"
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | MONTH END REMINDER (warning)
    |--------------------------------------------------------------------------
    | From the 25th (database date, IST) to the month end: check that this month's
    | leave and outdoor duty requests are applied and approved. Requests of this
    | month still saved (N) or waiting for approval (T) are counted in the message.
    */

    $today = singRec("SELECT TO_NUMBER(TO_CHAR(SYSDATE, 'DD')) AS DD FROM DUAL");

    if ((int)($today["DD"] ?? 0) >= MONTH_END_REMINDER_DAY) {

        $pending = singRec("
            SELECT
                (SELECT COUNT(*) FROM EPT_BCS_EMP_LEAVES_TEMP
                  WHERE EMP_CODE = :emp_code AND STATUS IN ('N', 'T')
                    AND LVE_DATE_FR < ADD_MONTHS(TRUNC(SYSDATE, 'MM'), 1)
                    AND LVE_DATE_TO >= TRUNC(SYSDATE, 'MM')) AS LEAVES,
                (SELECT COUNT(*) FROM EPT_EMPLOYEE_GPASS
                  WHERE EMP_CODE = :emp_code2 AND STATUS IN ('N', 'T')
                    AND GPASS_DATE >= TRUNC(SYSDATE, 'MM')
                    AND GPASS_DATE < ADD_MONTHS(TRUNC(SYSDATE, 'MM'), 1)) AS ODS
            FROM DUAL
        ", [':emp_code' => (string)$empCode, ':emp_code2' => (string)$empCode]);

        $leaves = (int)($pending["LEAVES"] ?? 0);
        $ods = (int)($pending["ODS"] ?? 0);

        $parts = [];
        if ($leaves > 0) $parts[] = $leaves . " leave request" . ($leaves > 1 ? "s" : "");
        if ($ods > 0) $parts[] = $ods . " outdoor duty request" . ($ods > 1 ? "s" : "");

        // Nothing pending: a plain information note, not a warning.
        $alerts[] = [
            "type" => $parts ? "warning" : "info",
            "message" => $parts
                ? "Month end: you have " . implode(" and ", $parts) . " of this month not sent or not yet approved. Kindly check their status to ensure approval."
                : "Kind attention: please apply any pending leave or outdoor duty for this month before month end.",
            "actionText" => $leaves > 0 || !$ods ? "My Leaves" : "My Outdoor Duty",
            "actionUrl" => $leaves > 0 || !$ods ? "/eportal/leave" : "/eportal/gatepass"
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | SUCCESS RESPONSE
    |--------------------------------------------------------------------------
    */

    apiResponse(
        true,
        "Dashboard alerts fetched successfully.",
        [
            "alerts" => $alerts,
            "meetings" => $meetings
        ]
    );

} catch (Throwable $e) {

    /*
    |--------------------------------------------------------------------------
    | LOG ERROR
    |--------------------------------------------------------------------------
    */

    logOracleError($e);

    apiResponse(false, "Unable to fetch dashboard alerts.", null, 500);

} finally {

    /*
    |--------------------------------------------------------------------------
    | CLOSE CONNECTION
    |--------------------------------------------------------------------------
    */

    if ($sql___func___con) {
        oci_close($sql___func___con);
    }

}