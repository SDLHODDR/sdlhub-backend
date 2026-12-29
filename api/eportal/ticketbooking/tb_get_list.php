<?php
require_once "tb_head.php";

try {
    $result = [];

    // ============================
    // PAGINATED QUERY
    // ============================
    $query = "
    SELECT 
        REQ_DATE, ID, SITE_CODE, TRVL_CLASS, TRVL_EMP, EMP_CODE, PERSON_NAME,
        " . masterDataLabelSql(MASTER_TRAVEL_MODE, 'TRVL_MODE') . " TRVL_MODE,
        TRVL_DATE, TRVL_FROM_LOC, TRVL_TO_LOC, TRVL_FT_NAME, TRVL_FT_NO,
        EVENT_ID,
        to_char(TTNT_DEPR_TIME,'hh24:mi') TTNT_DEPR_TIME,
        to_char(TTNT_ARVL_TIME,'hh24:mi') TTNT_ARVL_TIME,
        REMARKS, STATUS, TRVL_TKT_ID
    FROM EPT_BCS_TRVLTKT_REQUEST
    WHERE REQ_BY = :emp_code
    ORDER BY ID DESC";

    $TbrDetails = multiRec($query, [':emp_code' => (string)$empCode]);
    // Defined once: an undefined $totalCount logged a PHP warning per row, and behind nginx
    // (PHP-FPM stderr) an employee with many tickets got a 502 Bad Gateway instead of the list.
    $totalCount = is_array($TbrDetails) ? count($TbrDetails) : 0;

    // ============================
    // FORMAT RESPONSE
    // ============================
    if (!empty($TbrDetails)) {

        foreach ($TbrDetails as $tb) {

            $closeTicket = in_array($tb['STATUS'], ['A','R','T']) ? "Close" : "-";

            $authRemarks = "";
            if (in_array($tb['STATUS'], ['A', 'R', 'X'], true)) {
                // The authoriser's remark (approval or rejection): the request's latest ticket
                // approval task (346). Other modules' tasks use the same TRAN_CODE numbers.
                // ROWNUM, not FETCH FIRST: the database is Oracle 11g.
                $remarksRow = plainRec(singRec("
                    SELECT REMARKS FROM (
                        SELECT REMARKS FROM EPT_USER_TASKS
                        WHERE TASK_ID = '346' AND TRAN_CODE = :tran_code AND STATUS = 'C'
                        ORDER BY ID DESC
                    ) WHERE ROWNUM = 1
                ", [':tran_code' => (string)$tb['ID']]));
                $authRemarks = trim((string)($remarksRow["REMARKS"] ?? ""));
                // Written by ePortal itself when a pending request is cancelled, not by an authoriser.
                if ($authRemarks === 'Auto Closed , Cancelled Ticket') $authRemarks = "";
            }

            $result[] = [
                "id" => $tb['ID'] ?? '',
                "person_name" => $tb['PERSON_NAME'] ?? '',
                "trvl_mode" => $tb['TRVL_MODE'] ?? '',
                "trvl_date" => $tb['TRVL_DATE'] ?? '',
                "trvl_from_location" => $tb['TRVL_FROM_LOC'] ?? '',
                "trvl_to_loc" => $tb['TRVL_TO_LOC'] ?? '',
                "trvl_ft_name" => $tb['TRVL_FT_NAME'] ?? '',
                "trvl_ft_no" => $tb['TRVL_FT_NO'] ?? '',
                "ttnt_depr_time" => $tb['TTNT_DEPR_TIME'] ?? '',
                "status" => $tb['STATUS'] ?? '',
                "approval" => $statusMap[$tb['STATUS']] ?? $tb['STATUS'] ?? '',
                "statusColor" => $statusColorMap[$tb['STATUS']] ?? "secondary",
                "cancel" => $closeTicket,
                "remarks" => $tb['REMARKS'] ?? '',
                "authremarks" => $authRemarks,

                // IMPORTANT: total count for pagination
                "cnt" => $totalCount
            ];
        }
    }

    // ============================
    // FINAL RESPONSE
    // ============================
    if($result || !empty($result)){
        apiResponse(
            true,
            "Ticket Booking fetched successfully.",
            $result
        );
    } else {
        apiResponse(false, "Unable to fetch ticket booking data.", null, 200);
    }

} catch (Throwable $e) {
    logOracleError($e);
    apiResponse(false, "Unable to fetch ticket booking data.", null, 200);
} finally {
    if ($sql___func___con) {
        oci_close($sql___func___con);
    }
}