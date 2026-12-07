<?php
/*
 * Regularize popup: Save (old attendance_sv.php?saveRegularize).
 * Request:  POST { screen, emp, date (the day clicked), fr, to, regType, attdType (H|F|R), totTime "HH:MM", remarks }
 * Response: { message }; field errors in errors.
 *
 * Stops when the day is already regularized (delete it first, as the old popup had no Save then),
 * when leave covers it (a full day, or a half day with a full-day regularization), or when
 * attendance already covers it (unless the employee is on overtime, COFF_OT_FLAG 'O').
 * In one transaction, with the employee locked, for each day: a regularization row (A); a
 * late-coming (LT) leave of the day is undone (its balance given back); the day's attendance
 * is marked present (P) with the work days (half day adds 0.5) and linked to the row. For
 * overtime employees regularized as outdoor (O), the total time becomes the work / OT hours.
 * Changed from the old page: each day's attendance is linked to its own regularization (the old
 * page linked all to the first, so deleting a later day left its attendance behind), and the
 * leave check really stops the save (the old page showed the message but saved anyway).
 */

require_once __DIR__ . "/attendancePopupCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}
$screen = eppAttPopupScreen($empCode, $data);
$employee = eppDaEditableEmployee($empCode, trim((string)($data['emp'] ?? '')), $screen === 'fieldleave');
$emp = $employee['code'];

$date = eppAttDate($data['date'] ?? '');
$fr = eppAttDate($data['fr'] ?? '');
$to = eppAttDate($data['to'] ?? '');
$regType = trim((string)($data['regType'] ?? ''));
$attdType = (string)($data['attdType'] ?? '');
$totTime = trim((string)($data['totTime'] ?? ''));
$remarks = trim(preg_replace('/\s+/u', ' ', (string)($data['remarks'] ?? '')));
$ot = $employee['otFlag'] === 'O';

$errors = [];
if ($fr === '') {
    $errors['fr'] = "Please select the from date.";
}
if ($to === '') {
    $errors['to'] = "Please select the to date.";
} elseif ($fr !== '' && $to < $fr) {
    $errors['to'] = "To date can't be before the from date.";
}
$types = array_map(fn($x) => trim((string)$x['REG_CODE']), multiRec("SELECT REG_CODE FROM BCS_ATTD_REG_TYPE") ?: []);
if ($regType === '' || !in_array($regType, $types, true)) {
    $errors['regType'] = "Please select the type.";
}
if (!in_array($attdType, ['H', 'F', 'R'], true)) {
    $errors['attdType'] = "Please select the day.";
} elseif ($attdType === 'H' && $fr !== '' && $to !== '' && $fr !== $to) {
    $errors['attdType'] = "More than one day: half day isn't possible.";
}
if ($totTime !== '' && !preg_match('/^\d{2}:[0-5]\d$/', $totTime)) {
    $errors['totTime'] = "Enter the time as HH:MM.";
}
if ($remarks === '') {
    $errors['remarks'] = "Please enter the description.";
} elseif (mb_strlen($remarks) > 100) {
    $errors['remarks'] = "Description can be at most 100 characters.";
}
if ($errors) {
    apiResponse(false, reset($errors), null, 400, $errors);
}
$by = mb_substr(mb_strtoupper($empCode), 0, 10);
$range = [':p_emp' => $emp, ':p_fr' => $fr, ':p_to' => $to];

