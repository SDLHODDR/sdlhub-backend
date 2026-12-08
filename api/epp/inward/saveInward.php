<?php
/*
 * Inward: add or change an inward, with new documents.
 * Request:  POST multipart { id ('' = new), date, refNo, mode, thru, from, to, place, subject,
 *                            remarks, documents[] }
 * Response: { record } the inward as saved (as getInwardList rows); field errors in errors.
 * Required: date (not in the future), mode, from, to, subject. Text is saved in capitals.
 * Documents are added to the inward's documents (remove one with deleteInwardDoc.php).
 */

require_once __DIR__ . "/inwardCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}
eppInwStopIfPostTooBig();
$site = eppInwSite();

$in = $_POST;
$id = trim((string)($in['id'] ?? ''));
if ($id !== '' && !ctype_digit($id)) {
    apiResponse(false, "Invalid request.", null, 400);
}
$date = eppInwDate($in['date'] ?? '');
$f = [];
foreach (['refNo', 'from', 'place', 'subject', 'remarks'] as $k) {
    $f[$k] = eppInwText($in[$k] ?? '');
}
$mode = eppInwText($in['mode'] ?? '');
$thru = eppInwText($in['thru'] ?? '');
$to = trim((string)($in['to'] ?? ''));

$errors = [];
if ($date === '') {
    $errors['date'] = "Please select the date.";
} elseif ($date > date('Y-m-d')) {
    $errors['date'] = "The date can't be in the future.";
}
if ($mode === '') {
    $errors['mode'] = "Please select the mode.";
}
$labels = ['refNo' => 'Reference no', 'from' => 'From', 'place' => 'Place', 'subject' => 'Subject', 'remarks' => 'Remark'];
foreach ($labels as $k => $label) {
    if ($f[$k] === '' && in_array($k, ['from', 'subject'], true)) {
        $errors[$k] = $k === 'from' ? "Please enter whom it is from." : "Please enter the subject.";
    } elseif (mb_strlen($f[$k]) > EPP_INW_MAX[$k]) {
        $errors[$k] = "{$label} can be at most " . EPP_INW_MAX[$k] . " characters.";
    }
}
if ($to === '' || strlen($to) > 100) {
    $errors['to'] = "Please select whom it is for.";
}
if ($errors) {
    apiResponse(false, reset($errors), null, 400, $errors);
}
$docs = eppInwUploadedDocuments();

$by = mb_substr(mb_strtoupper($empCode), 0, 10);
$stored = [];
try {
    $current = null;
    if ($id !== '') {
        $current = eppInwGet($id);
        if (!$current) {
            eppInwFail("This inward is no longer there. Please reload.", [], 404);
        }
        multiRec("SELECT ID FROM BCS_INWARD WHERE ID = TO_NUMBER(:p_id) FOR UPDATE", [':p_id' => $id]);
    }
    // Lists: an unchanged value of an old inward stays valid even if no longer listed.
    if (!($current && $current['mode'] === $mode) && !in_array($mode, array_column(eppInwModes(), 'value'), true)) {
        eppInwFail("Please select a mode from the list.", ['mode' => "Please select a mode from the list."]);
    }
    if ($thru !== '' && !($current && $current['thru'] === $thru) && !in_array($thru, array_column(eppInwThrus(), 'value'), true)) {
        eppInwFail("Please select from the list.", ['thru' => "Please select from the list."]);
    }
    if (!($current && $current['to'] === $to) && !eppInwToValid($to)) {
        eppInwFail("Please select an active employee.", ['to' => "Please select an active employee."]);
    }

    $null = fn($v) => $v === '' ? null : $v;
    $b = [
        ':p_dt'   => $date,
        ':p_ref'  => $null($f['refNo']),
        ':p_mode' => $mode,
        ':p_thru' => $null($thru),
        ':p_from' => $f['from'],
        ':p_place' => $null($f['place']),
        ':p_rem'  => $null($f['remarks']),
        ':p_by'   => $by,
    ];
    if ($id !== '') {
        $b[':p_id'] = $id;
        eppItemExec(
            "UPDATE BCS_INWARD
                SET ASON_DATE = TO_DATE(:p_dt, 'YYYY-MM-DD'), REF_NO = :p_ref, IOMOD_DESC = :p_mode, INWARD_THRU = :p_thru,
                    INWARD_FROM = :p_from, PLACE = :p_place, REMARKS = :p_rem, CHG_ON = SYSDATE, CHG_BY = :p_by
              WHERE ID = TO_NUMBER(:p_id) AND STATUS = 'A'",
            $b
        );
        $d = [':p_id' => $id, ':p_sub' => $f['subject'], ':p_to' => $to];
        $n = eppItemExec("UPDATE BCS_INWARD_DET SET INWARD_SUB = :p_sub, INWARD_TO = :p_to WHERE INWARD_ID = TO_NUMBER(:p_id)", $d);
        if ($n === 0) {
            eppItemExec("INSERT INTO BCS_INWARD_DET (INWARD_ID, INWARD_SUB, INWARD_TO) VALUES (TO_NUMBER(:p_id), :p_sub, :p_to)", $d);
        }
        $saved = $id;
    } else {
        $b += [':p_site' => $site, ':p_new' => ''];
        $stmt = oci_parse(
            $sql___func___con,
            "INSERT INTO BCS_INWARD (ASON_DATE, REF_NO, IOMOD_DESC, INWARD_THRU, INWARD_FROM, PLACE, REMARKS, CHG_ON, CHG_BY, SITE_CODE, STATUS)
             VALUES (TO_DATE(:p_dt, 'YYYY-MM-DD'), :p_ref, :p_mode, :p_thru, :p_from, :p_place, :p_rem, SYSDATE, :p_by, :p_site, 'A')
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
        $d = [':p_id' => $saved, ':p_sub' => $f['subject'], ':p_to' => $to];
        eppItemExec("INSERT INTO BCS_INWARD_DET (INWARD_ID, INWARD_SUB, INWARD_TO) VALUES (TO_NUMBER(:p_id), :p_sub, :p_to)", $d);
    }
    eppInwStoreDocuments($docs, $saved, $stored);
    oci_commit($sql___func___con);

    apiResponse(true, $id !== '' ? "Inward updated." : "Inward saved.", ['record' => eppInwGet($saved)]);
} catch (Throwable $e) {
    oci_rollback($sql___func___con);
    eppInwDeleteStored($stored);
    error_log("saveInward: " . $e->getMessage());
    apiResponse(false, "Unable to save the inward. Nothing was changed.", null, 500);
}
