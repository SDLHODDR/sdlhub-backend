<?php
/*
 * Dashboard > Leave tab.
 *   GET                -> [{ type, consumed, balance }]  the latest balance period (LWP: this year's days, balance null)
 *   GET ?year=2026     -> the same for that year's balance period (LWP: that year's days)
 *   GET ?years=1       -> { years: [this year, last year], current: the year of the latest balance period }
 */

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
        apiResponse(true, "No payroll record for this employee.", []);
    }

    /*
    |--------------------------------------------------------------------------
    | RELEASE SESSION LOCK
    |--------------------------------------------------------------------------
    */

    session_write_close();

    /* The year filter: this year and last year; current = the year of the latest balance period (the default data) */
    if (!empty($_GET["years"])) {
        $latest = singRec("
            SELECT EXTRACT(YEAR FROM MAX(EFF_DATE)) AS YR
            FROM EPT_BCS_LEAVE_BALANCE
            WHERE EMP_CODE = :emp_code AND LVE_CODE <> 'LWP'
        ", [':emp_code' => (string)$empCode]);
        $thisYear = (int)date("Y");
        apiResponse(true, "Years fetched.", [
            "years"   => [$thisYear, $thisYear - 1],
            "current" => !empty($latest["YR"]) ? (int)$latest["YR"] : $thisYear,
        ]);
    }

    // A chosen year (else the latest balance period)
    $year = trim((string)($_GET["year"] ?? ""));
    if ($year !== "" && !preg_match('/^\d{4}$/', $year)) {
        apiResponse(false, "Invalid year.", null, 400);
    }

    /*
    |--------------------------------------------------------------------------
    | LEAVE SUMMARY
    |--------------------------------------------------------------------------
    */

    $sql = "
        SELECT
            LVE_CODE,
            NVL(CONS_DAYS, 0) AS CONS_DAYS,
            NVL(BAL_DAYS, 0) AS BAL_DAYS
        FROM EPT_BCS_LEAVE_BALANCE LB
        WHERE EMP_CODE = :emp_code
        AND LVE_CODE <> 'LWP'
        AND (
            SELECT MAX(UPTO_DATE)
            FROM EPT_BCS_LEAVE_BALANCE
            WHERE EMP_CODE = :emp_code" . ($year !== "" ? " AND EXTRACT(YEAR FROM EFF_DATE) = :p_year" : "") . "
        ) BETWEEN LB.EFF_DATE AND (LB.UPTO_DATE + 1)
        " . ($year !== "" ? "AND EXTRACT(YEAR FROM LB.EFF_DATE) = :p_year" : "") . "
        ORDER BY LVE_CODE
    ";

    $rows = multiRec($sql, [':emp_code' => (string)$empCode] + ($year !== "" ? [':p_year' => (int)$year] : [])) ?: [];

    /*
    |--------------------------------------------------------------------------
    | FORMAT RESPONSE
    |--------------------------------------------------------------------------
    */

    $result = [];

    foreach ($rows as $row) {

        $result[] = [
            "type" => $row["LVE_CODE"],
            "consumed" => (float) $row["CONS_DAYS"],
            "balance" => (float) $row["BAL_DAYS"]
        ];
    }

    // LWP (leave without pay) has no balance, so it is not in EPT_BCS_LEAVE_BALANCE: the days
    // come from this year's approved leaves. During probation most leaves are LWP.
    $lwp = singRec("
        SELECT NVL(SUM(NO_DAYS), 0) AS DAYS
        FROM EPT_BCS_EMP_LEAVES
        WHERE EMP_CODE = :emp_code
        AND LVE_CODE = 'LWP'
        AND STATUS = 'A'
        AND LVE_DATE_FR >= " . ($year !== "" ? "TO_DATE(:p_year || '0101', 'YYYYMMDD')" : "TRUNC(SYSDATE, 'YYYY')") . "
        AND LVE_DATE_FR < ADD_MONTHS(" . ($year !== "" ? "TO_DATE(:p_year || '0101', 'YYYYMMDD')" : "TRUNC(SYSDATE, 'YYYY')") . ", 12)
    ", [':emp_code' => (string)$empCode] + ($year !== "" ? [':p_year' => $year] : []));

    if ((float)($lwp["DAYS"] ?? 0) > 0) {
        $result[] = [
            "type" => "LWP",
            "consumed" => (float)$lwp["DAYS"],
            "balance" => null
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | SUCCESS RESPONSE
    |--------------------------------------------------------------------------
    */

    apiResponse(
        true,
        "Leave summary fetched successfully.",
        $result
    );

} catch (Throwable $e) {

    /*
    |--------------------------------------------------------------------------
    | LOG ERROR
    |--------------------------------------------------------------------------
    */

    logOracleError($e);

    apiResponse(
        false,
        "Unable to fetch leave summary.",
        null,
        500
    );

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