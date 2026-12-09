<?php

ob_start();

require_once __DIR__ . "/../../config/session.php";
require_once __DIR__ . "/../../cors.php";
require_once __DIR__ . "/../../config/db.php";

$sql___func___con = db_eportal();

require_once __DIR__ . "/../../config/functions.php";
require_once __DIR__ . "/../../config/utils.php";
require_once __DIR__ . "/../../config/env.php";
require_once __DIR__ . "/payslipCommon.php";

header("Content-Type: application/json");

try {

    /* =====================================================
       REQUEST METHOD
    ===================================================== */

    if ($_SERVER["REQUEST_METHOD"] !== "GET") {
        apiResponse(false, "Invalid request method", null, 405);
    }

    /* =====================================================
       SESSION
    ===================================================== */

    if (!isset($_SESSION["emp_code"])) {
        apiResponse(false, "Unauthorized Access", null, 401);
    }

    $empCode = trim($_SESSION["emp_code"]);

    /* Release session lock */
    session_write_close();

    /* =====================================================
       LAST 6 MONTHS
    ===================================================== */

    $months = multiRec("
        SELECT
            TO_CHAR(ADD_MONTHS(TRUNC(SYSDATE,'MM'),-LEVEL),'MM') MONTH,
            TO_CHAR(ADD_MONTHS(TRUNC(SYSDATE,'MM'),-LEVEL),'YYYY') YEAR
        FROM dual
        CONNECT BY LEVEL <= 6
    ");

    /* =====================================================
       EMPLOYEE DETAILS
    ===================================================== */

    $employee = payslipEmployee($empCode);

    if (empty($employee)) {
        apiResponse(false, "Employee not found", null, 404);
    }

    $paySlips = [];

    /* =====================================================
       LOOP MONTHS
    ===================================================== */

    foreach ($months as $row) {

        $month = $row["MONTH"];
        $year  = $row["YEAR"];
        $prdCode = $year . $month;

        if (!payslipExists($empCode, $prdCode)) {
            continue;
        }

        /* ===============================================
           PDF link: only the month. Payslip.pdf.php builds the
           EPP URL itself for the logged-in employee.
        =============================================== */

        // No extra "/file.pdf" after .php: nginx does not route that (404).
        // The frontend builds its own same-server link from prdCode.
        $downloadUrl =
            rtrim($_ENV["API_ROOT_PATH"], "/")
            . "/eportal/payslips/Payslip.pdf.php?prd=" . urlencode($prdCode);

        $paySlips[] = [
            "month"       => $month,
            "year"        => $year,
            "monthName"   => date(
                "F",
                mktime(0, 0, 0, (int)$month, 1, (int)$year)
            ),
            "prdCode"     => $prdCode,
            "downloadUrl" => $downloadUrl
        ];
    }

    /* =====================================================
       RESPONSE
    ===================================================== */

    apiResponse(true, "Payslips fetched successfully", $paySlips);

} catch (Throwable $e) {

    logOracleError(["message" => $e->getMessage()], "getPayslips.php");
    apiResponse(false, "Unable to load payslips.", null, 500);
}
