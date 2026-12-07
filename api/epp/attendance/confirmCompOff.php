<?php
/*
 * Credit Comp Off: Confirm (authorize) one comp off, as the old page's Confirm.
 * In one transaction: its days are added to the employee's comp-off balance covering the
 * date (leave code = BCS_SYS_PARAMS comp_off_code), or a balance for that calendar year
 * (1 Jan - 31 Dec, expiring 31 Dec) is created; the comp off becomes Authorized.
 * Request:  POST { id, emp }
 * Response: {employee, rows, employees}.
 */

require_once __DIR__ . "/compOffCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}
eppAttAccess($empCode, 'compoff');

$id = trim((string)($data['id'] ?? ''));
$employee = eppAttEmployee($empCode, trim((string)($data['emp'] ?? '')));
if (!ctype_digit($id) || !$employee) {
    apiResponse(false, "Invalid request.", null, 400);
}

try {
    $param = multiRec("SELECT VALUE FROM BCS_SYS_PARAMS WHERE KEY = 'comp_off_code'");
    $lve = trim((string)($param[0]['VALUE'] ?? ''));
    if ($lve === '') {
        apiResponse(false, "The comp-off leave code (system parameter comp_off_code) isn't set up.", null, 409);
    }

    $co = eppCoLockOpen($id, $employee['code']);
    $days = (string)$co['NO_DAYS'];
    $by = mb_substr(mb_strtoupper($empCode), 0, 10);

    $bal = multiRec(
        "SELECT ID FROM BCS_LEAVE_BALANCE
          WHERE EMP_CODE = :p_emp AND LVE_CODE = :p_lve AND TO_DATE(:p_dt, 'YYYY-MM-DD') BETWEEN EFF_DATE AND UPTO_DATE
            AND ROWNUM = 1 FOR UPDATE",
        [':p_emp' => $employee['code'], ':p_lve' => $lve, ':p_dt' => $co['CO_ISO']]
    );
    if (!empty($bal)) {
        $b = [':p_id' => (string)$bal[0]['ID'], ':p_co' => $id, ':p_by' => $by];
        eppItemExec(
            "UPDATE BCS_LEAVE_BALANCE B SET
                    AVAIL_DAYS = NVL(AVAIL_DAYS, 0) + (SELECT NO_DAYS FROM BCS_ATTD_COMPOFF WHERE ID = TO_NUMBER(:p_co)),
                    BAL_DAYS = NVL(BAL_DAYS, 0) + (SELECT NO_DAYS FROM BCS_ATTD_COMPOFF WHERE ID = TO_NUMBER(:p_co)),
                    STATUS = 'A', CHG_ON = SYSDATE, CHG_BY = :p_by
              WHERE ID = TO_NUMBER(:p_id)",
            $b
        );
    } else {
        $b = [':p_emp' => $employee['code'], ':p_lve' => $lve, ':p_y' => substr($co['CO_ISO'], 0, 4), ':p_co' => $id, ':p_by' => $by];
        eppItemExec(
            "INSERT INTO BCS_LEAVE_BALANCE (ID, EMP_CODE, LVE_CODE, EFF_DATE, UPTO_DATE, EXP_DATE, AVAIL_DAYS, CONS_DAYS, ENCH_DAYS,
                    BAL_DAYS, PREV_BAL, ENCASHABLE, CONV_DAYS, CHG_ON, CHG_BY, STATUS)
             SELECT NULL, :p_emp, :p_lve, TO_DATE(:p_y || '-01-01', 'YYYY-MM-DD'), TO_DATE(:p_y || '-12-31', 'YYYY-MM-DD'),
                    TO_DATE(:p_y || '-12-31', 'YYYY-MM-DD'), NO_DAYS, 0, 0, NO_DAYS, 0, '0', 0, SYSDATE, :p_by, 'A'
               FROM BCS_ATTD_COMPOFF WHERE ID = TO_NUMBER(:p_co)",
            $b
        );
    }

    $ab = [':p_id' => $id, ':p_by' => mb_substr(mb_strtoupper($empCode), 0, 10)];
    $n = eppItemExec(
        "UPDATE BCS_ATTD_COMPOFF SET STATUS = 'A', AUTH_ON = SYSDATE, AUTH_BY = :p_by WHERE ID = TO_NUMBER(:p_id) AND STATUS = 'N'",
        $ab
    );
    if ($n !== 1) {
        throw new RuntimeException("comp off {$id} not updated");
    }
    oci_commit($sql___func___con);

    apiResponse(true, "Comp off authorized: " . eppAttDays($days) . " day(s) added to the {$lve} balance.", eppCoEmployeeData($empCode, $employee));
} catch (Throwable $e) {
    oci_rollback($sql___func___con);
    error_log("confirmCompOff: " . $e->getMessage());
    apiResponse(false, "Unable to authorize the comp off. Nothing was changed.", null, 500);
}
