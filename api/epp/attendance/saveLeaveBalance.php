<?php
/*
 * Leave Balance: add or change one balance.
 * Request:  POST { id ('' = new), emp, lveCode (new only), availDays, effDate, uptoDate }
 * Response: the employee's page data {employee, rows, taskId, saved: id}; field errors in errors.
 *
 * New: no other balance of the leave may cover the from or upto date ("already exist", as before).
 * Change: only while nothing was consumed; the balance becomes the available days again.
 */

require_once __DIR__ . "/leaveBalanceCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}
eppAttAccess($empCode, 'leave_balance');

$id = trim((string)($data['id'] ?? ''));
$emp = trim((string)($data['emp'] ?? ''));
$lveCode = trim((string)($data['lveCode'] ?? ''));
$avail = trim(str_replace(',', '.', (string)($data['availDays'] ?? '')));
$eff = eppAttDate($data['effDate'] ?? '');
$upto = eppAttDate($data['uptoDate'] ?? '');

if ($id !== '' && !ctype_digit($id)) {
    apiResponse(false, "Invalid request.", null, 400);
}
$employee = eppAttEmployee($empCode, $emp, true);
if (!$employee) {
    apiResponse(false, "Please select an employee paid at one of your sites.", null, 400, ['emp' => "Please select the employee."]);
}

$errors = [];
if ($id === '') {
    if ($lveCode === '') {
        $errors['lveCode'] = "Please select the leave code.";
    } elseif (!in_array($lveCode, array_column(eppLbLeaveCodes(), 'value'), true)) {
        $errors['lveCode'] = "This leave code isn't set up for your company.";
    }
}
if ($avail === '') {
    $errors['availDays'] = "Please enter the available days.";
} elseif (($e = eppItemNumError($avail, [6, 1], 'available days')) !== '') {
    $errors['availDays'] = $e;
}
if ($eff === '') {
    $errors['effDate'] = "Please select the effective date.";
}
if ($upto === '') {
    $errors['uptoDate'] = "Please select the effective upto date.";
} elseif ($eff !== '' && $upto < $eff) {
    $errors['uptoDate'] = "Effective upto can't be before the effective date.";
}
if ($errors) {
    apiResponse(false, reset($errors), null, 400, $errors);
}

$by = mb_substr(mb_strtoupper($empCode), 0, 10);
try {
    if ($id !== '') {
        // Lock the row: it must be the employee's, with nothing consumed.
        $lb = [':p_id' => $id, ':p_emp' => $employee['code']];
        $row = multiRec(
            "SELECT LVE_CODE, NVL(CONS_DAYS, 0) AS CONS FROM BCS_LEAVE_BALANCE WHERE ID = TO_NUMBER(:p_id) AND EMP_CODE = :p_emp FOR UPDATE",
            $lb
        );
        if (empty($row)) {
            eppAttFail("This balance no longer exists. Please reload.", [], 404);
        }
        if ((float)$row[0]['CONS'] != 0) {
            eppAttFail("Leave was already taken from this balance: it can't be changed.", [], 409);
        }
        $lveCode = trim((string)$row[0]['LVE_CODE']);
    }

    // No other balance of the leave may cover the dates.
    $ob = [':p_emp' => $employee['code'], ':p_lve' => $lveCode, ':p_eff' => $eff, ':p_upto' => $upto, ':p_id' => $id];
    $overlap = multiRec(
        "SELECT TO_CHAR(EFF_DATE, 'DD-Mon-YYYY') AS F, TO_CHAR(UPTO_DATE, 'DD-Mon-YYYY') AS T FROM BCS_LEAVE_BALANCE
          WHERE EMP_CODE = :p_emp AND LVE_CODE = :p_lve AND (:p_id IS NULL OR ID <> TO_NUMBER(:p_id))
            AND (TO_DATE(:p_eff, 'YYYY-MM-DD') BETWEEN EFF_DATE AND UPTO_DATE OR TO_DATE(:p_upto, 'YYYY-MM-DD') BETWEEN EFF_DATE AND UPTO_DATE)
            AND ROWNUM = 1",
        $ob
    );
    if (!empty($overlap)) {
        $msg = "A {$lveCode} balance from {$overlap[0]['F']} to {$overlap[0]['T']} already exists.";
        eppAttFail($msg, ['effDate' => $msg]);
    }

    $b = [':p_eff' => $eff, ':p_upto' => $upto, ':p_avail' => $avail, ':p_by' => $by];
    if ($id !== '') {
        $b[':p_id'] = $id;
        eppItemExec(
            "UPDATE BCS_LEAVE_BALANCE SET EFF_DATE = TO_DATE(:p_eff, 'YYYY-MM-DD'), UPTO_DATE = TO_DATE(:p_upto, 'YYYY-MM-DD'),
                    AVAIL_DAYS = " . eppItemNumSql(':p_avail') . ", BAL_DAYS = " . eppItemNumSql(':p_avail') . ",
                    STATUS = 'A', CHG_ON = SYSDATE, CHG_BY = :p_by
              WHERE ID = TO_NUMBER(:p_id)",
            $b
        );
        $saved = $id;
    } else {
        $b += [':p_emp' => $employee['code'], ':p_lve' => $lveCode, ':p_new' => ''];
        global $sql___func___con;
        $stmt = oci_parse(
            $sql___func___con,
            "INSERT INTO BCS_LEAVE_BALANCE (ID, EMP_CODE, LVE_CODE, EFF_DATE, UPTO_DATE, AVAIL_DAYS, CONS_DAYS, BAL_DAYS, ENCH_DAYS,
                    PREV_BAL, ENCASHABLE, ACCT_PRD, CONV_DAYS, STATUS, CHG_ON, CHG_BY)
             VALUES (NULL, :p_emp, :p_lve, TO_DATE(:p_eff, 'YYYY-MM-DD'), TO_DATE(:p_upto, 'YYYY-MM-DD'), " . eppItemNumSql(':p_avail') . ", 0,
                    " . eppItemNumSql(':p_avail') . ", 0, 0, '0', SUBSTR(:p_upto, 1, 4), 0, 'A', SYSDATE, :p_by)
             RETURNING ID INTO :p_new"
        );
        foreach ($b as $k => $v) {
            oci_bind_by_name($stmt, $k, $b[$k], $k === ':p_new' ? 20 : -1);
        }
        if (!@oci_execute($stmt, OCI_NO_AUTO_COMMIT)) {
            $err = oci_error($stmt)['message'] ?? 'insert failed';
            oci_free_statement($stmt);
            throw new RuntimeException($err);
        }
        oci_free_statement($stmt);
        $saved = (string)$b[':p_new'];
    }
    oci_commit($sql___func___con);

    apiResponse(true, $id !== '' ? "Leave balance updated." : "Leave balance added.", eppLbEmployeeData($employee) + ['saved' => $saved]);
} catch (Throwable $e) {
    oci_rollback($sql___func___con);
    error_log("saveLeaveBalance: " . $e->getMessage());
    apiResponse(false, "Unable to save the leave balance. Nothing was changed.", null, 500);
}
