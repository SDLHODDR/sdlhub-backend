<?php

require_once "gp_head.php";

try {

    if (!empty($data['viewGp'])) {
        /*
         * Read-only view of the employee's own request (Outdoor Duty list > View),
         * like the old ePortal "View" button: request, post meeting remarks with the
         * attachment, and the approver's decision.
         */
        $id = trim((string)($data['id'] ?? ''));
        if (!ctype_digit($id)) {
            apiResponse(false, "Invalid request.", null, 400);
        }
        $gp = singRec("
            SELECT ID, EMP_CODE, CHG_BY, TO_CHAR(GPASS_DATE, 'DD-Mon-YYYY') GPASS_DATE, OUT_TYPE, STATUS,
                   REMARKS, POST_REMARKS, POST_REMARKS_DOC, AUTH_BY, TO_CHAR(AUTH_ON, 'DD-Mon-YYYY HH24:MI') AUTH_ON
            FROM EPT_EMPLOYEE_GPASS WHERE ID = :id", [':id' => $id]);
        // singRec() HTML-escapes every value; undo it here (the frontend escapes plain
        // fields itself and cleans the post remarks HTML before showing it).
        $gp = array_map(fn($v) => html_entity_decode((string)$v, ENT_QUOTES | ENT_HTML5, 'UTF-8'), $gp);
        $me = (string)$empCode;
        if (empty($gp['ID']) || ((string)$gp['EMP_CODE'] !== $me && (string)$gp['CHG_BY'] !== $me)) {
            apiResponse(false, "Outdoor duty request not found.", null, 404);
        }

        // The approver's remarks: latest closed approval task (349) of the request.
        $auth = singRec("
            SELECT REMARKS FROM (
                SELECT REMARKS FROM EPT_USER_TASKS
                WHERE TASK_ID = '349' AND TRAN_CODE = :id AND STATUS = 'C' AND NVL(EMP_CODE_FOR, '-') <> :me
                  AND REMARKS IS NOT NULL AND REMARKS NOT LIKE 'Closed: %'
                ORDER BY NVL(AUTH_ON, CHG_ON) DESC
            ) WHERE ROWNUM = 1", [':id' => $id, ':me' => (string)$gp['EMP_CODE']]);

        // Approver's review of the post meeting remarks: latest closed review task (21).
        $rv = singRec("
            SELECT READ_BY, READ_ON FROM (
                SELECT AUTH_BY READ_BY, TO_CHAR(AUTH_ON, 'DD-Mon-YYYY HH24:MI') READ_ON
                FROM EPT_USER_TASKS WHERE TASK_ID = '21' AND TRAN_CODE = :id AND STATUS = 'C'
                ORDER BY AUTH_ON DESC NULLS LAST
            ) WHERE ROWNUM = 1", [':id' => $id]);

        apiResponse(true, "Outdoor Duty fetched successfully.", [
            "id"             => $gp['ID'],
            "employee_name"  => getEmpInfoByCode($gp['EMP_CODE']),
            "gpass_date"     => $gp['GPASS_DATE'],
            "out_type"       => $outTypeMap[$gp['OUT_TYPE']] ?? $gp['OUT_TYPE'],
            "status"         => $gp['STATUS'],
            "status_text"    => $statusMap[$gp['STATUS']] ?? $gp['STATUS'],
            "status_color"   => $statusColorMap[$gp['STATUS']] ?? 'secondary',
            "remarks"        => $gp['REMARKS'] ?? '',
            "post_remarks"   => $gp['POST_REMARKS'] ?? '',
            "post_remarks_doc" => $gp['POST_REMARKS_DOC'] ?? '',
            "auth_by"        => !empty($gp['AUTH_BY']) ? getEmpInfoByCode($gp['AUTH_BY']) : '',
            "auth_on"        => $gp['AUTH_ON'] ?? '',
            "review_status"  => gpOpenTaskCount(GP_TASK_REVIEW, $id) > 0 ? 'pending' : (!empty($rv['READ_ON']) ? 'read' : 'none'),
            "read_by"        => !empty($rv['READ_BY']) ? getEmpInfoByCode($rv['READ_BY']) : '',
            "read_on"        => $rv['READ_ON'] ?? '',
            "auth_remarks"   => html_entity_decode((string)($auth['REMARKS'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
        ]);
    }

    if($data['getGpdata']==true)
    {
        $res = gpRequest(trim((string)($data['id'] ?? "")));
        // singRec() HTML-escapes values; the form needs the real text (and the post
        // remarks HTML for the editor), React escapes it when showing it.
        foreach (['REMARKS', 'POST_REMARKS'] as $k) {
            if (isset($res[$k])) {
                $res[$k] = html_entity_decode((string)$res[$k], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }
        }
        $empCodeFromRow = $res['EMP_CODE'] ?? $empCode ?? null;
        $returnArr = [];

        $returnArr["hidden"] = [
            [
                "name" => "ID",
                "id" => "ID",
                "value" => $res['ID']
            ],
            [
                "name" => "OUT_TYPE_HIDDEN",
                "id" => "OUT_TYPE_HIDDEN",
                "value" => $res['OUT_TYPE']
            ],
            [
                "name" => "EMP_CODE",
                "id" => "EMP_CODE",
                "value" => $empCodeFromRow
            ]    
        ];

        $returnArr["form_data"] = [
            [
                "name" => "GPASS_DATE",
                "id" => "GPASS_DATE",
                "value" => $res['GPASS_DATE'] ?? "",
                "is_readonly" => true
            ],
            [
                "name" => "OUT_TYPE",
                "id" => "OUT_TYPE",
                "value" => $res['OUT_TYPE'] ?? "",
                "options" => [
                    'OI'=> 'In/Out same day',
                    'OD'=>'Out for full day',
                    'FO'=> 'First Half Out',
                    'SO'=>'Second Half Out',
                    'FW' => 'Field Work',
                    'TO' => 'Tour'
                ],
                "is_readonly" => false
            ],
            [
                "name" => "REMARKS",
                "id" => "REMARKS",
                "value" => $res['REMARKS'] ?? "",
                "is_readonly" => false
            ],
            [
                "name" => "POST_REMARKS",
                "id" => "POST_REMARKS",
                "value" => $res['POST_REMARKS'] ?? "",
                "is_readonly" => false
            ],
        ];

        $returnArr["form_data"]["employee_name"] = getEmpInfoByCode($empCodeFromRow);

        $status = $res['STATUS'] ?? null;

        $returnArr["form_data"]["GPSTATUS"] = (!empty($status) && isset($statusMap[$status]))
            ? $statusMap[$status]
            : null;   // or "" if you prefer empty string

        if($returnArr || !empty($returnArr)){
            apiResponse(
                true,
                "Outdoor Duty fetched successfully.",
                $returnArr
            );
        }
    } else if($data['getGpAttddata']==true)
    {
        $attdBinds = [
            ':emp_code'   => trim((string)($data['emp_code'] ?? '')),
            ':gpass_date' => trim((string)($data['gpass_date'] ?? '')),
        ];

        $punchLogTbl = singRec("SELECT to_date (ATTD_DATE,'dd-mm-yyyy') AT_DATE,
        to_char (IN_TIME, 'HH24:MI:SS') IN_TIM,
        to_char (OUT_TIME, 'HH24:MI:SS') OUT_TIM,WORK_HOUR,OT_HOUR 
        FROM EPT_BCS_ATTD_REG
        WHERE emp_code = :emp_code AND attd_date = TO_DATE(:gpass_date, 'DD-MON-RR')", $attdBinds);

        $returnArr = [];
        if($punchLogTbl || !empty($punchLogTbl))
        {
            
            if($data['out_type']=='FO')
            {
                $returnArr['keyRt'] = "Office in time";
                $returnArr['valRt'] = $punchLogTbl['IN_TIM'];
            } else if ($data['out_type']=='SO')
            {
                $returnArr['keyRt'] = "Office out time";
                $returnArr['valRt'] = $punchLogTbl['OUT_TIM'];
            } else if($data['out_type']=='OI')
            {

                $offDesk = singRec("
                    SELECT to_char(to_date(sum(time_diff_sec),'sssss'),'hh24:mi') tm 
                    FROM EPT_bcs_attd_daily 
                    WHERE machine_no in (4,7,8,12)  
                    AND ason_date = TO_DATE(:gpass_date, 'DD-MON-RR')
                    AND emp_code = :emp_code", $attdBinds);

                $terrace = singRec("
                    SELECT to_char(to_date(sum(time_diff_sec),'sssss'),'hh24:mi') tm 
                    FROM EPT_bcs_attd_daily 
                    WHERE machine_no in (13) 
                    AND ason_date = TO_DATE(:gpass_date, 'DD-MON-RR')
                    AND emp_code = :emp_code", $attdBinds);
                                                                
                $tmOffDesk = sum_the_time($offDesk['TM'].':00',$terrace['TM'].':00');

                $returnArr['keyRt'] = "Out of office";
                $returnArr['valRt'] = $tmOffDesk . " Hrs";
            }

        }

        // Always answer: OD/FW/TO types and days with no punch record simply
        // have nothing to show. Without this the response was empty and the
        // authorization modal showed "Unable to fetch Emp Attendance."
        apiResponse(
            true,
            $returnArr ? "Attendance fetched successfully." : "No attendance details for this outdoor duty.",
            $returnArr
        );

    }
    exit;
} catch (Throwable $e) {
    apiResponse(false, "Unable to fetch outdoorduty form data.", null, 500);
} finally {
    if ($sql___func___con) {
        oci_close($sql___func___con);
    }
}