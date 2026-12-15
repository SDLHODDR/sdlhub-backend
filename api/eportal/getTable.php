<?php

require_once "gatepass/gp_head.php";

$authTasksData = [];

// Task id from the request: digits only, sent to the database as a bind variable.
$taskId = trim((string)($data['task_id'] ?? ''));
if (!ctype_digit($taskId)) {
    apiResponse(false, "Invalid task.", null, 400);
}

// Each task has its own page and menu entry, so only the requested task is listed
// (Outdoor Duty: 349 request, 22 post remarks, 21 review of post remarks).
$whereCdn = " t.TASK_ID = :task_id";

$base_query = "
            SELECT distinct * 
                FROM (
                    SELECT eut.*
                        FROM EPT_USER_TASKS eut
                        INNER JOIN EPT_PROFILE_TASK ept ON eut.TASK_ID = ept.TASK_ID
                        WHERE eut.emp_code_for = :emp_code AND eut.STATUS = 'O'
                        UNION ALL
                    -- Outdoor Duty post remarks review (21): assigned to the approver, not in any
                    -- profile and not in EPT_TASK_MASTER; shown once the post remarks exist.
                    SELECT eut.*
                        FROM EPT_USER_TASKS eut
                        WHERE eut.TASK_ID = 21 AND eut.emp_code_for = :emp_code AND eut.STATUS = 'O'
                          AND EXISTS (SELECT 1 FROM EPT_EMPLOYEE_GPASS g
                                      WHERE TO_CHAR(g.ID) = eut.TRAN_CODE AND g.POST_REMARKS IS NOT NULL)
                        UNION ALL
                    -- Employee's post meeting remarks task (22), while there is something to do
                    -- (same rule as the count in getAuthorization.php); acted on in the Outdoor Duty page.
                    SELECT eut.*
                        FROM EPT_USER_TASKS eut
                        WHERE eut.TASK_ID = 22 AND eut.emp_code_for = :emp_code AND eut.STATUS = 'O'
                          AND EXISTS (SELECT 1 FROM EPT_EMPLOYEE_GPASS g
                                   WHERE TO_CHAR(g.ID) = eut.TRAN_CODE AND g.STATUS = 'A'
                                     AND ((g.POST_REMARKS IS NULL AND g.GPASS_DATE < TRUNC(SYSDATE) + 1)
                                          OR (NOT EXISTS (SELECT 1 FROM EPT_USER_TASKS r WHERE r.TASK_ID = 21
                                                            AND r.TRAN_CODE = eut.TRAN_CODE AND r.STATUS = 'O')
                                              AND EXISTS (SELECT 1 FROM EPT_USER_TASKS r WHERE r.TASK_ID = 21
                                                            AND r.TRAN_CODE = eut.TRAN_CODE AND r.STATUS = 'C'))))
                        UNION ALL
                    SELECT eut.*
                        FROM EPT_USER_TASKS eut
                        INNER JOIN EPT_PROFILE_TASK ept ON eut.TASK_ID = ept.TASK_ID
                        WHERE profile_id IN (SELECT profile_id FROM ept_emp_profile WHERE emp_code = :emp_code) 
                        AND emp_code_for IS NULL AND eut.STATUS = 'O'
                ) tasks";

$binds = [':emp_code' => (string)$empCode, ':task_id' => $taskId];

// One task by its EPT_USER_TASKS.ID, whoever it is assigned to: for the admin page
// Maintenance > Pending Authorizations, so its popup gets the same row as the task pages.
$userTaskId = trim((string)($data['user_task_id'] ?? ''));
if ($userTaskId !== '') {
    require_once __DIR__ . "/common/taskAuthAccess.php";
    if (!ctype_digit($userTaskId) || empty(taskAuthCanAct($userTaskId, $taskId, (string)$empCode))) {
        apiResponse(false, "This task is no longer pending, or you cannot open it.", null, 409);
    }
    $base_query = "
            SELECT eut.*
                FROM EPT_USER_TASKS eut
                WHERE eut.ID = :user_task_id AND eut.STATUS = 'O'";
    $binds = [':user_task_id' => $userTaskId, ':task_id' => $taskId];
}

                //ORDER BY task_id, 3, 13