try {
    eppApLockEmployee($emp);

    $done = multiRec(
        "SELECT TO_CHAR(ATTD_DATE, 'YYYY-MM-DD') AS DT FROM BCS_ATTD_REGULARIZE
          WHERE EMP_CODE = :p_emp AND ATTD_DATE BETWEEN TO_DATE(:p_fr, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD') AND ROWNUM = 1",
        $range
    );
    if (!empty($done)) {
        eppApFail(eppApShow($done[0]['DT']) . " is already regularized. Delete it first.", ['fr' => eppApShow($done[0]['DT']) . " is already regularized."], 409);
    }

    $lv = multiRec(
        "SELECT LVE_TYPE, NVL(NO_DAYS, 0) AS NO_DAYS FROM BCS_EMP_LEAVES
          WHERE EMP_CODE = :p_emp AND LVE_DATE_FR BETWEEN TO_DATE(:p_fr, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD') AND ROWNUM = 1",
        $range
    );
    if (!empty($lv) && trim((string)$lv[0]['LVE_TYPE']) !== 'LT') {
        $n = (float)$lv[0]['NO_DAYS'];
        if ($n == 1 || ($n == 0.5 && $attdType === 'F')) {
            eppApFail(($n == 1 ? 'Full' : 'Half') . " day leave exists on these dates.", ['fr' => ($n == 1 ? 'Full' : 'Half') . " day leave exists."], 409);
        }
    }

    $reg = multiRec(
        "SELECT NVL(WORK_DAYS, 0) AS WORK_DAYS, SHIFT, TO_CHAR(IN_TIME, 'HH24:MI') AS IN_TIME, TO_CHAR(OUT_TIME, 'HH24:MI') AS OUT_TIME
           FROM BCS_ATTD_REG WHERE EMP_CODE = :p_emp AND ATTD_DATE BETWEEN TO_DATE(:p_fr, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD') AND ROWNUM = 1",
        $range
    );
    $wd = (float)($reg[0]['WORK_DAYS'] ?? 0);
    if (!$ot && !empty($reg) && (($wd >= 0.5 && $attdType === 'F') || ($wd == 1 && $attdType === 'H'))) {
        $msg = "Attendance exists. In time: {$reg[0]['IN_TIME']}, out time: {$reg[0]['OUT_TIME']}.";
        eppApFail($msg, ['fr' => $msg], 409);
    }
    $shift = trim((string)($reg[0]['SHIFT'] ?? '')) ?: $employee['workShift'];

    foreach (eppDaDates($fr, $to) as $d) {
        $ib = [':p_emp' => $emp, ':p_dt' => $d, ':p_rt' => $regType, ':p_at' => $attdType, ':p_rem' => $remarks, ':p_by' => $by, ':p_new' => ''];
        $stmt = oci_parse(
            $sql___func___con,
            "INSERT INTO BCS_ATTD_REGULARIZE (ID, EMP_CODE, ATTD_DATE, TIME_FR, TIME_TO, REG_TYPE, ATTD_TYPE, REMARKS, STATUS, CHG_ON, CHG_BY)
             VALUES (NULL, :p_emp, TO_DATE(:p_dt, 'YYYY-MM-DD'), TO_DATE(:p_dt, 'YYYY-MM-DD'), TO_DATE(:p_dt, 'YYYY-MM-DD'),
                     :p_rt, :p_at, :p_rem, 'A', SYSDATE, :p_by)
             RETURNING ID INTO :p_new"
        );
        foreach ($ib as $k => $v) {
            oci_bind_by_name($stmt, $k, $ib[$k], $k === ':p_new' ? 20 : -1);
        }
        if (!@oci_execute($stmt, OCI_NO_AUTO_COMMIT)) {
            $m = oci_error($stmt)['message'] ?? 'insert failed';
            oci_free_statement($stmt);
            throw new RuntimeException($m);
        }
        oci_free_statement($stmt);
        $rid = (string)$ib[':p_new'];

        // A late-coming (LT) leave of the day is undone.
        $lt = multiRec(
            "SELECT ID, LVE_CODE, LVE_TYPE, STATUS, NVL(NO_DAYS, 0) AS NO_DAYS FROM BCS_EMP_LEAVES
              WHERE EMP_CODE = :p_emp AND LVE_DATE_FR = TO_DATE(:p_dt, 'YYYY-MM-DD') ORDER BY ID",
            [':p_emp' => $emp, ':p_dt' => $d]
        );
        if (!empty($lt) && trim((string)$lt[0]['LVE_TYPE']) === 'LT') {
            if (trim((string)$lt[0]['STATUS']) === 'A') {
                eppApConsume($emp, (string)$lt[0]['LVE_CODE'], $d, -(float)$lt[0]['NO_DAYS']);
            }
            $db = [':p_id' => (string)$lt[0]['ID']];
            eppItemExec("DELETE FROM BCS_EMP_LEAVES WHERE ID = TO_NUMBER(:p_id)", $db);
        }

        $day = multiRec(
            "SELECT ID, NVL(WORK_DAYS, 0) AS WORK_DAYS FROM BCS_ATTD_REG
              WHERE EMP_CODE = :p_emp AND ATTD_DATE = TO_DATE(:p_dt, 'YYYY-MM-DD') AND ROWNUM = 1",
            [':p_emp' => $emp, ':p_dt' => $d]
        );
        $half = $attdType === 'H';
        if (!empty($day)) {
            $w = (float)$day[0]['WORK_DAYS'];
            $wday = $w;
            if ($w < 1 && $half) {
                $wday = $w + 0.5;
            }
            if ($w == 0) {
                $wday = $half ? 0.5 : 1;
            }
            $ub = [':p_shift' => $shift, ':p_w' => (string)$wday, ':p_rid' => $rid, ':p_id' => (string)$day[0]['ID']];
            eppItemExec(
                "UPDATE BCS_ATTD_REG SET SHIFT = :p_shift, STATUS = 'P', WORK_DAYS = " . eppItemNumSql(':p_w') . ", REG_ID = TO_NUMBER(:p_rid)
                  WHERE ID = TO_NUMBER(:p_id)",
                $ub
            );
            $attId = (string)$day[0]['ID'];
        } else {
            $ab = [
                ':p_emp' => $emp, ':p_dt' => $d, ':p_shift' => $shift, ':p_w' => $half ? '0.5' : '1',
                ':p_by' => mb_substr($by, 0, 15), ':p_rid' => $rid,
            ];
            eppItemExec(
                "INSERT INTO BCS_ATTD_REG (EMP_CODE, ATTD_DATE, SHIFT, STATUS, WORK_DAYS, CHG_ON, CHG_BY, REG_ID)
                 VALUES (:p_emp, TO_DATE(:p_dt, 'YYYY-MM-DD'), :p_shift, 'P', " . eppItemNumSql(':p_w') . ", SYSDATE, :p_by, TO_NUMBER(:p_rid))",
                $ab
            );
            $attId = '';
        }

        if ($ot && $regType === 'O' && $totTime !== '') {
            $hours = str_replace(':', '.', $totTime);
            $ob = [':p_emp' => $emp, ':p_dt' => $d, ':p_h' => $hours, ':p_half' => $half ? '1' : '0'];
            eppItemExec(
                "UPDATE BCS_ATTD_REG SET WORK_HOUR = " . eppItemNumSql(':p_h') . ", OT_HOUR = " . eppItemNumSql(':p_h') . ",
                        WORK_DAYS = CASE WHEN NVL(WORK_DAYS, 0) < 1 AND :p_half = '1' THEN NVL(WORK_DAYS, 0) + 0.5 ELSE WORK_DAYS END
                  WHERE EMP_CODE = :p_emp AND ATTD_DATE = TO_DATE(:p_dt, 'YYYY-MM-DD')",
                $ob
            );
        }
    }
    oci_commit($sql___func___con);
    apiResponse(true, "Regularized " . count(eppDaDates($fr, $to)) . " day(s).");
} catch (Throwable $e) {
    oci_rollback($sql___func___con);
    error_log("saveAttendanceRegularize: " . $e->getMessage());
    apiResponse(false, "Unable to save the regularization. Nothing was changed.", null, 500);
}
