<?php


/* ================= LOAD CORE ================= */

require_once __DIR__."/../../config/session.php";
require_once __DIR__."/../../cors.php";
require_once __DIR__."/../../config/db.php";

$sql___func___con = db_eportal();

require_once __DIR__."/../../config/functions.php";
require_once __DIR__."/../../config/utils.php";
require_once __DIR__."/../../config/emp_func.php";
require_once __DIR__."/workflowEngine.php";
require_once __DIR__."/../common/taskAuthAccess.php";

/* ================= SESSION ================= */

$empCode = $_SESSION['emp_code'] ?? '';

if(!$empCode){
    apiResponse(false,"Unauthorized access",null,401);
}

/* ================= INPUT ================= */

$data = json_decode(file_get_contents("php://input"),true);

if($data['authForm']==true)
{
    // =========================
    // WHO MAY DECIDE: the open conference task (357) of this booking, assigned to the
    // user or to one of their profiles, or any for an admin (Pending Authorizations).
    // =========================
    $userTaskId = trim((string)($data['TASK_ID'] ?? ''));
    $bookingId  = trim((string)($data['ID'] ?? ''));
    if (!in_array(($data['flag'] ?? ''), ['A', 'R'], true) || !ctype_digit($bookingId)
        || empty(taskAuthCanAct($userTaskId, '357', (string)$empCode, $bookingId))) {
        echo json_encode(["status" => false, "message" => "This booking request is not pending with you."]);
        exit;
    }

    // =========================
    // AUTH REMARKS (checked before anything is written)
    // =========================
    $authRem = isset($data['AUTH_REMARKS']) ? trim((string)$data['AUTH_REMARKS']) : "";
    // EPT_USER_TASKS.REMARKS holds 500 bytes (after the column is widened).
    if (strlen($authRem) > 500) {
        echo json_encode(["status" => false, "message" => "Auth Remarks is too long (maximum 500 characters)."]);
        exit;
    }

    startQry();
    
    taskUpdate('C', $authRem, $data['TASK_ID']);

    // =========================
    // CANCELLED BOOKING: only its task is closed (as in the old ePortal), the booking
    // stays cancelled. Authorizing it must not make it confirmed again.
    // =========================
    $booking = singRec("SELECT STATUS FROM EPT_CONF_ROOM_TRAN WHERE ID = :id", [':id' => $bookingId]);
    if (in_array($booking['STATUS'] ?? '', ['X', 'D'], true)) {
        $closed = endQry('Task Closed');
        echo json_encode([
            "status" => (bool)$closed,
            "message" => $closed ? "Booking was cancelled. Task closed." : "Unable to close the task."
        ]);
        exit;
    }

    // =========================
    // COMMON VALUES
    // =========================
    $roomId = isset($data['room_id']) ? $data['room_id'] : "";
    $id = isset($data['ID']) ? $data['ID'] : "";
    
    // =========================
    // REJECT
    // =========================
    if($data['flag'] == 'R')
    {
        executeQry("
            UPDATE EPT_CONF_ROOM_TRAN
               SET ROOM_ID = :room_id,
                   STATUS = 'R'
             WHERE ID = :id
        ", '', '', [':room_id' => (string)$roomId, ':id' => (string)$id]);

        endQry('Task Rejected');
        
        echo json_encode([
            "status" => true,
            "status_code" => 200,
            "message" => "Record Rejected successfully"
        ]);
    }
    // =========================
    // AUTHORIZE
    // =========================
    else if($data['flag'] == 'A')
    {
        executeQry("
            UPDATE EPT_CONF_ROOM_TRAN
               SET ROOM_ID = :room_id,
                   STATUS = 'A'
             WHERE ID = :id
        ", '', '', [':room_id' => (string)$roomId, ':id' => (string)$id]);

        endQry('Confirm');

        echo json_encode([
            "status" => true,
            "status_code" => 200,
            "message" => "Record Authroized successfully"
        ]);
    }

    
}