<?php

ob_start();

ini_set("display_errors", '0');
error_reporting(E_ALL);

require_once __DIR__ . "/../../config/session.php";
require_once __DIR__ . "/../../cors.php";
require_once __DIR__ . "/../../config/db.php";
require_once __DIR__ . "/../../config/functions.php";
require_once __DIR__ . "/../../config/utils.php";
require_once __DIR__ . "/itrDownloadReportCommon.php";

require_once __DIR__ . "/../../../vendor/autoload.php";

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

$con = db_eportal();

try {
    /*
    =========================================
    SESSION VALIDATION
    =========================================
    */

    $sessionEmpCode = $_SESSION["emp_code"] ?? "";

    if (!$sessionEmpCode) {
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
    BUILD FILTER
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
    FETCH DATA
    =========================================
    */

    $sql = "
        SELECT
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
            TO_CHAR(L.DOWNLOAD_TIME, 'dd-Mon-yyyy HH24:MI:SS') DOWNLOAD_TIME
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

    // Nothing matches the filters: say so instead of sending an empty sheet.
    $row = oci_fetch_assoc($stmt);
    if (!$row) {
        if (ob_get_length()) {
            ob_end_clean();
        }
        apiResponse(true, "No download records found for the selected filters.", ["action" => "none"]);
    }

    /*
    =========================================
    CREATE EXCEL
    =========================================
    */

    $spreadsheet = new Spreadsheet();
    $sheet = $spreadsheet->getActiveSheet();
    $headers = [
        "Download Time",
        "Employee Code",
        "Employee Name",
        "Category",
        "Download Type",
        "Target Employee",
        "Target Employee Name",
        "Financial Year",
        "File Name",
        "File Size MB",
        "IP Address",
        "Browser",
        "Status",
        "Remarks",
    ];

    // setCellValueByColumnAndRow() was removed in PhpSpreadsheet 2+.
    $sheet->fromArray($headers, null, "A1");

    $rowNo = 2;

    do {
        $sheet->fromArray(
            [
                $row["DOWNLOAD_TIME"],
                $row["EMP_CODE"],
                $row["EMP_NAME"],
                ($row["DOWNLOAD_CATEGORY"] ?? "") === "declaration" ? "ITR Declaration" : "ITR Documents",
                $row["DOWNLOAD_TYPE"] === "all" ? "All Employees" : ($row["DOWNLOAD_TYPE"] === "single" ? "Single Employee" : $row["DOWNLOAD_TYPE"]),
                $row["TARGET_EMP_CODE"],
                $row["TARGET_EMP_NAME"],
                $row["FINANCIAL_YEAR"],
                $row["FILE_NAME"],
                $row["FILE_SIZE_MB"],
                $row["IP_ADDRESS"],
                $row["BROWSER_NAME"],
                $row["STATUS"],
                $row["REMARKS"],
            ],
            null,
            "A" . $rowNo
        );

        $rowNo++;
    } while ($row = oci_fetch_assoc($stmt));

    /*
    =========================================
    DOWNLOAD FILE
    =========================================
    */

    // Bold header, readable column widths, header row stays visible.
    $lastCol = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex(count($headers));
    $sheet->getStyle("A1:{$lastCol}1")->getFont()->setBold(true);
    $sheet->freezePane("A2");
    for ($c = 1; $c <= count($headers); $c++) {
        $sheet->getColumnDimension(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($c))->setAutoSize(true);
    }

    $fileName = "ITR_Download_Report_" . date("Ymd_His") . ".xlsx";

    // Clear previous output
    if (ob_get_length()) {
        ob_end_clean();
    }

    header(
        "Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"
    );

    header('Content-Disposition: attachment; filename="' . $fileName . '"');
    header("Cache-Control: max-age=0");
    $writer = new Xlsx($spreadsheet);
    $writer->save("php://output");
    exit;

} catch (Throwable $e) {
    logOracleError($e);

    // If headers are already sent, avoid JSON corruption
    if (!headers_sent()) {
        apiResponse(false, "Unable to export ITR download report", null, 500);
    }
    exit;
}
