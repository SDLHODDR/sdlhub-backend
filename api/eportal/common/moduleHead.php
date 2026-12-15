<?php
/*
 * Shared start-up for the Outdoor Duty (gatepass), Leave and Ticket Booking
 * APIs, included through gatepass/gp_head.php, leaverequest/lr_head.php and
 * ticketbooking/tb_head.php.
 *
 * Provides: session + CSRF check, DB connection for the sql helpers,
 * $data (JSON body), $empCode (logged-in employee) and the code -> label maps.
 */

require_once __DIR__ . "/../../config/session.php";
require_once __DIR__ . "/../../cors.php";
require_once __DIR__ . "/../../config/db.php";
require_once __DIR__ . "/../../config/validateCsrf.php";

$sql___func___con = db_eportal();
require_once __DIR__ . "/../../config/functions.php";
require_once __DIR__ . "/../../config/emp_func.php";
require_once __DIR__ . "/../../config/utils.php";
require_once __DIR__ . "/masterData.php";   // EPT_MASTER_DATA lists

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    exit;
}

/* JSON request body */
$data = json_decode(file_get_contents("php://input"), true);

/* Logged-in employee */
if (!isset($_SESSION['emp_code'])) {
    apiResponse(false, "Unauthorized access", null, 401);
}

$empCode = $_SESSION['emp_code'];

// Release the session lock: these APIs only read the session. While it was held, the
// page's parallel requests (list, calendar, task counts, popup data) ran one after
// another, each waiting for the previous one's database connection and queries.
// $_SESSION stays readable for the rest of the request.
session_write_close();

/* ---------------------------------------------------------------
   Code -> label maps
   (Outdoor duty types come from the master table: masterDataLabel().)
--------------------------------------------------------------- */

$decodeStat = [
    'A' => 'Approved',
    'R' => 'Rejected',
    'T' => 'In Process',
    'N' => 'Not Sent for Auth',
    'X' => 'Cancelled'
];

$statusMap = [
    'N' => 'Not Sent for Auth',
    'A' => 'Approved',
    'R' => 'Rejected',
    'T' => 'In Process',
    'X' => 'Cancelled'
];

$statusColorMap = [
    'N' => 'warning',
    'A' => 'success',
    'R' => 'danger',
    'T' => 'info',
    'X' => 'secondary' // grey, so Cancelled differs from Rejected (red)
];
