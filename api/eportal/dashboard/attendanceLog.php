<?php

require_once __DIR__ . "/../../config/session.php";
require_once __DIR__ . "/../../cors.php";
require_once __DIR__ . "/../../config/db.php";

$sql___func___con = db_eportal();

require_once __DIR__ . "/../../config/functions.php";
require_once __DIR__ . "/../../config/utils.php";

header("Content-Type: application/json");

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
    apiResponse(false, "Unauthorized Access", null, 401);
}

$empCode = $_SESSION["emp_code"] ?? "";

/*
|--------------------------------------------------------------------------
| RELEASE SESSION LOCK
|--------------------------------------------------------------------------
*/

session_write_close();

try {

    /*
    |--------------------------------------------------------------------------
    | DATE
    |--------------------------------------------------------------------------
    */

    $date = trim($_GET["date"] ?? "");

    // Outdoor Duty review popup: the punches of the employee of that request on the duty
    // date, for those who may see the request. Otherwise always the user's own punches.
    $outdoorDutyId = trim((string)($_GET["od_id"] ?? ""));
    if ($outdoorDutyId !== "") {
        require_once __DIR__ . "/../gatepass/gp_access.php";
        $outdoorDuty = gpViewableRequest($outdoorDutyId, (string)$empCode);
        if (!$outdoorDuty) {
            apiResponse(false, "Outdoor duty request not found.", null, 404);
        }
        $empCode = $outdoorDuty["EMP_CODE"];
        $date = $outdoorDuty["DUTY_DATE"];
    }
    if ($date === "") {
        $date = date("d-M-Y"); // today when no date is sent (dashboard first load)
    }
    // en-GB short months give "Sept"; PHP's d-M-Y expects "Sep"
    $date = strtoupper(str_ireplace("-Sept-", "-Sep-", $date));

    $dateObj = DateTime::createFromFormat("d-M-Y", $date);

    if (!$dateObj || strtoupper($dateObj->format("d-M-Y")) !== strtoupper($date)) {
        apiResponse(false, "Invalid date.", null, 400);
    }

    /*
    |--------------------------------------------------------------------------
    | GET EMPLOYEE
    |--------------------------------------------------------------------------
    */

    $employee = singRec("
        SELECT
            ID,
            WORK_SITE
        FROM EPT_BCS_EMPLOYEE
        WHERE EMP_CODE = :emp_c
    ", [':emp_c' => (string)$empCode]);

    if (empty($employee)) {
        // Not in the payroll employee master (EPT_BCS_EMPLOYEE), e.g. not yet created in EPP:
        // show the widget empty instead of an error popup on every dashboard load.
        apiResponse(true, "No payroll record for this employee.", [
            "date" => $date,
            "records" => [],
            "summary" => ["byLocation" => [], "totalOfficeTime" => "00h 00m"]
        ]);
    }

    $empId = $employee["ID"];
    $worksite = $employee["WORK_SITE"] ?? "";

    /*
    |--------------------------------------------------------------------------
    | BUILD QUERY
    |--------------------------------------------------------------------------
    */

    if ($worksite === "SDLPN") {

        $sql = "
            SELECT
                TO_CHAR(PUNCHDATETIME,'HH24:MI:SS') AS TIME,
                CASE
                    WHEN MACHINENO BETWEEN 21 AND 25 THEN 'Panvel'
                    ELSE 'Office'
                END AS LOCATION
            FROM EPT_BCS_MACHINE_ATTN_DATA
            WHERE CARDNO LIKE '%' || :emp_code || '%'
            AND TRUNC(PUNCHDATETIME)=TO_DATE(:log_date,'DD-MON-YYYY')
            ORDER BY PUNCHDATETIME
        ";

    } else {

        $sql = "
            SELECT
                TO_CHAR(A.EVENTDATETIME,'HH24:MI:SS') AS TIME,
                NVL(M.MACHINE_NAME,'Office') AS LOCATION,
                A.MASTERCONTROLLERID AS MACHINE_NO
            FROM EPT_BCS_MATRIX_ATTD A
            LEFT JOIN EPT_MACHINE_MASTER M
                ON A.MASTERCONTROLLERID=M.ID
            WHERE A.USERID=:emp_code
            AND TRUNC(A.EVENTDATETIME)=TO_DATE(:log_date,'DD-MON-YYYY')
            ORDER BY A.EVENTDATETIME
        ";
    }

    $rows = multiRec($sql, [':emp_code' => (string)$empCode, ':log_date' => (string)$date]);

    /*
    |--------------------------------------------------------------------------
    | HELPER
    |--------------------------------------------------------------------------
    */

    function formatDuration($seconds)
    {
        $hours = floor($seconds / 3600);
        $minutes = floor(($seconds % 3600) / 60);

        return sprintf("%02dh %02dm", $hours, $minutes);
    }

    /**
     * The place the time between two punches was spent in, or null when it was spent away
     * from all of them (that time is Off Desk). It belongs to the punch that ends it, as in
     * the On Desk / Terrace figures:
     *   ... -> "Terrace Out"                  Terrace
     *   "Terrace Out" -> "5th Floor In"       null (it used to be added to Terrace)
     * A machine without In / Out in its name (Panvel, Office, Recp) ends the time of the
     * place the employee was in before.
     */
    function punchPlace($previousLocation, $currentLocation)
    {
        $suffix = '/\s(In|Out)$/i';

        if (preg_match($suffix, $currentLocation, $m)) {
            return strcasecmp($m[1], 'Out') === 0 ? preg_replace($suffix, '', $currentLocation) : null;
        }

        return preg_match('/\sOut$/i', $previousLocation) ? null : preg_replace($suffix, '', $previousLocation);
    }

        /*
    |--------------------------------------------------------------------------
    | PROCESS ATTENDANCE
    |--------------------------------------------------------------------------
    */

    $records = [];
    $locationSummary = [];

    /*
     * On Desk (Off Desk / Terrace: getTerraceOffDeskSeconds(), see below):
     * same rule as the old ePortal and the
     * "Last 10 days" widget (EPT_BCS_ATTD_DAILY). The time between two punches
     * belongs to the machine of the punch that ends it:
     *   5, 6, 11  (5th / 6th Floor Main Out, Tr Room-02 Out) -> On Desk
     *   4, 7, 8, 12 (5th / 6th Floor Main In, Tr Room-01 In, Terrace In) -> Off Desk
     *   13 (Terrace Out) -> Terrace
     * By machine number, not name, so renaming a machine does not change it.
     * Not worked out for Panvel (no desk machines there).
     */
    $DESK_ON  = [5, 6, 11];
    $DESK_OFF = [4, 7, 8, 12];
    $DESK_TER = [13];
    $TERRACE_MACHINES = [12, 13];  // Terrace In / Out
    $terraceName = null;           // as the machine master calls it, when punched there today
    $deskSec  = ['on' => 0, 'off' => 0, 'terrace' => 0];

    $previousTime = null;
    $previousLocation = null;

    $firstIn = null;
    $lastOut = null;

    foreach ($rows as $index => $row) {

        $currentTime = strtotime($row["TIME"]);
        $currentLocation = trim($row["LOCATION"]);

        if (in_array((int)($row["MACHINE_NO"] ?? 0), $TERRACE_MACHINES, true)) {
            $terraceName = preg_replace('/\s(In|Out)$/i', '', $currentLocation);
        }

        /*
        |--------------------------------------------------------------------------
        | FIRST IN
        |--------------------------------------------------------------------------
        */

        if ($index === 0) {
            $firstIn = $currentTime;
        }

        /*
        |--------------------------------------------------------------------------
        | LOCATION DURATION
        |--------------------------------------------------------------------------
        */

        if ($previousTime !== null) {

            $seconds = $currentTime - $previousTime;
            if ($seconds < 0) {
                $seconds = 0;
            }

            $place = punchPlace($previousLocation, $currentLocation);
            if ($place !== null) {
                $locationSummary[$place] = ($locationSummary[$place] ?? 0) + $seconds;
            }

            $machineNo = (int)($row["MACHINE_NO"] ?? 0);
            if (in_array($machineNo, $DESK_ON, true)) {
                $deskSec['on'] += $seconds;
            } elseif (in_array($machineNo, $DESK_OFF, true)) {
                $deskSec['off'] += $seconds;
            } elseif (in_array($machineNo, $DESK_TER, true)) {
                $deskSec['terrace'] += $seconds;
            }
        }

        /*
        |--------------------------------------------------------------------------
        | TIMELINE RECORD
        |--------------------------------------------------------------------------
        */

        $records[] = [
            "type" => ($index % 2 === 0) ? "IN" : "OUT",
            "time" => $row["TIME"],
            "location" => $currentLocation
        ];

        $previousTime = $currentTime;
        $previousLocation = $currentLocation;

        /*
        |--------------------------------------------------------------------------
        | LAST OUT
        |--------------------------------------------------------------------------
        */

        if ($index === (count($rows) - 1)) {
            $lastOut = $currentTime;
        }
    }

    /*
     * Off Desk / Terrace: the same figures as Daily Attendance Info and Last 10 Days
     * (getTerraceOffDeskSeconds()); On Desk is worked out from the punches above.
     */
    $deskSummary = null;
    if ($worksite !== "SDLPN") {
        $trcOff = getTerraceOffDeskSeconds($empCode, $date, 'DD-MON-YYYY');
        $deskSummary = [
            "onDesk"  => formatDuration($deskSec['on']),
            "offDesk" => formatDuration($trcOff['offDesk']),
            "terrace" => formatDuration($trcOff['terrace']),
        ];

        // The Terrace line too: the processed punches allow for a missed one, these don't.
        if ($terraceName !== null && $trcOff['terrace'] > 0) {
            $locationSummary[$terraceName] = $trcOff['terrace'];
        }
    }

    /*
    |--------------------------------------------------------------------------
    | LOCATION SUMMARY
    |--------------------------------------------------------------------------
    */

    $locationData = [];

    foreach ($locationSummary as $location => $seconds) {

        $locationData[] = [
            "location"  => $location,
            "seconds"   => $seconds,
            "formatted" => formatDuration($seconds)
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | TOTAL OFFICE TIME
    |--------------------------------------------------------------------------
    */

    if ($firstIn !== null && $lastOut !== null && $lastOut >= $firstIn) {
        $totalOfficeTime = formatDuration($lastOut - $firstIn);
    } else {
        $totalOfficeTime = "00h 00m";
    }

        /*
    |--------------------------------------------------------------------------
    | RESPONSE
    |--------------------------------------------------------------------------
    */

    apiResponse(
        true,
        "Attendance timeline fetched successfully.",
        [
            "date" => $date,
            "records" => $records,
            "summary" => [
                "byLocation" => $locationData,
                "totalOfficeTime" => $totalOfficeTime,
                "desk" => $deskSummary,
            ]
        ]
    );

} catch (Throwable $e) {

    /*
    |--------------------------------------------------------------------------
    | LOG ERROR
    |--------------------------------------------------------------------------
    */

    logOracleError($e);

    apiResponse(false,  "Unable to fetch attendance timeline.", null, 500);

} finally {

    /*
    |--------------------------------------------------------------------------
    | CLOSE DATABASE CONNECTION
    |--------------------------------------------------------------------------
    */

    if ($sql___func___con) {
        oci_close($sql___func___con);
    }
}