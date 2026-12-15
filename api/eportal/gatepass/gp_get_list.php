<?php

require_once "gp_head.php";

try {

    // ============================
    // WHERE CLAUSE
    // ============================
    $where = "GP.CHG_BY = :emp_code";

    // ============================
    // MAIN QUERY (NO N+1)
    // ============================
    $query = "
    SELECT * FROM (
        SELECT 
            GP.ID,
            GP.GPASS_DATE,
            GP.OUT_TYPE,
            GP.STATUS,
            GP.REMARKS,
            GP.POST_REMARKS,
            GP.CHG_ON as created_on,
            UT.TRAN_CODE as TRNCD,
            UT.REMARKS AS AUTH_REMARKS,
            -- post meeting remarks flow: employee task (22) and approver review (21)
            (SELECT COUNT(*) FROM EPT_USER_TASKS P
              WHERE P.TASK_ID = '22' AND P.TRAN_CODE = TO_CHAR(GP.ID) AND P.STATUS = 'O') POST_TASK_OPEN,
            (SELECT COUNT(*) FROM EPT_USER_TASKS P
              WHERE P.TASK_ID = '22' AND P.TRAN_CODE = TO_CHAR(GP.ID) AND P.STATUS = 'C') POST_TASK_CLOSED,
            (SELECT COUNT(*) FROM EPT_USER_TASKS R
              WHERE R.TASK_ID = '21' AND R.TRAN_CODE = TO_CHAR(GP.ID) AND R.STATUS = 'O') REVIEW_OPEN,
            (SELECT TO_CHAR(MAX(R.AUTH_ON), 'DD-Mon-YYYY HH24:MI') FROM EPT_USER_TASKS R
              WHERE R.TASK_ID = '21' AND R.TRAN_CODE = TO_CHAR(GP.ID) AND R.STATUS = 'C') READ_ON,

            ROW_NUMBER() OVER (
                ORDER BY GP.ID DESC
            ) RN

        FROM EPT_EMPLOYEE_GPASS GP

        -- Get latest remark per TRAN_CODE
        LEFT JOIN (
            SELECT 
                TRAN_CODE,
                REMARKS,
                ROW_NUMBER() OVER (
                    PARTITION BY TRAN_CODE 
                    ORDER BY ID DESC
                ) RN
            FROM EPT_USER_TASKS
            WHERE EMP_CODE_FOR <> :emp_code and ID <> '21'
        ) UT 
            ON UT.TRAN_CODE = TO_CHAR(GP.ID)  -- Fix for ORA-01722
        AND UT.RN = 1

        WHERE $where
    )";

    $GpDetails = multiRec($query, [':emp_code' => (string)$empCode]);

    // ============================
    // FORMAT DATA
    // ============================
    $result = [];

    $currentDate = date('d-M-y');

    foreach ($GpDetails as $gp) {

        $gpassDate = $gp['GPASS_DATE'] ?? '';

        // minimal date formatting
        $formattedDate = $gpassDate 
            ? date('d-M-Y', strtotime($gpassDate)) 
            : '';

        $diff = strtotime($gpassDate) - strtotime($currentDate);

        $closeTicket = (
            in_array($gp['STATUS'], ['A','R','T']) && $diff >= 0
        ) ? "Close" : "-";

        $result[] = [
            "id" => $gp['ID'],
            "asondate" => $formattedDate,
            "outtype" => masterDataLabel(MASTER_OUTDOOR_DUTY_TYPE, $gp['OUT_TYPE']),
            "approval" => $statusMap[$gp['STATUS']] ?? $gp['STATUS'],
            "statusColor" => $statusColorMap[$gp['STATUS']] ?? "secondary",
            "remarks" => $gp['REMARKS'] ?? '',
            "status" => $gp['STATUS'],
            "created_on" => $gp['CREATED_ON'],
            "dateTimePass" => $diff,
            "postremarks" => $gp["POST_REMARKS"] ?? '',
            "cancel" => $closeTicket,
            "authremarks" => $gp["AUTH_REMARKS"] ?? "",
            // post meeting remarks flow
            "post_task_open"   => (int)$gp['POST_TASK_OPEN'] > 0,
            "post_task_closed" => (int)$gp['POST_TASK_CLOSED'] > 0,
            "review_status"    => (int)$gp['REVIEW_OPEN'] > 0 ? 'pending' : (!empty($gp['READ_ON']) ? 'read' : 'none'),
            "read_on"          => $gp['READ_ON'] ?? ""
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | RESPONSE
    |--------------------------------------------------------------------------
    */
    // No requests yet is a normal state, not an error: return an empty list.
    apiResponse(
        true,
        $result ? "Outdoor Duty fetched successfully." : "No outdoor duty requests found.",
        $result
    );
} catch (Throwable $e) {
    logOracleError($e);
    apiResponse(false, "Unable to fetch outdoorduty slice data.", null, 500);
} finally {
    if ($sql___func___con) {
        oci_close($sql___func___con);
    }
}