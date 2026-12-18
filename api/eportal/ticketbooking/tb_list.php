<?php
require_once "tb_head.php";

$result = [];

// ============================
// INPUT PARAMS
// ============================
$page   = max(isset($data['page']) ? (int)$data['page'] : 1, 1);
$limit  = min(max(isset($data['limit']) ? (int)$data['limit'] : 10, 1), 100);
$status = $data['status'] ?? '';
$search = $data['search'] ?? '';

$offset = ($page - 1) * $limit;

// ============================
// WHERE CLAUSE (Dynamic)
// ============================
// Filter values go in as bind variables.
$where = "WHERE REQ_BY = :emp_code";
$binds = [':emp_code' => (string)$empCode];

// Status filter
if ($status !== 'ALL' && $status !== '') {
    $where .= " AND STATUS = :status";
    $binds[':status'] = (string)$status;
}

// Search filter
if (!empty($search)) {
    $where .= " AND (
        UPPER(PERSON_NAME) LIKE '%' || :search || '%' OR
        UPPER(TRVL_FROM_LOC) LIKE '%' || :search || '%' OR
        UPPER(TRVL_TO_LOC) LIKE '%' || :search || '%' OR
        UPPER(TRVL_FT_NAME) LIKE '%' || :search || '%' OR
        UPPER(TRVL_FT_NO) LIKE '%' || :search || '%'
    )";
    $binds[':search'] = strtoupper(trim((string)$search));
}

// // ============================
// // TOTAL COUNT
// // ============================
$totalCountData = singRec("
    SELECT COUNT(*) AS CNT 
    FROM EPT_BCS_TRVLTKT_REQUEST
    $where
", $binds);

$totalCount = $totalCountData['CNT'] ?? 0;

// ============================
// PAGINATED QUERY
// ============================
// Page of rows with ROWNUM: OFFSET / FETCH NEXT need Oracle 12c, the database is 11g.
$query = "
SELECT * FROM (
SELECT q.*, ROWNUM RN__ FROM (
SELECT 
    REQ_DATE, ID, SITE_CODE, TRVL_CLASS, TRVL_EMP, EMP_CODE, PERSON_NAME,
    " . masterDataLabelSql(MASTER_TRAVEL_MODE, 'TRVL_MODE') . " TRVL_MODE,
    TRVL_DATE, TRVL_FROM_LOC, TRVL_TO_LOC, TRVL_FT_NAME, TRVL_FT_NO,
    EVENT_ID,
    to_char(TTNT_DEPR_TIME,'hh24:mi') TTNT_DEPR_TIME,
    to_char(TTNT_ARVL_TIME,'hh24:mi') TTNT_ARVL_TIME,
    REMARKS, STATUS, TRVL_TKT_ID
FROM EPT_BCS_TRVLTKT_REQUEST
$where
ORDER BY ID DESC
) q WHERE ROWNUM <= :row_to
) WHERE RN__ > :row_from
";

$TbrDetails = multiRec($query, $binds + [':row_from' => (string)$offset, ':row_to' => (string)($offset + $limit)]);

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
            "authremarks" => $authRemarks,

            // IMPORTANT: total count for pagination
            "cnt" => $totalCount
        ];
    }
}

// ============================
// FINAL RESPONSE
// ============================
echo json_encode([
    "status" => true,
    "data" => $result,
    "total" => $totalCount
]);