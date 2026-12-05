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
        $manager = gpManagerOf($gpass['EMP_CODE']);

        gpCreateAuthTasks($gpass, $manager, (string)$empCode, '349', 'UR');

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
} else if (!empty($data['resendAuth'])) {
    try {
        startQry();

        executeQry("UPDATE EPT_EMPLOYEE_GPASS SET STATUS = 'T', CHG_BY = :chg_by, CHG_ON = SYSDATE WHERE ID = :id", '', '',
            [':chg_by' => trim(strtoupper((string)$empCode)), ':id' => $requestId]);

        executeQry("UPDATE EPT_USER_TASKS SET STATUS = 'O', AUTH_ON = SYSDATE WHERE TASK_ID = '349' AND TRAN_CODE = :id", '', '',
            [':id' => $requestId]);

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
