<?php
/*
 * Payroll Voucher Reversal: "Send for Authorization" (old payroll_vouch_rev_sv.php?SendAuth).
 * Request:  POST { id }
 * Response: the voucher reloaded (as getPayrollRev.php's record)
 *
 * Raises the "misc_voucher_rev" task for 00575 and records the request
 * (BCS_TRAN_CHANGE_REQUEST, type R, status N), only while the voucher is unpaid and has no
 * open request.
 */

require_once __DIR__ . "/payrollRevCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}
eppItemAccess($empCode, EPP_PVR_PROC, EPP_PVR_SCREEN, null, true);

try {
    $id = mb_strtoupper(trim((string)($data['id'] ?? '')));
    if ($id === '' || !preg_match('/^[A-Z0-9\/\-]{1,20}$/', $id)) {
        apiResponse(false, "Please select the payroll voucher.", null, 400, ['id' => "Please select the payroll voucher."]);
    }
    if (empty($_SESSION['epp_context']['site'])) {
        apiResponse(false, "Please choose your EPP year and site first.", null, 400);
    }
    $voucher = multiRec(
        "SELECT TRAN_ID, TO_CHAR(TRAN_DATE, 'YYYY-MM-DD') AS DT FROM BCS_PAYROLL_VOUCHER WHERE TRAN_ID = :p_id AND CONFIRMED = 'Y'",
        [':p_id' => $id]
    );
    if (empty($voucher)) {
        apiResponse(false, "This payroll voucher was not found.", null, 404);
    }
    $paid = eppPvrPaid($id);
    if ($paid['paid'] || $paid['adjusted']) {
        apiResponse(false, "This voucher has been paid or adjusted, so it can't be reversed.", null, 409);
    }

    // Lock the voucher so two requests can't be sent at once.
    $lock = [':p_id' => $id];
    eppTaskExec("SELECT TRAN_ID FROM BCS_PAYROLL_VOUCHER WHERE TRAN_ID = :p_id FOR UPDATE", $lock);
    if (eppPvrOpenTask($id) !== '') {
        oci_rollback($sql___func___con);
        apiResponse(false, "This voucher has already been sent for authorization.", null, 409);
    }

    $desc = "Payroll Voucher Reversal : {$id}";
    $taskId = eppTaskRaise(EPP_PVR_TASK, $id, $desc, $empCode);
    if ($taskId === null) {
        oci_rollback($sql___func___con);
        apiResponse(false, "The reversal task isn't set up in EPP. Please contact the administrator.", null, 500);
    }
    $b = [':p_for' => EPP_PVR_AUTHORIZER, ':p_id' => $taskId];
    eppTaskExec("UPDATE BCS_USER_TASKS SET EMP_CODE_FOR = :p_for WHERE ID = TO_NUMBER(:p_id)", $b);
    $b = [':p_for' => EPP_PVR_AUTHORIZER, ':p_id' => $taskId];
    eppTaskExec(
        "UPDATE BCS_USER_TASKS_LOG SET EMP_CODE_FOR = :p_for
          WHERE ID = (SELECT MAX(ID) FROM BCS_USER_TASKS_LOG WHERE USER_TASKID = TO_NUMBER(:p_id))",
        $b
    );

    $b = [
        ':p_by' => mb_substr(mb_strtoupper($empCode), 0, 10), ':p_id' => $id, ':p_date' => $voucher[0]['DT'],
        ':p_ser' => EPP_PVR_REF_SER, ':p_rem' => $desc, ':p_task' => $taskId,
    ];
    eppTaskExec(
        "INSERT INTO BCS_TRAN_CHANGE_REQUEST (REQ_TYPE, REQ_DATE, REQ_BY, TRAN_ID, TRAN_DATE, REF_SER, REMARKS, STATUS, TASK_ID, AUTH_BY)
         VALUES ('R', SYSDATE, :p_by, :p_id, TO_DATE(:p_date, 'YYYY-MM-DD'), :p_ser, :p_rem, 'N', TO_NUMBER(:p_task), :p_by)",
        $b
    );
    oci_commit($sql___func___con);

    apiResponse(true, "Sent for authorization.", eppPvrRecord($id));
} catch (Throwable $e) {
    oci_rollback($sql___func___con);
    error_log("sendPayrollRev: " . $e->getMessage());
    apiResponse(false, "Unable to send the voucher for authorization. Please try again.", null, 500);
}
