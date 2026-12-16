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
require_once __DIR__."/../common/decisionNotification.php";

/*
 * Header bell notification that the booking was approved or rejected: to the employee it is
 * booked for and to the one who sent the request ($senderCode), when that is someone else.
 * Parsed by parseConferenceDecision() in the frontend's notificationText.js.
 */
function confNotifyDecision(string $bookingId, bool $approved, string $remarks, string $approverCode, string $senderCode): void
{
    $booking = plainRec(singRec("
        SELECT C.ID, C.BOOK_BY_EMP, R.ROOM_LABEL,
               TO_CHAR(C.START_TIME, 'YYYY-MM-DD') BOOK_DATE,
               TO_CHAR(C.START_TIME, 'HH24:MI') FROM_TIME,
               TO_CHAR(C.END_TIME, 'HH24:MI') TO_TIME
          FROM EPT_CONF_ROOM_TRAN C
          LEFT JOIN EPT_CONF_ROOMS R ON R.ID = C.ROOM_ID
         WHERE C.ID = :id", [':id' => $bookingId]));
    if (empty($booking['ID'])) return;

    $word = $approved ? 'approved' : 'rejected';
    $room = trim((string)($booking['ROOM_LABEL'] ?? ''));
    $descr = 'Conference Room ' . $word . ': ' . trim(getEmpInfoByCode($approverCode)) . ' has ' . $word . ' the booking of '
        . trim(getEmpInfoByCode($booking['BOOK_BY_EMP'])) . ' for ' . decisionDate($booking['BOOK_DATE'])
        . ', ' . $booking['FROM_TIME'] . ' to ' . $booking['TO_TIME']
        . ($room !== '' ? ' (' . $room . ')' : '') . '.'
        . decisionRemarks($approved, $remarks);

    notifyDecision([$booking['BOOK_BY_EMP'], $senderCode], $approverCode, $approved ? 'CB_APPROVE' : 'CB_REJECT', $descr);
}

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
        || empty($userTask = taskAuthCanAct($userTaskId, '357', (string)$empCode, $bookingId))) {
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

        confNotifyDecision($bookingId, false, $authRem, (string)$empCode, (string)($userTask['CREATED_BY'] ?? ''));

        if (!endQry('Task Rejected')) {
            echo json_encode(["status" => false, "message" => "Unable to save the decision. Please try again."]);
            exit;
        }
        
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

        confNotifyDecision($bookingId, true, $authRem, (string)$empCode, (string)($userTask['CREATED_BY'] ?? ''));

        if (!endQry('Confirm')) {
            echo json_encode(["status" => false, "message" => "Unable to save the decision. Please try again."]);
            exit;
        }

        echo json_encode([
            "status" => true,
            "status_code" => 200,
            "message" => "Record Authroized successfully"
        ]);
    }

    
}