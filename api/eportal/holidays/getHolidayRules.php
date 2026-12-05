<?php
ob_start();

require_once __DIR__ . "/../../cors.php";
require_once __DIR__ . "/../../config/session.php";
require_once __DIR__ . "/../../config/db.php";

$sql___func___con = db_eportal();

require_once __DIR__ . "/../../config/functions.php";
require_once __DIR__ . "/../../config/utils.php";

header('Content-Type: application/json');

try {

    /* ========================
       Session Validation
       ======================== */

    $empCode = $_SESSION['emp_code'] ?? '';

    if (!$empCode) {
        apiResponse(false, "Session expired", null, 401);
    }

    /* ========================
       Get Year Parameter
       ======================== */

    // The year the page shows (it sends ?year=); this year when none is sent.
    // (A testing line here used to force 2025, so 2026 showed "No rules available".)
    $year = isset($_GET['year']) ? intval($_GET['year']) : (int)date('Y');

    /* ========================
       Get Employee Holiday Group
       ======================== */

    $empSql = "
        SELECT HOL_TBLNO
        FROM EPT_BCS_EMPLOYEE
        WHERE EMP_CODE = :emp_code
    ";

    $employee = singRec($empSql, [':emp_code' => $empCode]);

    if (empty($employee)) {
        apiResponse(false, "Employee holiday group not found", null, 404);
    }

    $holGrp = $employee['HOL_TBLNO'];

    /* ========================
       Fetch Holiday Rules
       ======================== */

    $sql = "
        SELECT
            ID,
            DESCR
        FROM EPT_BCS_HOLIDAYS_INSTR
        WHERE HOL_GRP = :hol_grp
        AND HOL_YEAR = :hol_year
        ORDER BY ID ASC
    ";
    $sqlRaw = multiRec($sql, [':hol_grp' => $holGrp, ':hol_year' => (string)$year]);

    /* ========================
       Prepare Response Data
       ======================== */

    $rules = [];

    foreach ($sqlRaw as $row) {

        // DESCR may be a CLOB: multiRec returns it as a LOB object, not text.
        $descr = $row['DESCR'];
        if (is_object($descr) && method_exists($descr, 'load')) {
            $descr = $descr->load();
        }

        // Remove html wrapper if exists
        $cleanHtml = preg_replace(
            '/<\/?html>/i',
            '',
            (string)$descr
        );

        $rules[] = [
            "id"    => $row['ID'],
            "descr" => trim($cleanHtml)
        ];
    }

    /* ========================
       Success Response
       ======================== */

    apiResponse(true, "Holiday rules fetched successfully", $rules, 200,
        [
            "year"  => $year,
            "count" => count($rules)
        ]
    );

} catch (Throwable $e) {

    /* ========================
       Oracle Error Logging
       ======================== */

    logOracleError($e);
    apiResponse(false, "Unable to fetch holiday rules", null, 500);
}
