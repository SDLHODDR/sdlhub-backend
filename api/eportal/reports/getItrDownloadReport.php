<?php

ob_start();

require_once __DIR__ . "/../../config/session.php";
require_once __DIR__ . "/../../cors.php";
require_once __DIR__ . "/../../config/db.php";

$con = db_eportal();

require_once __DIR__ . "/../../config/functions.php";
require_once __DIR__ . "/../../config/utils.php";
require_once __DIR__ . "/itrDownloadReportCommon.php";

header("Content-Type: application/json");

try {
    /*
    =========================================
    SESSION VALIDATION
    =========================================
    */

    $empCodeSession = $_SESSION["emp_code"] ?? "";

    if (!$empCodeSession) {
        apiResponse(false, "Unauthorized Access", null, 401);
    }

    /*
    =========================================
    REQUEST INPUT
    =========================================
    */

    $input = json_decode(file_get_contents("php://input"), true);

    $financialYear = trim($input["financial_year"] ?? "");
    $empCode = trim($input["emp_code"] ?? "");
    $downloadType = trim($input["download_type"] ?? "");
    $fromDate = trim($input["from_date"] ?? "");
    $toDate = trim($input["to_date"] ?? "");

    /*
    =========================================
    BUILD WHERE CLAUSE
    =========================================
    */

    $where = " WHERE 1=1 ";

    if (!empty($financialYear)) {
        $where .= "
            AND FINANCIAL_YEAR = :financial_year
        ";
    }

    if (!empty($empCode)) {
        $where .= "
            AND (EMP_CODE = :emp_code OR TARGET_EMP_CODE = :emp_code)
        ";
    }

    if (!empty($downloadType)) {
        $where .= "
            AND DOWNLOAD_TYPE = :download_type
        ";
    }

    if (!empty($fromDate)) {
        $where .= "
            AND TRUNC(DOWNLOAD_TIME) >=
            TO_DATE(:from_date,'YYYY-MM-DD')
        ";
    }

    if (!empty($toDate)) {
        $where .= "
            AND TRUNC(DOWNLOAD_TIME) <=
            TO_DATE(:to_date,'YYYY-MM-DD')
        ";
    }

    /*
    =========================================
    SUMMARY QUERY
    =========================================
    */

    $summarySql = "
        SELECT
            COUNT(*) TOTAL_DOWNLOADS,
            COUNT(DISTINCT EMP_CODE) UNIQUE_USERS,
            SUM(
                CASE
                    WHEN STATUS = 'SUCCESS'
                    THEN 1
                    ELSE 0
                END
            ) SUCCESS_COUNT,
            SUM(
                CASE
                    WHEN STATUS <> 'SUCCESS'
                    THEN 1
                    ELSE 0
                END
            ) FAILED_COUNT
        FROM EPT_ITR_DOWNLOAD_LOG
        $where
    ";

    $summaryStmt = oci_parse($con, $summarySql);

    bindFilters(
        $summaryStmt,
        $financialYear,
        $empCode,
        $downloadType,
        $fromDate,
        $toDate
    );

    oci_execute($summaryStmt);

    $summary = oci_fetch_assoc($summaryStmt);

    /*
    =========================================
    REPORT DATA QUERY
    =========================================
    */

    // Names from EPT_BCS_EMPLOYEE (both the downloader and the target employee).
    // The filters apply to the log in the inner query, so their column names
    // stay unambiguous. Sorted on the real timestamp, not its text.
    $sql = "
        SELECT
            L.LOG_ID,
            L.EMP_CODE,
            TRIM(E.EMP_FNAME || ' ' || E.EMP_LNAME) EMP_NAME,
            L.DOWNLOAD_CATEGORY,
            L.DOWNLOAD_TYPE,
            L.TARGET_EMP_CODE,
            TRIM(T.EMP_FNAME || ' ' || T.EMP_LNAME) TARGET_EMP_NAME,
            L.FINANCIAL_YEAR,
            L.FILE_NAME,
            L.FILE_SIZE_MB,
            L.IP_ADDRESS,
            L.BROWSER_NAME,
            L.STATUS,
            L.REMARKS,
            TO_CHAR(L.DOWNLOAD_TIME, 'DD-Mon-YYYY HH24:MI:SS') DOWNLOAD_TIME,
            TO_CHAR(L.DOWNLOAD_TIME, 'YYYY-MM-DD HH24:MI:SS') DOWNLOAD_TS
        FROM (SELECT * FROM EPT_ITR_DOWNLOAD_LOG $where) L
        LEFT JOIN EPT_BCS_EMPLOYEE E ON E.EMP_CODE = L.EMP_CODE
        LEFT JOIN EPT_BCS_EMPLOYEE T ON T.EMP_CODE = L.TARGET_EMP_CODE
        ORDER BY L.DOWNLOAD_TIME DESC
    ";

    $stmt = oci_parse($con, $sql);

    bindFilters(
        $stmt,
        $financialYear,
        $empCode,
        $downloadType,
        $fromDate,
        $toDate
    );

    if (!oci_execute($stmt)) {
        $e = oci_error($stmt);
        throw new Exception($e["message"] ?? "Query failed");
    }

    $data = [];

    while ($row = oci_fetch_assoc($stmt)) {
        $data[] = $row;
    }

    /*
    =========================================
    SUCCESS RESPONSE
    =========================================
    */

    apiResponse(
        true,
        "ITR download logs fetched successfully",
        [
            "summary" => [
                "total_downloads" => (int) ($summary["TOTAL_DOWNLOADS"] ?? 0),

                "unique_users" => (int) ($summary["UNIQUE_USERS"] ?? 0),

                "success_count" => (int) ($summary["SUCCESS_COUNT"] ?? 0),

                "failed_count" => (int) ($summary["FAILED_COUNT"] ?? 0),
            ],

            "data" => $data,
        ],
        200
    );
} catch (Throwable $e) {
    logOracleError($e);

    apiResponse(false, "Unable to fetch ITR download logs", null, 500);
}
