<?php

ini_set('display_errors', '0');
error_reporting(E_ALL);

//'A'=>'Confirmed','X'=>'Canceled','N'=>'Planned','T'=>'Confirmation Pending'
/* ================= LOAD CORE ================= */

require_once __DIR__."/../../config/session.php";
require_once __DIR__."/../../cors.php";
require_once __DIR__."/../../config/db.php";

$sql___func___con = db_eportal();

require_once __DIR__."/../../config/functions.php";
require_once __DIR__."/../../config/utils.php";
require_once __DIR__."/../../config/emp_func.php";
require_once __DIR__."/workflowEngine.php";

/* ================= SESSION ================= */

$empCode = $_SESSION['emp_code'] ?? '';

if(!$empCode){
    apiResponse(false,"Unauthorized access",null,401);
}

/* ================= INPUT ================= */

$input = json_decode(file_get_contents("php://input"),true);
if (!is_array($input)) {
    $input = [];
}

$bookingId = trim((string)($input['bookingId'] ?? ''));
$action    = $input['action'] ?? '';

if(!$action){
    apiResponse(false,"Missing action parameter");
}

/* Most attendees one booking can have: EPT_CONF_ROOM_TRAN.NOOF_ATTD is NUMBER(2). */
const CONF_MAX_ATTENDEES = 99;

/** Rolls back and answers with the reason; nothing of the request is saved. */
function conferenceRefuse(string $message, int $httpCode = 400): void
{
    global $sql___func___con;
    oci_rollback($sql___func___con);
    apiResponse(false, $message, null, $httpCode);
}

/** Commits; when any statement failed, everything was rolled back and the user is told so. */
function conferenceSave(): void
{
    if (!endQry()) {
        apiResponse(false, "Unable to save the booking. Please try again.", null, 500);
    }
}

/*
 * Booking fields for add / edit, checked before they reach the database.
 * Every value is sent as a bind variable, never put into the SQL text, so a quote
 * in the reason (e.g. "Client's visit") is stored as typed.
 */
function conferenceBookingFields(array $input): array
{
    $date     = trim((string)($input['date'] ?? ''));
    $fromTime = trim((string)($input['fromTime'] ?? ''));
    $hours    = (int)($input['hours'] ?? 0);
    $minutes  = (int)($input['minutes'] ?? 0);

    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $fromTime)) {
        apiResponse(false, "Please enter a valid date and start time.", null, 400);
    }

    // EPT_CONF_ROOM_TRAN.REMARKS holds 200 bytes (after the column is widened).
    $reason = trim((string)($input['reason'] ?? ''));
    if (strlen($reason) > 200) {
        apiResponse(false, "Reason is too long (maximum 200 characters).", null, 400);
    }

    $totalMinutes = ($hours * 60) + $minutes;
    if ($hours < 0 || $minutes < 0 || $totalMinutes <= 0 || $totalMinutes > 24 * 60) {
        apiResponse(false, "Please enter a valid duration.", null, 400);
    }

    $attendees = (int)($input['attendees'] ?? 0);
    if ($attendees < 1 || $attendees > CONF_MAX_ATTENDEES) {
        apiResponse(false, "No of Attendees must be between 1 and " . CONF_MAX_ATTENDEES . ".", null, 400);
    }

    return [
        ':ason_date'  => $date,
        ':start_time' => $date . ' ' . $fromTime,
        ':book_time'  => (string)$totalMinutes,
        ':divsn_id'   => trim((string)($input['division'] ?? '')),
        ':remarks'    => $reason,
        ':noof_attd'  => (string)$attendees,
        ':room_facl1' => !empty($input['tea']) ? '1' : '0',
        ':room_facl2' => !empty($input['breakfast']) ? '1' : '0',
        ':room_facl3' => !empty($input['lunch']) ? '1' : '0',
        ':book_by'    => trim((string)($input['bookingBy'] ?? '')),
    ];
}

