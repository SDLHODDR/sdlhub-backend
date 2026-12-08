<?php
/*
 * Creates the salary vouchers (old monthly_process_sv.php?type=vouch), in one transaction:
 * ADMIN_PROC.CREATE_PAYROLL_VOUCH(processing date, emp from, emp to, period from, period to,
 * group from, group to, site, type, user, :first tran id, :last tran id, :res); res -1 is a
 * failure and nothing is kept. Each voucher between the first and the last confirms its payroll
 * (PAY) or arrears (ARR) row with the voucher number and date and raises a "payroll_vouc" task.
 * Request: POST { site, procDate (YYYY-MM-DD), type, monthFrom, monthTo, grpFrom, grpTo, empFrom, empTo }
 * Response: { vouchers: [{tranId, date, type, code, name}] }
 */

require_once __DIR__ . "/salVouchCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppSvcAccess($empCode);
    $pick = fn($k) => mb_strtoupper(trim((string)($data[$k] ?? '')));
    $site = $pick('site');
    $type = $pick('type');
    [$monthFrom, $monthTo] = [$pick('monthFrom'), $pick('monthTo')];
    [$grpFrom, $grpTo, $empFrom, $empTo] = [$pick('grpFrom'), $pick('grpTo'), $pick('empFrom'), $pick('empTo')];
    $iso = trim((string)($data['procDate'] ?? ''));
    $date = DateTime::createFromFormat('!Y-m-d', $iso);

    $months = array_column(eppSvcMonths(), 'value');
    $errors = [];
    if (!in_array($site, array_column(eppVndUserSites($empCode), 'value'), true)) {
        $errors['site'] = "Please select the site code.";
    }
    if (!$date || $date->format('Y-m-d') !== $iso) {
        $errors['procDate'] = "Please enter the processing date.";
    }
    if (!isset(EPP_SVC_TYPES[$type])) {
        $errors['type'] = "Please select the type.";
    }
    if (!in_array($monthFrom, $months, true)) {
        $errors['monthFrom'] = "Please select Period From.";
    }
    if (!in_array($monthTo, $months, true)) {
        $errors['monthTo'] = "Please select Period To.";
    } elseif (!isset($errors['monthFrom']) && strcmp($monthFrom, $monthTo) > 0) {
        $errors['monthTo'] = "Period To can't be before Period From.";
    }
    if ($grpFrom !== '' && $grpTo !== '' && strcmp($grpFrom, $grpTo) > 0) {
        $errors['grpTo'] = "Process Group To can't be before Process Group From.";
    }
    if ($empFrom !== '' && $empTo !== '' && strcmp($empFrom, $empTo) > 0) {
        $errors['empTo'] = "Employee To can't be before Employee From.";
    }
    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }

    @set_time_limit(0);
    $by = mb_substr($empCode, 0, 10);
    $b = [
        ':p_date' => $iso, ':p_efr' => $empFrom, ':p_eto' => $empTo, ':p_pfr' => $monthFrom, ':p_pto' => $monthTo,
        ':p_gfr' => $grpFrom, ':p_gto' => $grpTo, ':p_site' => $site, ':p_type' => $type, ':p_user' => $by,
        ':o_t1' => '', ':o_t2' => '', ':o_res' => '',
    ];
    eppTaskExec(
        "DECLARE t1 VARCHAR2(10); t2 VARCHAR2(10); r NUMBER;
         BEGIN
           admin_proc.create_payroll_vouch(TO_DATE(:p_date, 'YYYY-MM-DD'), :p_efr, :p_eto, :p_pfr, :p_pto, :p_gfr, :p_gto,
                                           :p_site, :p_type, :p_user, t1, t2, r);
           :o_t1 := t1; :o_t2 := t2; :o_res := TO_CHAR(r);
         END;",
        $b,
        [':o_t1', ':o_t2', ':o_res']
    );
    if (trim((string)$b[':o_res']) === '-1') {
        oci_rollback($sql___func___con);
        apiResponse(false, "Creating the vouchers failed. Nothing was changed.", null, 400);
    }

    $first = trim((string)$b[':o_t1']);
    $last = trim((string)$b[':o_t2']);
    $rows = ($first === '' || $last === '') ? [] : (multiRec(
        "SELECT TRIM(V.TRAN_ID) AS TRAN_ID, TRIM(V.EMP_CODE) AS EMP_CODE, TRIM(V.TRAN_TYPE) AS TRAN_TYPE,
                TO_CHAR(V.REF_NO) AS REF_NO, TO_CHAR(V.TRAN_DATE, 'YYYY-MM-DD') AS TRAN_ISO,
                TRIM(E.EMP_FNAME) || ' ' || TRIM(E.EMP_LNAME) AS NAME, TRIM(E.EMP_CODE_PAYROLL) AS PAY_CODE,
                TRIM(E.PROC_GROUP) AS PROC_GROUP, TRIM(G.PGRP_DESC) AS PGRP_DESC
           FROM BCS_PAYROLL_VOUCHER V
           LEFT JOIN BCS_EMPLOYEE E ON TRIM(E.EMP_CODE) = TRIM(V.EMP_CODE)
           LEFT JOIN BCS_PAYROLL_GROUPS G ON TRIM(G.PGRP_CODE) = TRIM(E.PROC_GROUP)
          WHERE V.ID BETWEEN (SELECT MIN(ID) FROM BCS_PAYROLL_VOUCHER WHERE TRIM(TRAN_ID) = :p_t1)
                         AND (SELECT MAX(ID) FROM BCS_PAYROLL_VOUCHER WHERE TRIM(TRAN_ID) = :p_t2)
          ORDER BY V.ID",
        [':p_t1' => $first, ':p_t2' => $last]
    ) ?: []);

    $vouchers = [];
    foreach ($rows as $v) {
        $table = ['PAY' => 'BCS_PAYROLL', 'ARR' => 'BCS_PAYROLL_ARREARS'][$v['TRAN_TYPE']] ?? '';
        if ($table !== '') {
            $ub = [':p_tran' => $v['TRAN_ID'], ':p_date' => $v['TRAN_ISO'], ':p_ref' => $v['REF_NO'], ':p_emp' => $v['EMP_CODE']];
            eppTaskExec(
                "UPDATE {$table} SET CONFIRMED = 'Y', VOUCHER_NO = :p_tran, VOUCHER_DATE = TO_DATE(:p_date, 'YYYY-MM-DD')
                  WHERE ID = :p_ref AND TRIM(EMP_CODE) = :p_emp",
                $ub
            );
        }
        $taskId = eppTaskRaise(
            EPP_SVC_TASK,
            $v['TRAN_ID'],
            trim((string)$v['NAME']) . ', Date:' . date('d-M-Y', strtotime($v['TRAN_ISO'])),
            $empCode
        );
        if ($taskId) {
            // As before: the employee's payroll code and process group on the task.
            $tb = [
                ':p_for' => (string)($v['PAY_CODE'] ?? ''),
                ':p_gdesc' => mb_substr(mb_strtoupper(trim(($v['PROC_GROUP'] ?? '') . ' - ' . ($v['PGRP_DESC'] ?? ''))), 0, 100),
                ':p_id' => $taskId,
            ];
            eppTaskExec("UPDATE BCS_USER_TASKS SET EMP_CODE_FOR = :p_for, TASK_GRP_DESC = :p_gdesc WHERE ID = TO_NUMBER(:p_id)", $tb);
        }
        $vouchers[] = [
            'tranId' => $v['TRAN_ID'],
            'date'   => $v['TRAN_ISO'],
            'type'   => $v['TRAN_TYPE'],
            'code'   => $v['EMP_CODE'],
            'name'   => trim((string)$v['NAME']),
        ];
    }
    oci_commit($sql___func___con);

    apiResponse(
        true,
        $vouchers ? count($vouchers) . " voucher(s) created." : "No vouchers were created for this selection.",
        ['vouchers' => $vouchers]
    );
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("processSalVouch: " . $e->getMessage());
    apiResponse(false, "Unable to create the vouchers. Please try again.", null, 500);
}
