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

    $empId = $employee["ID"] ?? null;

    if (!$empId) {
        // Not in the payroll employee master (EPT_BCS_EMPLOYEE), e.g. not yet created in EPP:
        // show the widget empty instead of an error popup on every dashboard load.
        apiResponse(true, "No payroll record for this employee.", null);
    }

    /*
    |--------------------------------------------------------------------------
    | CURRENT FINANCIAL YEAR
    |--------------------------------------------------------------------------
    | The accounting period's code ("26-27"), as saveRegime.php stores FY and the
    | EPP Income Tax Verify screen reads it. (Earlier "2026-27" was built from the
    | PHP clock, which never matched, so the popup never showed.)
    */

    $period = singRec("
        SELECT CODE
        FROM EPT_BCS_ACCT_PERIOD
        WHERE SYSDATE BETWEEN FR_DATE AND TO_DATE
    ");
    $fy = trim((string)($period["CODE"] ?? ""));

    if ($fy === "") {
        apiResponse(true, "No current financial year.", null);
    }

    /*
    |--------------------------------------------------------------------------
    | REMARK FROM ACCOUNTS
    |--------------------------------------------------------------------------
    | Sent from EPP Income Tax Verify (saveItVerify.php: REMARKS, ACTIONED_BY).
    | Shown until accounts verify the year (STATUS 'A'): the remark is kept then.
    */

    $row = plainRec(singRec("
        SELECT
            REMARKS,
            ACTIONED_BY,
            EPT_GET_EMP_NAME(ACTIONED_BY) AS ACCT_NAME
        FROM (
            SELECT
                REMARKS,
                ACTIONED_BY
            FROM EPT_BCS_ITAX_EMP_REGIME
            WHERE TRIM(FY) = :fy
            AND EMP_ID = :emp_id
            AND REMARKS IS NOT NULL
            AND NVL(STATUS, ' ') <> 'A'
            ORDER BY ID DESC
        )
        WHERE ROWNUM = 1
    ", [':emp_id' => (string)$empId, ':fy' => $fy]));

    /*
    |--------------------------------------------------------------------------
    | FORMAT RESPONSE
    |--------------------------------------------------------------------------
    */

    $data = null;

    if (!empty($row)) {
        $data = [
            "remarks" => $row["REMARKS"],
            "by"      => trim((string)($row["ACCT_NAME"] ?? "")) ?: (string)($row["ACTIONED_BY"] ?? "Accounts"),
            "fy"      => $fy
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | SUCCESS RESPONSE
    |--------------------------------------------------------------------------
    */

    apiResponse(
        true,
        "Remarks fetched successfully.",
        $data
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
        "Unable to fetch remarks.",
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