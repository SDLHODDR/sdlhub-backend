<?php
require_once "tb_head.php";

$result = [];

// ============================
// INPUT PARAMS
// ============================
$page   = isset($data['page']) ? (int)$data['page'] : 1;
$limit  = isset($data['limit']) ? (int)$data['limit'] : 10;
$status = $data['status'] ?? '';
$search = $data['search'] ?? '';

$offset = ($page - 1) * $limit;

// ============================
// WHERE CLAUSE (Dynamic)
// ============================
$where = "WHERE REQ_BY = '".$empCode."'";

// // Status filter
if ($status !== 'ALL' && $status !== '') {
    $where .= " AND STATUS = '".$status."'";
}

// Search filter
if (!empty($search)) {
    $search = strtoupper(trim($search));

    $where .= " AND (
        UPPER(PERSON_NAME) LIKE '%$search%' OR
        UPPER(TRVL_FROM_LOC) LIKE '%$search%' OR
        UPPER(TRVL_TO_LOC) LIKE '%$search%' OR
        UPPER(TRVL_FT_NAME) LIKE '%$search%' OR
        UPPER(TRVL_FT_NO) LIKE '%$search%'
    )";
}

// // ============================
// // TOTAL COUNT
// // ============================
$totalCountData = singRec("
    SELECT COUNT(*) AS CNT 
    FROM EPT_BCS_TRVLTKT_REQUEST
    $where
");

$totalCount = $totalCountData['CNT'] ?? 0;

// ============================
// PAGINATED QUERY
// ============================
$query = "
SELECT 
    REQ_DATE, ID, SITE_CODE, TRVL_CLASS, TRVL_EMP, EMP_CODE, PERSON_NAME,
    decode(TRVL_MODE , 'F','Flight','T','Train','B','Bus') TRVL_MODE,
    TRVL_DATE, TRVL_FROM_LOC, TRVL_TO_LOC, TRVL_FT_NAME, TRVL_FT_NO,
    EVENT_ID,
    to_char(TTNT_DEPR_TIME,'hh24:mi') TTNT_DEPR_TIME,
    to_char(TTNT_ARVL_TIME,'hh24:mi') TTNT_ARVL_TIME,
    REMARKS, STATUS, TRVL_TKT_ID
FROM EPT_BCS_TRVLTKT_REQUEST
$where
ORDER BY ID DESC
OFFSET $offset ROWS FETCH NEXT $limit ROWS ONLY
";

$TbrDetails = multiRec($query);

// ============================
// FORMAT RESPONSE
// ============================
if (!empty($TbrDetails)) {

    foreach ($TbrDetails as $tb) {

        $closeTicket = in_array($tb['STATUS'], ['A','R','T']) ? "Close" : "-";

        $authRemarks = "";
        if ($tb['STATUS'] == "R") {
            // Latest remark. ROWNUM, not FETCH FIRST: the database is Oracle 11g.
            $remarksRow = singRec("
                SELECT REMARKS FROM (
                    SELECT REMARKS FROM EPT_USER_TASKS
                    WHERE TRAN_CODE = :tran_code
                    ORDER BY ID DESC
                ) WHERE ROWNUM = 1
            ", [':tran_code' => (string)$tb['ID']]);
            $authRemarks = $remarksRow["REMARKS"] ?? "";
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