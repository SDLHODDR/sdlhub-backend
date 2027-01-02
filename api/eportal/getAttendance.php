<?php
// Enable errors for debugging
/*ini_set('display_errors', 1);
error_reporting(E_ALL);

// CORS headers (allow your frontend origin or * for dev)
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Credentials: true");
header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, X-CSRF-TOKEN");

// Handle preflight requests
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

// Database connection
require_once __DIR__ . "/../config/db.php";
//require_once "C:/xampp/projects/sdlhub/backend/api/config/db.php";
$conn = db_eportal();

if (!$conn) {
    echo json_encode([
        "status" => false,
        "message" => "Database connection failed"
    ]);
    exit;
}

// Fetch employees

$query = 'SELECT emp_code, emp_fname, emp_lname FROM ept_bcs_employee';
/*$query = 'SELECT d.descr dept, to_char(to_date(a.prd_code,'yyyymm'),'Mon-yyyy')mon, 
    b.proc_group,a.*,
    trim(to_char(trunc(nvl(a.REG_SEC,0)/60/60/24),'09'))||':'||trim(to_char(trunc(MOD(nvl(a.REG_SEC,0)/60/60,24)),'09')) || ':'||trim(to_char(trunc(MOD(nvl(a.REG_SEC,0),3600)/60),'09')) SEC, 
    nvl(a.REG_CNT,0)REG_CNT , 
    b.emp_fname||' '||b.emp_lname as emp_name
    FROM ept_bcs_attendance_mon a, ept_bcs_employee b,EPT_BCS_PERIOD C,ept_bcs_department d
    WHERE a.prd_code BETWEEN '01-Jan-2026' AND '31-Dec-2026'
    AND a.emp_code = b.emp_code 
    AND b.dept_code = d.dept_code
    AND c.code = a.prd_code
    AND b.emp_code = '02617'
    AND b.date_join <= c.to_date
    ORDER BY b.proc_group, d.descr, b.emp_code, a.prd_code;';
*
    
$stid = oci_parse($conn, $query);
if (!$stid) {
    $e = oci_error($conn);
    echo json_encode([
        "status" => false,
        "message" => "Query failed: " . $e['message']
    ]);
    exit;
}

oci_execute($stid);

$employees = [];
while ($row = oci_fetch_assoc($stid)) {
    $employees[] = array_change_key_case($row, CASE_LOWER);
}

echo json_encode([
    "status" => true,
    "data" => $employees
]);
exit;
*/

require_once __DIR__ . "/../config/session.php";
require_once __DIR__ . "/../cors.php";
require_once __DIR__ . "/../config/db.php";

$sql___func___con = db_eportal();
require_once __DIR__ . "/../config/functions.php";
require_once __DIR__ ."/../config/utils.php";
require_once __DIR__ . "/attendance/attendanceDay.php";

header('Content-Type: application/json');
session_start();

/* ================= AUTH ================= */
if (!isset($_SESSION['emp_code'])) {   
	apiResponse(false,"Unauthorized Access",null,401);
}
/* ================= HELPERS ================= */

/* ================= INPUT ================= */

$empCode = $_SESSION['emp_code'];

// Accept month from UI (YYYY-MM)
$monthParam = $_GET['month'] ?? date('Y-m');

if (!preg_match('/^\d{4}-\d{2}$/', $monthParam)) {
    $monthParam = date('Y-m'); // fallback safety
}

$year  = date('Y', strtotime($monthParam));
$month = date('m', strtotime($monthParam));

$startDateYmd = "$year-$month-01";
$endDateYmd   = date('Y-m-t', strtotime($startDateYmd));

$startDate = date('d-M-Y', strtotime($startDateYmd));
$endDate   = date('d-M-Y', strtotime($endDateYmd));

$daysInMonth = date('t', strtotime($startDateYmd));

/* ================= EMP ================= */

$sqlEmp = singRec("
    SELECT emp_code, WORK_SHIFT 
    FROM EPT_bcs_employee 
    WHERE emp_code = :emp_code AND status='A'
", [':emp_code' => $empCode]);

$shift = singRec("
    SELECT SHFT_LABEL,START_TIME,END_TIME,GRACE_HRS,FDAY_HRS 
    FROM EPT_BCS_ATTD_SHIFT 
    WHERE SHFT_CODE = :shift_code
", [':shift_code' => $sqlEmp['WORK_SHIFT'] ?? '']);

/* ================= SUMMARY INIT ================= */

$summary = [
    "totalDays" => (int)$daysInMonth,
    "present" => 0,
    "absent" => 0,
    "leave" => 0,
    "weekoff" => 0,
    "holidays" => 0,
    "lateDays" => 0
];

$data = [];

// Days after today have not happened yet: they must not count as absent.
$todayYmd = (new DateTime('now', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');

/* ================= LOOP ================= */

for ($i = 1; $i <= $daysInMonth; $i++) {

    $day = str_pad($i, 2, '0', STR_PAD_LEFT);
    $dateYmd = "$year-$month-$day";                  // 2026-03-01

    // Same day rules as the dashboard "Last 10 Days" widget (attendance/attendanceDay.php).
    $row = attdDayRow($empCode, $dateYmd, $shift ?: [], $todayYmd);

    if ($row['isLate']) $summary['lateDays']++;
    switch ($row['status']) {
        case 'H': $summary['holidays']++; break;
        case 'L':
            $summary['leave'] += $row['leaveDays'];
            // Half-day leave: the other half is present when there is a punch, else absent
            // (today and later days are not over yet: not counted).
            $otherHalf = 1 - $row['leaveDays'];
            if ($row['in'] !== '-') $summary['present'] += $otherHalf;
            elseif ($dateYmd < $todayYmd) $summary['absent'] += $otherHalf;
            break;
        case 'W': $summary['weekoff']++; break;
        case 'P':
        case 'T': $summary['present']++; break;   // an approved tour day is a worked day
        case 'A': $summary['absent']++; break;
    }
    unset($row['isLate']);

    $data[] = ["date" => $i] + $row;
}

/* ================= RESPONSE ================= */

echo json_encode([
    "status" => true,
    "meta" => [
        "startDate" => $startDate,
        "endDate" => $endDate,
        "shift" => $shift,
        "summary" => $summary  
    ],
    "data" => $data
]);
