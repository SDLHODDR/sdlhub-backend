<?php
/*
 * Shared start-up for the EPP APIs.
 * Provides: session + CSRF check, the EPP (EPPLIVE) connection for the sql helpers,
 * $data (JSON body) and $empCode (logged-in employee).
 */

require_once __DIR__ . "/../../config/session.php";
require_once __DIR__ . "/../../cors.php";
require_once __DIR__ . "/../../config/db.php";
require_once __DIR__ . "/../../config/validateCsrf.php";
require_once __DIR__ . "/../../config/eppAccess.php";

$sql___func___con = db_epplive();
require_once __DIR__ . "/../../config/functions.php";
require_once __DIR__ . "/../../config/utils.php";

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    exit;
}

$data = json_decode(file_get_contents("php://input"), true) ?: [];

if (!isset($_SESSION['emp_code'])) {
    apiResponse(false, "Unauthorized access", null, 401);
}

$empCode = trim($_SESSION['emp_code']);

// EPP is still being developed: only the testers named in the server config get in.
if (!eppAccessAllowed($empCode)) {
    apiResponse(false, "The EPP portal is not open for your login yet.", null, 403);
}
