<?php
/*
 * Visitor Log: the visitor's in / out time (old "Set Visitor Out Time" popup).
 * Request:  POST { id, inTime, outTime ('' = keep it empty) }  or  POST { id, clear: true }
 *           clear removes the out time (the visitor is shown as still in).
 * Response: { date, rows, dates }; field errors in errors.
 * Both times are on the visit's date; the out time must be after the in time.
 */

require_once __DIR__ . "/visitorLogCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}
[$site, $fr, $to] = eppVlContext();

$id = trim((string)($data['id'] ?? ''));
if ($id === '' || !ctype_digit($id)) {
    apiResponse(false, "Invalid request.", null, 400);
}
$clear = !empty($data['clear']);
$inRaw = trim((string)($data['inTime'] ?? ''));
$outRaw = trim((string)($data['outTime'] ?? ''));
$inTime = eppVlTime($inRaw);
$outTime = eppVlTime($outRaw);

if (!$clear) {
    $errors = [];
    if ($inTime === '') {
        $errors['inTime'] = $inRaw === '' ? "Please select the in time." : "Please select a valid in time.";
    }
    if ($outRaw !== '' && $outTime === '') {
        $errors['outTime'] = "Please select a valid out time.";
    } elseif ($outTime !== '' && $inTime !== '' && $outTime <= $inTime) {
        $errors['outTime'] = "Out time must be after the in time.";
    }
    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }
}

$by = mb_substr(mb_strtoupper($empCode), 0, 10);
try {
    $visit = eppVlLockVisit($id, $site);
    $b = [':p_id' => $id, ':p_site' => $site, ':p_by' => $by];
    if ($clear) {
        eppItemExec(
            "UPDATE BCS_VISITORS_LOG SET OUT_TIME = NULL, CHG_ON = SYSDATE, CHG_BY = :p_by
              WHERE ID = TO_NUMBER(:p_id) AND SITE_CODE = :p_site",
            $b
        );
        $msg = "Out time removed.";
    } else {
        $b += [':p_dt' => $visit['date'], ':p_in' => $inTime, ':p_out' => $outTime === '' ? null : $outTime];
        eppItemExec(
            "UPDATE BCS_VISITORS_LOG
                SET IN_TIME = TO_DATE(:p_dt || ' ' || :p_in, 'YYYY-MM-DD HH24:MI'),
                    OUT_TIME = CASE WHEN :p_out IS NULL THEN NULL ELSE TO_DATE(:p_dt || ' ' || :p_out, 'YYYY-MM-DD HH24:MI') END,
                    CHG_ON = SYSDATE, CHG_BY = :p_by
              WHERE ID = TO_NUMBER(:p_id) AND SITE_CODE = :p_site",
            $b
        );
        $msg = $outTime !== '' ? "Out time saved." : "In time saved.";
    }
    oci_commit($sql___func___con);

    apiResponse(true, $msg, eppVlData($site, $fr, $to, $visit['date']));
} catch (Throwable $e) {
    oci_rollback($sql___func___con);
    error_log("saveVisitorOut: " . $e->getMessage());
    apiResponse(false, "Unable to save the time. Nothing was changed.", null, 500);
}
