<?php
/*
 * ePortal > Reports > Application Error Logs: one day's ePortal error log
 * (EPORTAL.ERROR_LOG -> EPORTAL_LOG_DIR). The reading is shared with EPP's Error Log:
 * config/errorLogReader.php.
 *
 * POST JSON { "logDate": "2026-07-16" }  or  GET ?logDate=2026-07-16   (default: today)
 */

ob_start();

require_once __DIR__ . "/../../config/session.php";
require_once __DIR__ . "/../../cors.php";
require_once __DIR__ . "/../../config/db.php";
require_once __DIR__ . "/../../config/errorLogReader.php";

header("Content-Type: application/json");

$response = [
    "status"  => false,
    "logs"    => [],
    "logDate" => "",
    "message" => ""
];

$conn = null;

try {

    if (!isset($_SESSION["emp_code"])) {
        apiResponse(false, "Unauthorized Access", null, 401);
    }

    $conn = db_eportal();
    if (!$conn) {
        throw new Exception("Database connection failed.");
    }

    $input = json_decode(file_get_contents("php://input"), true);
    if (!is_array($input)) {
        $input = [];
    }

    $selectedDate = $input["logDate"] ?? $_GET["logDate"] ?? date("Y-m-d");

    $response = errorLogReadDay($conn, (string)$selectedDate, "EPORTAL_LOG_DIR");

}
catch (Throwable $e) {

    http_response_code($e->getCode() === 422 ? 200 : 500);

    $response = [
        "status"  => false,
        "logs"    => [],
        "logDate" => "",
        "message" => $e->getMessage()
    ];
}
finally {

    if ($conn) {
        @oci_close($conn);
    }

    ob_clean();

    echo json_encode($response, JSON_UNESCAPED_UNICODE);

    exit;
}
