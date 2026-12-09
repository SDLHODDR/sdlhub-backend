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

    return [
        ':ason_date'  => $date,
        ':start_time' => $date . ' ' . $fromTime,
        ':book_time'  => (string)$totalMinutes,
        ':divsn_id'   => trim((string)($input['division'] ?? '')),
        ':remarks'    => $reason,
        ':noof_attd'  => (string)(int)($input['attendees'] ?? 0),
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

endQry();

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

/* ================= FETCH BOOKING ================= */

$booking = singRec("
SELECT
    id,
    status,
    TO_CHAR(start_time,'dd-Mon-yyyy') MON,
    TO_CHAR(start_time,'hh24:mi') TM,
    book_time,
    BOOK_BY_EMP
FROM ept_conf_room_tran
WHERE id = :id
", [':id' => $bookingId]);

if(!$booking){
    forceRollback("Booking not found");
    apiResponse(false,"Booking not found",null,404);
}

/* ================= WORKFLOW ================= */

$workflow = new workflowEngine("conferenceWorkflow");

if(!$workflow->can($booking['STATUS'],$action)){
    forceRollback("Invalid action for current status");
    apiResponse(false,"Invalid action for current status",null,400);
}

$nextStatus = $workflow->nextStatus($action);

/* ================= DELETE ================= */

if($action == "delete"){

executeQry("UPDATE EPT_CONF_ROOM_TRAN SET STATUS = 'D' WHERE ID = :id", '', '', [':id' => $bookingId]);

endQry();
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

/* ================= INSERT TASK ================= */

if($action == "cancel" || $action == "send_confirmation"){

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

endQry();
apiResponse(true,"Action completed successfully");

}
catch(Throwable $e){

oci_rollback($sql___func___con);
logOracleError(["message" => $e->getMessage()], "conferenceAction.php");

apiResponse(false,"Transaction failed",null,500);

}