/* Task master row for conference bookings (approval task). */
function conferenceTaskMaster(): array
{
    return singRec("
        SELECT t.*, TRUNC(SYSDATE) + (t.EXPIRY_DAYS + 0) EXPDT
          FROM EPT_TASK_MASTER t
         WHERE TASK_GRP = 'conf_room'
    ");
}

try{

startQry();

/* ======================================================
   ADD BOOKING
====================================================== */

if($action == "add" || $action == "add_and_send"){

$fields = conferenceBookingFields($input);

/* ================= DEFAULT STATUS ================= */
$status = 'N';

/* ================= IF DIRECT SEND ================= */
if($action == "add_and_send"){
    $workflow = new workflowEngine("conferenceWorkflow");

    if(!$workflow->can('N','send_confirmation')){
        forceRollback("Invalid workflow transition");
    }

    $status = $workflow->nextStatus('send_confirmation');
}

/* ================= INSERT ================= */

$bookingId = executeQry("
    INSERT INTO EPT_CONF_ROOM_TRAN (
        ID, ASON_DATE, START_TIME, END_TIME, BOOK_TIME, DIVSN_ID, REMARKS, NOOF_ATTD,
        ROOM_FACL1, ROOM_FACL2, ROOM_FACL3, BOOK_BY_EMP, STATUS, CHG_ON, CHG_BY
    ) VALUES (
        NULL,
        TO_DATE(:ason_date, 'YYYY-MM-DD'),
        TO_DATE(:start_time, 'YYYY-MM-DD HH24:MI'),
        TO_DATE(:start_time, 'YYYY-MM-DD HH24:MI') + NUMTODSINTERVAL(:book_time, 'MINUTE'),
        :book_time, :divsn_id, :remarks, :noof_attd,
        :room_facl1, :room_facl2, :room_facl3, :book_by, :status, SYSDATE, :emp_code
    ) RETURNING ID INTO :bookingId", 'bookingId', '', $fields + [':status' => $status, ':emp_code' => $empCode]);

/* ================= TASK CREATION ================= */
if($action == "add_and_send"){

    $task = conferenceTaskMaster();

    $tran_desc = "DATE : ".$input['date'].
    ", TIME : ".$input['fromTime'].
    " (".$fields[':book_time'].") MIN, BOOKED BY : ".
    getEmpInfoByCode($fields[':book_by']);

    execQry([
    'type'  => 'insert',
    'table' => 'EPT_USER_TASKS',
    'bind'  => true,
    'data'  => [
    'TASK_ID'    => $task['ID'],
    'CREATED_ON' => date('d-M-Y'),
    'CREATED_BY' => $empCode,
    'EXPIRE_ON'  => $task['EXPDT'],
    'STATUS'     => 'O',
    'REMARKS'    => '<span class="text-info">SENT FOR CONFIRMATION</span>',
    'TRAN_CODE'  => $bookingId,
    'TASK_TYPE'  => 'A',
    'TRAN_DESC'  => $tran_desc,
    'SITE_CODE'  => 'SDLHO'
    ]
    ]);

}

conferenceSave();

/* ================= RESPONSE ================= */
if($action == "add_and_send"){
    apiResponse(true,"Booking created and sent for confirmation");
}else{
    apiResponse(true,"Booking created successfully");
}

}

/* ======================================================
   OTHER ACTIONS REQUIRE BOOKING ID
====================================================== */

if($bookingId === ''){
    forceRollback("Booking ID required");
    apiResponse(false,"Booking ID required",null,400);
}

/* ================= FETCH BOOKING =================
   FOR UPDATE: the employee and the admin cannot change the same booking at the same time. */

$booking = singRec("
SELECT
    id,
    status,
    TO_CHAR(start_time,'dd-Mon-yyyy') MON,
    TO_CHAR(start_time,'hh24:mi') TM,
    book_time,
    BOOK_BY_EMP,
    CHG_BY,
    CASE WHEN end_time <= SYSDATE THEN 'Y' ELSE 'N' END IS_OVER
FROM ept_conf_room_tran
WHERE id = :id
FOR UPDATE
", [':id' => $bookingId]);

if(!$booking){
    conferenceRefuse("Booking not found", 404);
}

/* ================= OWNER =================
   Only the employee who made the booking may change, send, delete or cancel it
   (the same rule as the booking popup, isOwner). */

if(trim((string)$booking['CHG_BY']) !== trim((string)$empCode)){
    conferenceRefuse("Only the person who made this booking can change it.", 403);
}

/* ================= WORKFLOW ================= */

$workflow = new workflowEngine("conferenceWorkflow");

if(!$workflow->can($booking['STATUS'],$action)){
    conferenceRefuse("This booking has changed. Please refresh the page and try again.", 409);
}

/* A confirmed booking can be cancelled only until it ends: after that the room was used. */
if($action == "cancel" && $booking['STATUS'] === 'A' && $booking['IS_OVER'] === 'Y'){
    conferenceRefuse("This booking is already over and cannot be cancelled.");
}

$nextStatus = $workflow->nextStatus($action);

/* ================= DELETE ================= */

if($action == "delete"){

executeQry("UPDATE EPT_CONF_ROOM_TRAN SET STATUS = 'D' WHERE ID = :id", '', '', [':id' => $bookingId]);

conferenceSave();
apiResponse(true,"Booking deleted successfully");

}

/* ================= UPDATE STATUS ================= */

executeQry("UPDATE EPT_CONF_ROOM_TRAN SET STATUS = :status WHERE ID = :id", '', '',
    [':status' => (string)$nextStatus, ':id' => $bookingId]);

/* ================= EDIT ================= */

if($action == "edit"){

$fields = conferenceBookingFields($input);

executeQry("
    UPDATE EPT_CONF_ROOM_TRAN
       SET ASON_DATE   = TO_DATE(:ason_date, 'YYYY-MM-DD'),
           START_TIME  = TO_DATE(:start_time, 'YYYY-MM-DD HH24:MI'),
           END_TIME    = TO_DATE(:start_time, 'YYYY-MM-DD HH24:MI') + NUMTODSINTERVAL(:book_time, 'MINUTE'),
           BOOK_TIME   = :book_time,
           DIVSN_ID    = :divsn_id,
           REMARKS     = :remarks,
           NOOF_ATTD   = :noof_attd,
           ROOM_FACL1  = :room_facl1,
           ROOM_FACL2  = :room_facl2,
           ROOM_FACL3  = :room_facl3,
           BOOK_BY_EMP = :book_by,
           CHG_ON      = SYSDATE,
           CHG_BY      = :emp_code
     WHERE ID = :id", '', '', $fields + [':emp_code' => $empCode, ':id' => $bookingId]);

}

/* ================= TASK MASTER ================= */

$task = conferenceTaskMaster();

/* ================= DESCRIPTION ================= */

$tran_desc = "DATE : ".$booking['MON'].
", TIME : ".$booking['TM'].
" (".$booking['BOOK_TIME'].") MIN, BOOKED BY : ".
getEmpInfoByCode($booking['BOOK_BY_EMP']);

/* ================= TASK REMARK ================= */

$remarks = strtoupper($action);

if($action == "cancel"){
$remarks = '<span class="text-danger">CANCELED</span>';
}

if($action == "send_confirmation"){
$remarks = '<span class="text-info">SENT FOR CONFIRMATION</span>';
}

/* ================= CANCEL WHILE PENDING =================
   Cancelled before an admin confirmed it (T): no room was given, so the admins' pending
   task is withdrawn and no CANCELED task is added (earlier both stayed open, two tasks
   for one booking). A confirmed booking (A) still adds the CANCELED task below, so the
   admins know the room is free again. */

$cancelWhilePending = ($action == "cancel" && $booking['STATUS'] === 'T');

if($cancelWhilePending){
executeQry("
    UPDATE EPT_USER_TASKS
       SET STATUS = 'C', AUTH_ON = SYSDATE, CHG_ON = SYSDATE,
           REMARKS = 'Withdrawn: booking cancelled by the employee before confirmation'
     WHERE TASK_ID = :task_id AND TRAN_CODE = :id AND STATUS = 'O'", '', '',
    [':task_id' => (string)$task['ID'], ':id' => $bookingId]);
}

/* ================= INSERT TASK ================= */

if(($action == "cancel" && !$cancelWhilePending) || $action == "send_confirmation"){

execQry([
'type'  => 'insert',
'table' => 'EPT_USER_TASKS',
'bind'  => true,
'data'  => [
'TASK_ID'    => $task['ID'],
'CREATED_ON' => date('d-M-Y'),
'CREATED_BY' => $empCode,
'EXPIRE_ON'  => $task['EXPDT'],
'STATUS'     => 'O',
'REMARKS'    => $remarks,
'TRAN_CODE'  => $bookingId,
'TASK_TYPE'  => 'A',
'TRAN_DESC'  => $tran_desc,
'SITE_CODE'  => 'SDLHO'
]
]);

}

conferenceSave();
apiResponse(true,"Action completed successfully");

}
catch(Throwable $e){

oci_rollback($sql___func___con);
logOracleError(["message" => $e->getMessage()], "conferenceAction.php");

apiResponse(false,"Transaction failed",null,500);

}
