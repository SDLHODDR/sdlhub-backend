<?php

require_once __DIR__ . "/../../config/session.php";
require_once __DIR__ . "/../../cors.php";
require_once __DIR__ . "/../../config/db.php";

$sql___func___con = db_eportal();

require_once __DIR__ . "/../../config/functions.php";
require_once __DIR__ . "/../../config/utils.php";

header("Content-Type: application/json");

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

    if (empty($employee["ID"])) {
        // Not in the payroll employee master (EPT_BCS_EMPLOYEE), e.g. not yet created in EPP:
        // show the widget empty instead of an error popup on every dashboard load.
        apiResponse(true, "No payroll record for this employee.", [
            "summary" => [
                ["category" => "Work", "value" => 0],
                ["category" => "Week Off", "value" => 0],
                ["category" => "Holidays", "value" => 0],
                ["category" => "Leave", "value" => 0]
            ],
            "duration" => date("M-Y", strtotime("first day of january this year")) . " To " . date("M-Y"),
            "avgWorkHrs" => 0
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | RELEASE SESSION LOCK
    |--------------------------------------------------------------------------
    */

    session_write_close();

    /*
    |--------------------------------------------------------------------------
    | PERIOD RANGE
    |--------------------------------------------------------------------------
    */

    // January of this year up to this month: the range the card's header shows.
    // (Was hard-coded to 202501-202506, so the card summed last year's months.)
    $fromPrd = date('Y') . "01";
    $toPrd   = date('Ym');

    /*
    |--------------------------------------------------------------------------
    | SUMMARY QUERY
    |--------------------------------------------------------------------------
    */

    $sql = "
        SELECT
            NVL(SUM(a.WORK_DAYS),0) AS WORK_DAYS,
            NVL(SUM(a.WOFF_DAYS),0) AS WEEKOFF_DAYS,
            NVL(SUM(a.HOLI_DAYS),0) AS HOLIDAY_DAYS,
            NVL(SUM(a.LVES_TAKEN),0) AS LEAVE_DAYS,
            NVL(SUM(
                TO_NUMBER(
                    TO_CHAR(
                        LAST_DAY(TO_DATE(a.PRD_CODE,'YYYYMM')),
                        'DD'
                    )
                ) - a.PAID_DAYS
            ),0) AS LWP_DAYS
        FROM EPT_BCS_ATTENDANCE_MON a
        JOIN EPT_BCS_EMPLOYEE b
            ON a.EMP_CODE = b.EMP_CODE
        JOIN EPT_BCS_PERIOD c
            ON c.CODE = a.PRD_CODE
        WHERE a.EMP_CODE = :emp_code
        AND a.PRD_CODE BETWEEN :from_prd AND :to_prd
        AND b.DATE_JOIN <= c.TO_DATE
    ";

    $row = singRec($sql, [':emp_code' => (string)$empCode, ':from_prd' => (string)$fromPrd, ':to_prd' => (string)$toPrd]);

    /*
    |--------------------------------------------------------------------------
    | SUMMARY DATA
    |--------------------------------------------------------------------------
    */

    $summary = [
        [
            "category" => "Work",
            "value" => (float)$row["WORK_DAYS"]
        ],
        [
            "category" => "Week Off",
            "value" => (float)$row["WEEKOFF_DAYS"]
        ],
        [
            "category" => "Holidays",
            "value" => (float)$row["HOLIDAY_DAYS"]
        ],
        [
            "category" => "Leave",
            "value" => (float)$row["LEAVE_DAYS"]
        ]
    ];

    if ((float)$row["LWP_DAYS"] > 0) {
        $summary[] = [
            "category" => "LWP",
            "value" => (float)$row["LWP_DAYS"]
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | DURATION
    |--------------------------------------------------------------------------
    */

    $startMonth = date("M-Y", strtotime("first day of january this year"));
    $toMonth = date("M-Y");

    /*
    |--------------------------------------------------------------------------
    | AVERAGE WORK HOURS
    |--------------------------------------------------------------------------
    */

    // WORK_HOUR is hours.minutes (8.45 = 8 h 45 min), not decimal hours: average it in
    // minutes, over the same period the card shows (1 Jan this year to today), worked days only.
    $avgWorkHrs = singRec("
        SELECT ROUND(AVG(TRUNC(WORK_HOUR) * 60 + ROUND(MOD(WORK_HOUR, 1) * 100))) AS MINS
        FROM EPT_BCS_ATTD_REG
        WHERE EMP_CODE = :emp_code
          AND ATTD_DATE >= TRUNC(SYSDATE, 'YYYY')
          AND WORK_HOUR > 0
    ", [':emp_code' => (string)$empCode]);

    $avgMins = (int)($avgWorkHrs["MINS"] ?? 0);

    $data = [
        "summary" => $summary,
        "duration" => $startMonth . " To " . $toMonth,
        "avgWorkHrs" => sprintf("%d:%02d", intdiv($avgMins, 60), $avgMins % 60), // "8:23"
    ];

    /*
    |--------------------------------------------------------------------------
    | SUCCESS RESPONSE
    |--------------------------------------------------------------------------
    */

    apiResponse(
        true,
        "Attendance summary fetched successfully.",
        $data
    );

} catch (Throwable $e) {

    logOracleError($e);

    apiResponse(
        false,
        "Unable to fetch attendance summary.",
        null,
        500
    );

} finally {

    if ($sql___func___con) {
        oci_close($sql___func___con);
    }

}