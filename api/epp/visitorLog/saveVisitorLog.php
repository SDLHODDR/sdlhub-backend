<?php
/*
 * Visitor Log: add or change a visit at the EPP site.
 * Request:  POST { id ('' = new), date, inTime, outTime ('' = still in), visitorName,
 *                  compName, contactNo, meetTo, purpose }
 * Response: { date, rows, dates, saved: id }; field errors in errors.
 * Required: date (not in the future), in time, visitor name, contact, to meet, purpose.
 */

require_once __DIR__ . "/visitorLogCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}
[$site, $fr, $to] = eppVlContext();

$id = trim((string)($data['id'] ?? ''));
if ($id !== '' && !ctype_digit($id)) {
    apiResponse(false, "Invalid request.", null, 400);
}
$date = eppVlDate($data['date'] ?? '');
$inRaw = trim((string)($data['inTime'] ?? ''));
$outRaw = trim((string)($data['outTime'] ?? ''));
$inTime = eppVlTime($inRaw);
$outTime = eppVlTime($outRaw);
$f = [
    'visitorName' => eppVlText($data['visitorName'] ?? ''),
    'compName'    => eppVlText($data['compName'] ?? ''),
    'contactNo'   => eppVlText($data['contactNo'] ?? ''),
    'purpose'     => eppVlText($data['purpose'] ?? ''),
];
$meetTo = trim((string)($data['meetTo'] ?? ''));

$errors = [];
if ($date === '') {
    $errors['date'] = "Please select the date.";
} elseif ($date > date('Y-m-d')) {
    $errors['date'] = "The date can't be in the future.";
}
if ($inTime === '') {
    $errors['inTime'] = $inRaw === '' ? "Please select the in time." : "Please select a valid in time.";
}
if ($outRaw !== '' && $outTime === '') {
    $errors['outTime'] = "Please select a valid out time.";
} elseif ($outTime !== '' && $inTime !== '' && $outTime <= $inTime) {
    $errors['outTime'] = "Out time must be after the in time.";
}
$labels = ['visitorName' => 'visitor name', 'compName' => 'company name', 'contactNo' => 'contact', 'purpose' => 'purpose'];
foreach ($labels as $k => $label) {
    if ($f[$k] === '' && $k !== 'compName') {
        $errors[$k] = "Please enter the {$label}.";
    } elseif (mb_strlen($f[$k]) > EPP_VL_TEXT_MAX) {
        $errors[$k] = ucfirst($label) . " can be at most " . EPP_VL_TEXT_MAX . " characters.";
    }
}
if ($meetTo === '') {
    $errors['meetTo'] = "Please select whom the visitor meets.";
} elseif (strlen($meetTo) > 100) {
    $errors['meetTo'] = "Please select whom the visitor meets.";
}
if ($errors) {
    apiResponse(false, reset($errors), null, 400, $errors);
}

$by = mb_substr(mb_strtoupper($empCode), 0, 10);
try {
    // An unchanged "To Meet" of an old visit stays valid even if the employee has left.
    $current = $id !== '' ? eppVlLockVisit($id, $site) : null;
    if (!($current && $current['meetTo'] === $meetTo) && !eppVlMeetValid($meetTo)) {
        $msg = "Please select an active employee to meet.";
        eppVlFail($msg, ['meetTo' => $msg]);
    }

    $b = [
        ':p_dt'   => $date,
        ':p_in'   => $inTime,
        ':p_out'  => $outTime === '' ? null : $outTime,
        ':p_name' => $f['visitorName'],
        ':p_comp' => $f['compName'] === '' ? null : $f['compName'],
        ':p_cont' => $f['contactNo'],
        ':p_meet' => $meetTo,
        ':p_purp' => $f['purpose'],
        ':p_by'   => $by,
        ':p_site' => $site,
    ];
    $inSql = "TO_DATE(:p_dt || ' ' || :p_in, 'YYYY-MM-DD HH24:MI')";
    $outSql = "CASE WHEN :p_out IS NULL THEN NULL ELSE TO_DATE(:p_dt || ' ' || :p_out, 'YYYY-MM-DD HH24:MI') END";

    if ($id !== '') {
        $b[':p_id'] = $id;
        eppItemExec(
            "UPDATE BCS_VISITORS_LOG
                SET ASON_DATE = TO_DATE(:p_dt, 'YYYY-MM-DD'), IN_TIME = {$inSql}, OUT_TIME = {$outSql},
                    VISITER_NAME = :p_name, COMP_NAME = :p_comp, CONTACT_NO = :p_cont, MEET_TO = :p_meet,
                    PURPOSE = :p_purp, CHG_ON = SYSDATE, CHG_BY = :p_by
              WHERE ID = TO_NUMBER(:p_id) AND SITE_CODE = :p_site",
            $b
        );
        $saved = $id;
    } else {
        $b[':p_new'] = '';
        $stmt = oci_parse(
            $sql___func___con,
            "INSERT INTO BCS_VISITORS_LOG
                (ASON_DATE, IN_TIME, OUT_TIME, VISITER_NAME, COMP_NAME, CONTACT_NO, MEET_TO, PURPOSE, SITE_CODE, CHG_ON, CHG_BY)
             VALUES
                (TO_DATE(:p_dt, 'YYYY-MM-DD'), {$inSql}, {$outSql}, :p_name, :p_comp, :p_cont, :p_meet, :p_purp, :p_site, SYSDATE, :p_by)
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

    apiResponse(true, $id !== '' ? "Visit updated." : "Visit saved.", eppVlData($site, $fr, $to, $date) + ['saved' => $saved]);
} catch (Throwable $e) {
    oci_rollback($sql___func___con);
    error_log("saveVisitorLog: " . $e->getMessage());
    apiResponse(false, "Unable to save the visit. Nothing was changed.", null, 500);
}
