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

/*
 * Why this booking cannot be confirmed in this room ('' = it can): the room must be active,
 * large enough, and have no other confirmed booking that overlaps in time.
 * Locks the room row until the transaction ends, so two bookings confirmed at the same
 * moment for one room are checked one after the other. Call inside startQry() / endQry().
 */
function confRoomProblem(string $bookingId, string $roomId): string
{
    if (!ctype_digit($roomId)) {
        return "Please select a Conference Room.";
    }

    $room = plainRec(singRec("
        SELECT ID, ROOM_LABEL, ROOM_CAPACITY, STATUS
          FROM EPT_CONF_ROOMS
         WHERE ID = :room_id
           FOR UPDATE", [':room_id' => $roomId]));
    if (empty($room['ID']) || $room['STATUS'] !== 'A') {
        return "This room is not available. Please select another room.";
    }

    $booking = singRec("SELECT NOOF_ATTD FROM EPT_CONF_ROOM_TRAN WHERE ID = :id", [':id' => $bookingId]);
    if ((int)($booking['NOOF_ATTD'] ?? 0) > (int)$room['ROOM_CAPACITY']) {
        return "{$room['ROOM_LABEL']} holds {$room['ROOM_CAPACITY']}, but the booking is for {$booking['NOOF_ATTD']} attendees.";
    }

    $clash = singRec("
        SELECT * FROM (
            SELECT B.BOOK_BY_EMP,
                   TO_CHAR(B.START_TIME, 'HH24:MI') FROM_TIME,
                   TO_CHAR(B.END_TIME, 'HH24:MI') TO_TIME
              FROM EPT_CONF_ROOM_TRAN C
              JOIN EPT_CONF_ROOM_TRAN B
                ON B.ROOM_ID = :room_id
               AND B.ID <> C.ID
               AND B.STATUS = 'A'
               AND B.START_TIME < C.END_TIME
               AND B.END_TIME > C.START_TIME
             WHERE C.ID = :id
             ORDER BY B.START_TIME
        ) WHERE ROWNUM = 1", [':room_id' => $roomId, ':id' => $bookingId]);
    if (!empty($clash['FROM_TIME'])) {
        return "{$room['ROOM_LABEL']} is already booked from {$clash['FROM_TIME']} to {$clash['TO_TIME']} by "
            . trim(getEmpInfoByCode($clash['BOOK_BY_EMP'])) . ". Please select another room.";
    }

    return '';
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

    startQry();

    // Locked until this request ends: the employee cannot cancel it, and another admin
    // cannot decide it, in between (the task is checked after the lock).
    $booking = ctype_digit($bookingId)
        ? singRec("SELECT STATUS FROM EPT_CONF_ROOM_TRAN WHERE ID = :id FOR UPDATE", [':id' => $bookingId])
        : [];

    if (!in_array(($data['flag'] ?? ''), ['A', 'R'], true) || !ctype_digit($bookingId) || empty($booking['STATUS'])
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

    $isCancelled = in_array($booking['STATUS'], ['X', 'D'], true);

    // =========================
    // ROOM (checked before anything is written; a cancelled booking needs none)
    // =========================
    if ($data['flag'] === 'A' && !$isCancelled) {
        $problem = confRoomProblem($bookingId, trim((string)($data['room_id'] ?? '')));
        if ($problem !== '') {
            oci_rollback($sql___func___con); // releases the locks
            // field: the popup shows the message under the Room field
            echo json_encode(["status" => false, "message" => $problem, "field" => "room"], JSON_UNESCAPED_UNICODE);
            exit;
        }
    }

    taskUpdate('C', $authRem, $data['TASK_ID']);

    // =========================
    // CANCELLED BOOKING: only its task is closed (as in the old ePortal), the booking
    // stays cancelled. Authorizing it must not make it confirmed again.
    // =========================
    if ($isCancelled) {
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