$myTasksData = multiRec("
                SELECT 
                    t.*, NVL(etm.task_desc, CASE WHEN t.TASK_ID = 21 THEN 'Review Outdoor Duty Post Remarks'
                                                WHEN t.TASK_ID = 22 THEN 'Outdoor Duty Post Remarks' END) as TASK_DESC
                FROM (" . $base_query . ") t
                LEFT JOIN ept_task_master etm
                   ON etm.id = t.TASK_ID
                WHERE " . $whereCdn . "
                ORDER BY t.CREATED_ON DESC", $binds);

foreach($myTasksData as $res)
{
    $details = [];
    $tranCode = [':tran_code' => (string)$res['TRAN_CODE']];

    if (!empty($res['TRAN_CODE'])) {

        //346 → Ticket Booking
        if ($taskId == 346) {
             $details = singRec("
                SELECT REQ_DATE, ID, SITE_CODE, " . masterDataLabelSql(MASTER_TRAVEL_CLASS, 'TRVL_CLASS') . " AS TRVL_CLASS, TRVL_EMP, EMP_CODE, PERSON_NAME,
                    " . masterDataLabelSql(MASTER_TRAVEL_MODE, 'TRVL_MODE') . " AS TRVL_MODE,
                    TRVL_DATE, TRVL_FROM_LOC, TRVL_TO_LOC, TRVL_FT_NAME, TRVL_FT_NO, EVENT_ID, 
                    to_char(TTNT_DEPR_TIME , 'hh24:mi') AS TTNT_DEPR_TIME,
                    to_char(TTNT_ARVL_TIME , 'hh24:mi') AS TTNT_ARVL_TIME,
                    REMARKS, STATUS, TRVL_TKT_ID
                FROM EPT_BCS_TRVLTKT_REQUEST
                    WHERE ID = :tran_code
            ", $tranCode);
        }

        //349 → Outdoor
        else if ($taskId == 349 || $taskId == 22 || $taskId == 21 ) {
            $details = singRec("
                SELECT G.*, " . masterDataLabelSql(MASTER_OUTDOOR_DUTY_TYPE, 'G.OUT_TYPE') . " AS OUT_TYPE_TEXT
                    FROM EPT_EMPLOYEE_GPASS G
                        WHERE G.ID = :tran_code
            ", $tranCode);
            // singRec() HTML-escapes values; the post meeting remarks are formatted HTML
            // that the authorization popup cleans and shows formatted.
            if (!empty($details['POST_REMARKS'])) {
                $details['POST_REMARKS'] = html_entity_decode($details['POST_REMARKS'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }
        }

        // //109 → Leave
        else if ($taskId == 109) {
            $details = singRec("
                SELECT * 
                    FROM EPT_BCS_EMP_LEAVES_TEMP
                        WHERE ID = :tran_code
            ", $tranCode);
        }

        //357 -> Conference Room
        else if ($taskId == 357) {
        
            // Booker name and division name come from their master tables
            // (the booking row only stores BOOK_BY_EMP and DIVSN_ID).
            // Any booking status: the task can still be open for a booking that is already
            // confirmed (old ePortal's Confirm button does not close it) or cancelled.
            $details = singRec( 
                "select C.*,
                        INITCAP(E.FNAME || ' ' || E.LNAME) AS BOOK_BY_NAME,
                        D.DIVSN_DESC,
                        R.ROOM_LABEL,
                        " . masterDataLabelSql(MASTER_CONF_ROOM_LOCATION, 'R.ROOM_LOCATION') . " AS ROOM_LOCATION,
                        TO_CHAR(C.START_TIME, 'HH24:MI') AS STARTTIME,
                        TO_CHAR(C.END_TIME, 'HH24:MI') AS ENDTIME
                    from ept_conf_room_tran C
                    left join EPT_CONF_ROOMS R on R.ID = C.ROOM_ID
                    left join EPT_HR_EMPLOYEE_INFO E on E.EMP_CODE = C.BOOK_BY_EMP
                    left join EPT_HR_DIVISIONS D on D.DIVSN_ID = C.DIVSN_ID
                    where C.id = :tran_code
            ", $tranCode);
            
        }
    }

    $requestFor = "";
    $requestType = ""; // set for outdoor duty (349) only
    if(($details || !empty($details) || count($details) > 0 || isset($details['EMP_CODE'])) && $taskId == 109){
       $requestFor = ucwords(getEmpInfoByCode($details['EMP_CODE'])); 
    } else if($taskId == 349) {
       $requestType = ''; 
       $requestFor = $res['TASK_GRP_DESC'];
        if (str_starts_with($requestFor, 'POSTREMARKS~')) {
            $parts = explode('~', $requestFor, 2);
            $requestType = $parts[0] ?? '';           // "POSTREMARKS"
            $requestFor  = $parts[1] ?? $requestFor;  // "Tanvi Kochrekar"
        }
    } else {
       $requestFor = $res['TASK_GRP_DESC'];
    }

     $authTasksData[] = [
        'ID'           => $res['ID'],
        'TASK_DESC'    => $res['TASK_DESC'],
        'TRAN_CODE'    => $res['TRAN_CODE'],
        'TASK_ID'      => $res['TASK_ID'],
        'CREATED_BY'   => ucwords(getEmpInfoByCode($res['CREATED_BY'])),
        'CREATED_ON'   => $res['CREATED_ON'],
        'SITE_CODE'    => $res['SITE_CODE'],
        'STATUS'       => $res['STATUS'],
        "statusColor" => $statusAuthColorMap[$res['STATUS']] ?? "secondary",
        "statusText" => $statusAuthTextMap[$res['STATUS']] ?? "Open",
        'REQUEST_FOR'  => $requestFor,
        'REQUEST_TYPE'  => $requestType,
        'DETAILS'      => $details
    ];
}         

echo json_encode([
    "status" => true,
    "success" => true,
    "tasks"   => $authTasksData
]);