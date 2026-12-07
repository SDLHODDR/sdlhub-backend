<?php
/*
 * Tour popup: Save (old attendance_sv.php?tourRegularize).
 * Request:  POST { screen, emp, fr, to, remarks }
 * Response: { message }; field errors in errors.
 *
 * Stops when a tour of the employee already covers the from or to date. In one transaction,
 * with the employee locked, for each day: a tour row (A), a transit regularization (T,
 * 09:00 - 18:00) and the day's attendance marked present for a full day.
 * Changed from the old page: an existing attendance row is marked present (the old page meant
 * to also clear its in / out time but updated a wrong row); its punches are kept.
 */

require_once __DIR__ . "/attendancePopupCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}
$screen = eppAttPopupScreen($empCode, $data);
$employee = eppDaEditableEmployee($empCode, trim((string)($data['emp'] ?? '')), $screen === 'fieldleave');
$emp = $employee['code'];
$fr = eppAttDate($data['fr'] ?? '');
$to = eppAttDate($data['to'] ?? '');
$remarks = trim(preg_replace('/\s+/u', ' ', (string)($data['remarks'] ?? '')));

$errors = [];
if ($fr === '') {
    $errors['fr'] = "Please select the from date.";
}
if ($to === '') {
    $errors['to'] = "Please select the to date.";
} elseif ($fr !== '' && $to < $fr) {
    $errors['to'] = "To date can't be before the from date.";
}
if ($remarks === '') {
    $errors['remarks'] = "Please enter the remark.";
} elseif (mb_strlen($remarks) > 100) {
    $errors['remarks'] = "Remark can be at most 100 characters.";
}
if ($errors) {
    apiResponse(false, reset($errors), null, 400, $errors);
}
$by = mb_substr(mb_strtoupper($empCode), 0, 6);

try {
    eppApLockEmployee($emp);
    $dup = multiRec(
        "SELECT TO_CHAR(FROM_DATE, 'YYYY-MM-DD') AS F FROM BCS_ATTD_REGULARIZE_TOUR
          WHERE EMP_CODE = :p_emp
            AND (TO_DATE(:p_fr, 'YYYY-MM-DD') BETWEEN FROM_DATE AND TO_DATE OR TO_DATE(:p_to, 'YYYY-MM-DD') BETWEEN FROM_DATE AND TO_DATE)
            AND ROWNUM = 1",
        [':p_emp' => $emp, ':p_fr' => $fr, ':p_to' => $to]
    );
    if (!empty($dup)) {
        eppApFail("A tour already exists on " . eppApShow($dup[0]['F']) . ".", ['fr' => "A tour already exists on " . eppApShow($dup[0]['F']) . "."], 409);
    }

    foreach (eppDaDates($fr, $to) as $d) {
        $tb = [':p_emp' => $emp, ':p_dt' => $d, ':p_rem' => $remarks, ':p_by' => $by, ':p_new' => ''];
        $stmt = oci_parse(
            $sql___func___con,
            "INSERT INTO BCS_ATTD_REGULARIZE_TOUR (ID, EMP_CODE, FROM_DATE, TO_DATE, REMARKS, STATUS, CHG_NO, CHG_BY)
             VALUES (NULL, :p_emp, TO_DATE(:p_dt, 'YYYY-MM-DD'), TO_DATE(:p_dt, 'YYYY-MM-DD'), :p_rem, 'A', SYSDATE, :p_by)
             RETURNING ID INTO :p_new"
        );
        foreach ($tb as $k => $v) {
            oci_bind_by_name($stmt, $k, $tb[$k], $k === ':p_new' ? 20 : -1);
        }
        if (!@oci_execute($stmt, OCI_NO_AUTO_COMMIT)) {
            $m = oci_error($stmt)['message'] ?? 'insert failed';
            oci_free_statement($stmt);
            throw new RuntimeException($m);
        }
        oci_free_statement($stmt);
        $tid = (string)$tb[':p_new'];

        $rb = [':p_emp' => $emp, ':p_dt' => $d, ':p_by' => mb_substr(mb_strtoupper($empCode), 0, 10)];
        eppItemExec(
            "INSERT INTO BCS_ATTD_REGULARIZE (ID, EMP_CODE, ATTD_DATE, TIME_FR, TIME_TO, REG_TYPE, REMARKS, STATUS, CHG_ON, CHG_BY)
             VALUES (NULL, :p_emp, TO_DATE(:p_dt, 'YYYY-MM-DD'), TO_DATE(:p_dt || ' 09:00', 'YYYY-MM-DD HH24:MI'),
                     TO_DATE(:p_dt || ' 18:00', 'YYYY-MM-DD HH24:MI'), 'T', 'Tour Regularize', 'A', SYSDATE, :p_by)",
            $rb
        );

        $ab = [':p_emp' => $emp, ':p_dt' => $d];
        $n = eppItemExec(
            "UPDATE BCS_ATTD_REG SET STATUS = 'P' WHERE EMP_CODE = :p_emp AND ATTD_DATE = TO_DATE(:p_dt, 'YYYY-MM-DD')",
            $ab
        );
        if ($n === 0) {
            $ib = [':p_emp' => $emp, ':p_dt' => $d, ':p_by' => mb_substr(mb_strtoupper($empCode), 0, 15), ':p_tid' => $tid];
            eppItemExec(
                "INSERT INTO BCS_ATTD_REG (EMP_CODE, ATTD_DATE, STATUS, WORK_DAYS, CHG_ON, CHG_BY, REG_ID)
                 VALUES (:p_emp, TO_DATE(:p_dt, 'YYYY-MM-DD'), 'P', 1, SYSDATE, :p_by, TO_NUMBER(:p_tid))",
                $ib
            );
        }
    }
    oci_commit($sql___func___con);
    apiResponse(true, "Tour saved for " . count(eppDaDates($fr, $to)) . " day(s).");
} catch (Throwable $e) {
    oci_rollback($sql___func___con);
    error_log("saveAttendanceTour: " . $e->getMessage());
    apiResponse(false, "Unable to save the tour. Nothing was changed.", null, 500);
}
