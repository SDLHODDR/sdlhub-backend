<?php

require_once "gp_head.php";

/* Outdoor Duty: send a saved request for authorization, or resend a rejected one. */

$requestId = trim((string)($data['ID'] ?? ''));
if (!ctype_digit($requestId)) {
    apiResponse(false, "Invalid request.", null, 400);
}

if (!empty($data['sendAuth'])) {
    try {
        startQry();

        $gpass = gpRequest($requestId);
        if (!$gpass) {
            apiResponse(false, "Outdoor Duty request not found.", null, 404);
        }
        // Only a saved request that has not been sent yet (N): sending again would
        // open a second approval task for the same request.
        if ($gpass['STATUS'] !== 'N') {
            $state = ['T' => 'already pending authorization', 'A' => 'already approved', 'R' => 'rejected; use Resend', 'X' => 'cancelled'][$gpass['STATUS']] ?? 'not in a state that can be sent';
            apiResponse(false, "This outdoor duty request is {$state}.", null, 409);
        }
        $openAuth = singRec("SELECT COUNT(*) CNT FROM EPT_USER_TASKS WHERE TASK_ID = '349' AND TRAN_CODE = :id AND STATUS = 'O'",
            [':id' => $requestId]);
        if ((int)($openAuth['CNT'] ?? 0) > 0) {
            apiResponse(false, "This outdoor duty request is already pending authorization.", null, 409);
        }
        $manager = gpManagerOf($gpass['EMP_CODE']);

        // Step 1: the manager's approval task (the post meeting remarks task follows on approval).
        gpCreateAuthTask($gpass, $manager, (string)$empCode);

        executeQry("UPDATE EPT_EMPLOYEE_GPASS SET STATUS = 'T', CHG_BY = :chg_by, CHG_ON = SYSDATE WHERE ID = :id", '', '',
            [':chg_by' => (string)$empCode, ':id' => $requestId]);

        gpMailManager($gpass, $manager, (string)$empCode, 'Hi<br><br>The Following Outdoor Duty Request has been Raised.');

        if (!endQry()) {
            apiResponse(false, "Unable to send for authorization", null, 500);
        }
        apiResponse(true, "Authorization sent successfully");
    } catch (Throwable $e) {
        oci_rollback($sql___func___con);
        logOracleError(["message" => $e->getMessage()], "gp_auth.php sendAuth");
        apiResponse(false, "Unable to send for authorization", null, 500);
    }
} else if (!empty($data['closePostTask'])) {
    /* Step 5: the employee closes the post meeting remarks task, once the approver has read them. */
    try {
        $gpass = gpRequest($requestId);
        if (empty($gpass['ID']) || (string)$gpass['EMP_CODE'] !== (string)$empCode) {
            apiResponse(false, "Outdoor Duty request not found.", null, 404);
        }
        if (trim((string)($gpass['POST_REMARKS'] ?? '')) === '') {
            apiResponse(false, "Please submit your Post Meeting Remarks first.", null, 409);
        }
        $review = singRec("
            SELECT SUM(CASE WHEN STATUS = 'O' THEN 1 ELSE 0 END) OPEN_CNT,
                   SUM(CASE WHEN STATUS = 'C' THEN 1 ELSE 0 END) READ_CNT
            FROM EPT_USER_TASKS WHERE TASK_ID = :task_id AND TRAN_CODE = :id",
            [':task_id' => GP_TASK_REVIEW, ':id' => $requestId]);
        if ((int)($review['OPEN_CNT'] ?? 0) > 0 || (int)($review['READ_CNT'] ?? 0) === 0) {
            apiResponse(false, "Your manager has not read the Post Meeting Remarks yet.", null, 409);
        }

        $myTasks = multiRec("SELECT ID FROM EPT_USER_TASKS
                              WHERE TASK_ID = :task_id AND TRAN_CODE = :id AND EMP_CODE_FOR = :emp_code AND STATUS = 'O'",
            [':task_id' => GP_TASK_POST_REMARKS, ':id' => $requestId, ':emp_code' => (string)$empCode]);
        if (!$myTasks) {
            apiResponse(false, "This task is already closed.", null, 409);
        }

        startQry();
        foreach ($myTasks as $t) {
            taskUpdate('C', 'Closed by employee after the post meeting remarks were read', $t['ID']);
        }
        if (!endQry()) {
            apiResponse(false, "Unable to close the task.", null, 500);
        }
        apiResponse(true, "Task closed successfully.");
    } catch (Throwable $e) {
        oci_rollback($sql___func___con);
        logOracleError(["message" => $e->getMessage()], "gp_auth.php closePostTask");
        apiResponse(false, "Unable to close the task.", null, 500);
    }
} else if (!empty($data['closeNoRemarks'])) {
    /* The meeting had no outcome: the employee closes the approved outdoor without post meeting
       remarks (on or after the duty date). Closes task 22; the manager gets a bell notification and a mail. */
    try {
        $gpass = gpRequest($requestId);
        if (empty($gpass['ID']) || (string)$gpass['EMP_CODE'] !== (string)$empCode) {
            apiResponse(false, "Outdoor Duty request not found.", null, 404);
        }
        if (trim((string)($gpass['STATUS'] ?? '')) !== 'A') {
            apiResponse(false, "Only an approved Outdoor Duty can be closed.", null, 409);
        }
        if (trim((string)($gpass['POST_REMARKS'] ?? '')) !== '') {
            apiResponse(false, "The Post Meeting Remarks are already sent.", null, 409);
        }
        $due = singRec("SELECT CASE WHEN TRUNC(GPASS_DATE) <= TRUNC(SYSDATE) THEN 1 ELSE 0 END DUE FROM EPT_EMPLOYEE_GPASS WHERE ID = :id",
            [':id' => $requestId]);
        if ((int)($due['DUE'] ?? 0) !== 1) {
            apiResponse(false, "You can close the Outdoor Duty on or after the duty date.", null, 409);
        }

        startQry();
        if (gpClosePostRemarksTasks($requestId, (string)$empCode, 'Closed without post meeting remarks') === 0) {
            endQry();
            apiResponse(false, "This Outdoor Duty has no open Post Meeting Remarks task to close.", null, 409);
        }
        $manager = gpManagerOf($gpass['EMP_CODE']);
        gpNotifyManagerClosed($gpass, $manager, '');
        gpMailManager(
            $gpass,
            $manager,
            (string)$empCode,
            'Hi ' . htmlspecialchars(ucwords(strtolower(getEmpInfoByCode($manager))), ENT_QUOTES, 'UTF-8') . ',<br><br>'
                . htmlspecialchars(ucwords(strtolower(getEmpInfoByCode($empCode))), ENT_QUOTES, 'UTF-8')
                . ' has closed the outdoor without post meeting remarks (no outcome).',
            [],
            'Closed'
        );
        if (!endQry()) {
            apiResponse(false, "Unable to close the Outdoor Duty.", null, 500);
        }
        apiResponse(true, "Outdoor Duty closed. Your manager has been notified.");
    } catch (Throwable $e) {
        oci_rollback($sql___func___con);
        logOracleError(["message" => $e->getMessage()], "gp_auth.php closeNoRemarks");
        apiResponse(false, "Unable to close the Outdoor Duty.", null, 500);
    }
} else if (!empty($data['resendAuth'])) {
    /*
     * Only the employee (or whoever raised it for them) can resend, and only a rejected
     * request (R). The rejected task stays closed as history: a new approval task (349)
     * opens for the current manager, as on the first send. (Earlier this reopened every
     * task 349 of the request, closed duplicates too, whatever the request's status.)
     */
    try {
        $gpass = gpRequest($requestId);
        $me = (string)$empCode;
        if (empty($gpass['ID']) || ((string)$gpass['EMP_CODE'] !== $me && (string)$gpass['CHG_BY'] !== $me)) {
            apiResponse(false, "Outdoor Duty request not found.", null, 404);
        }
        if ($gpass['STATUS'] !== 'R') {
            $state = ['N' => 'not sent yet; use Send for Auth', 'T' => 'already pending authorization', 'A' => 'already approved', 'X' => 'cancelled'][$gpass['STATUS']] ?? 'not in a state that can be resent';
            apiResponse(false, "This outdoor duty request is {$state}.", null, 409);
        }
        $openAuth = singRec("SELECT COUNT(*) CNT FROM EPT_USER_TASKS WHERE TASK_ID = '349' AND TRAN_CODE = :id AND STATUS = 'O'",
            [':id' => $requestId]);
        if ((int)($openAuth['CNT'] ?? 0) > 0) {
            apiResponse(false, "This outdoor duty request is already pending authorization.", null, 409);
        }
        $manager = gpManagerOf($gpass['EMP_CODE']);

        startQry();

        // STATUS in the WHERE: if it changed meanwhile (resent twice, cancelled), nothing is resent.
        $resentId = executeQry("
            UPDATE EPT_EMPLOYEE_GPASS SET STATUS = 'T', CHG_BY = :chg_by, CHG_ON = SYSDATE
             WHERE ID = :id AND STATUS = 'R'
            RETURNING ID INTO :resentId", 'resentId', '',
            [':chg_by' => $me, ':id' => $requestId]);
        if (!$resentId) {
            endQry();
            apiResponse(false, "This Outdoor Duty request has just been updated. Please refresh and try again.", null, 409);
        }

        gpCreateAuthTask($gpass, $manager, $me);

        gpMailManager($gpass, $manager, $me, 'Hi<br><br>The Following Outdoor Duty Request has been Resent for Authorization.');

        if (!endQry()) {
            apiResponse(false, "Unable to resend for authorization", null, 500);
        }
        apiResponse(true, "ReAuthorization sent successfully!!");
    } catch (Throwable $e) {
        oci_rollback($sql___func___con);
        logOracleError(["message" => $e->getMessage()], "gp_auth.php resendAuth");
        apiResponse(false, "Unable to resend for authorization", null, 500);
    }
}

apiResponse(false, "Invalid action.", null, 400);
