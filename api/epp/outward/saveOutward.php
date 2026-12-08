<?php
/*
 * Outward: add or change an outward of the EPP site, with its receipt / delivery details and
 * new documents.
 * Request:  POST multipart { id ('' = new), date, docRef, dept, mode, thru, fromEmp, to, place,
 *                            subject, remarks, receiptNo, amount, dlvStatus, dlvDescr, documents[] }
 * Response: { record } the outward as saved (as getOutwardList rows); field errors in errors.
 * Required: date (not in the future), dept, mode, thru, fromEmp, to, place, subject (as the
 * old page). Reference no: one of BCS_OUTWARD_REF not used by another outward.
 * Text is saved in capitals. Documents are added (remove one with deleteOutwardDoc.php).
 */

require_once __DIR__ . "/outwardCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}
eppOutStopIfPostTooBig();
[$site] = eppOutContext();

$in = $_POST;
$id = trim((string)($in['id'] ?? ''));
if ($id !== '' && !ctype_digit($id)) {
    apiResponse(false, "Invalid request.", null, 400);
}
$date = eppOutDate($in['date'] ?? '');
$f = [];
foreach (['to', 'place', 'subject', 'remarks', 'receiptNo', 'dlvDescr', 'mode', 'thru'] as $k) {
    $f[$k] = eppOutText($in[$k] ?? '');
}
$docRef = trim((string)($in['docRef'] ?? ''));
$dept = trim((string)($in['dept'] ?? ''));
$fromEmp = trim((string)($in['fromEmp'] ?? ''));
$amount = trim((string)($in['amount'] ?? ''));
$dlvStatus = trim((string)($in['dlvStatus'] ?? ''));

$errors = [];
if ($date === '') {
    $errors['date'] = "Please select the date.";
} elseif ($date > date('Y-m-d')) {
    $errors['date'] = "The date can't be in the future.";
}
if (strlen($docRef) > 50) {
    $errors['docRef'] = "Please select a reference no from the list.";
}
if ($f['mode'] === '') {
    $errors['mode'] = "Please select the mode.";
}
if ($dept === '' || strlen($dept) > 5) {
    $errors['dept'] = "Please select the department.";
}
if ($fromEmp === '' || strlen($fromEmp) > 10) {
    $errors['fromEmp'] = "Please select the employee.";
}
if ($f['thru'] === '') {
    $errors['thru'] = "Please select through whom it is sent.";
}
$labels = [
    'to' => ['To', "Please enter whom it is sent to."],
    'place' => ['Place', "Please enter the place."],
    'subject' => ['Subject', "Please enter the subject."],
    'remarks' => ['Remark', null],
    'receiptNo' => ['Receipt', null],
    'dlvDescr' => ['Description', null],
];
foreach ($labels as $k => [$label, $required]) {
    if ($f[$k] === '' && $required) {
        $errors[$k] = $required;
    } elseif (mb_strlen($f[$k]) > EPP_OUT_MAX[$k]) {
        $errors[$k] = "{$label} can be at most " . EPP_OUT_MAX[$k] . " characters.";
    }
}
if ($amount === '') {
    $amount = '0';
}
if (!preg_match('/^\d+(\.\d{1,2})?$/', $amount)) {
    $errors['amount'] = "Please enter the amount as a number with at most 2 decimals.";
} elseif ((float)$amount > EPP_OUT_AMOUNT_MAX) {
    $errors['amount'] = "The amount is too large.";
}
if (!in_array($dlvStatus, array_column(EPP_OUT_STATUSES, 'value'), true)) {
    $errors['dlvStatus'] = "Please select the delivery status.";
}
if ($errors) {
    apiResponse(false, reset($errors), null, 400, $errors);
}
$docs = eppOutUploadedDocuments();

$by = mb_substr(mb_strtoupper($empCode), 0, 10);
$stored = [];
try {
    $current = null;
    if ($id !== '') {
        $current = eppOutGet($id, $site);
        if (!$current) {
            eppOutFail("This outward is no longer there. Please reload.", [], 404);
        }
        multiRec("SELECT ID FROM BCS_OUTWARD WHERE ID = TO_NUMBER(:p_id) FOR UPDATE", [':p_id' => $id]);
    }
    // Lists: an unchanged value of an old outward stays valid even if no longer listed.
    $same = fn($k, $v) => $current && $current[$k] === $v;
    if (!$same('mode', $f['mode']) && !in_array($f['mode'], array_column(eppOutModes(), 'value'), true)) {
        eppOutFail("Please select a mode from the list.", ['mode' => "Please select a mode from the list."]);
    }
    if (!$same('thru', $f['thru']) && !in_array($f['thru'], array_column(eppOutThrus(), 'value'), true)) {
        eppOutFail("Please select from the list.", ['thru' => "Please select from the list."]);
    }
    if (!$same('dept', $dept) && !in_array($dept, array_column(eppOutDepts(), 'value'), true)) {
        eppOutFail("Please select a department from the list.", ['dept' => "Please select a department from the list."]);
    }
    if (!$same('fromEmp', $fromEmp) && !eppOutEmpValid($fromEmp)) {
        eppOutFail("Please select an active employee.", ['fromEmp' => "Please select an active employee."]);
    }
    if ($docRef !== '' && !$same('docRef', $docRef) && !eppOutRefFree($docRef, $id)) {
        eppOutFail("This reference no is already used or doesn't exist.", ['docRef' => "This reference no is already used or doesn't exist."]);
    }

    $null = fn($v) => $v === '' ? null : $v;
    $b = [
        ':p_dt'    => $date,
        ':p_ref'   => $null($docRef),
        ':p_dept'  => $dept,
        ':p_sub'   => $f['subject'],
        ':p_place' => $f['place'],
        ':p_from'  => $fromEmp,
        ':p_to'    => $f['to'],
        ':p_mode'  => $f['mode'],
        ':p_thru'  => $f['thru'],
        ':p_rcpt'  => $null($f['receiptNo']),
        ':p_amt'   => $amount,
        ':p_rem'   => $null($f['remarks']),
        ':p_dlv'   => $dlvStatus,
        ':p_dlvd'  => $null($f['dlvDescr']),
        ':p_by'    => $by,
    ];
    if ($id !== '') {
        $b[':p_id'] = $id;
        $b[':p_site'] = $site;
        eppItemExec(
            "UPDATE BCS_OUTWARD
                SET ASON_DATE = TO_DATE(:p_dt, 'YYYY-MM-DD'), DOC_REF = :p_ref, DEPT_CODE = :p_dept, OUTWARD_SUB = :p_sub,
                    PLACE = :p_place, OUTWARD_FROM_EMP = :p_from, OUTWARD_TO = :p_to, IOMOD_DESC = :p_mode,
                    OUTWARD_THRU = :p_thru, RECPT_NO = :p_rcpt, AMOUNT = TO_NUMBER(:p_amt, '99999999990.99'), REMARKS = :p_rem,
                    DLV_STATUS = :p_dlv, DLV_DESCR = :p_dlvd, CHG_ON = SYSDATE, CHG_BY = :p_by
              WHERE ID = TO_NUMBER(:p_id) AND STATUS = 'A' AND SITE_CODE = :p_site",
            $b
        );
        $saved = $id;
    } else {
        $b += [':p_site' => $site, ':p_new' => ''];
        $stmt = oci_parse(
            $sql___func___con,
            "INSERT INTO BCS_OUTWARD (ASON_DATE, DOC_REF, DEPT_CODE, OUTWARD_SUB, PLACE, OUTWARD_FROM_EMP, OUTWARD_TO, IOMOD_DESC,
                                      OUTWARD_THRU, RECPT_NO, AMOUNT, REMARKS, CHG_ON, CHG_BY, SITE_CODE, DLV_STATUS, DLV_DESCR, STATUS)
             VALUES (TO_DATE(:p_dt, 'YYYY-MM-DD'), :p_ref, :p_dept, :p_sub, :p_place, :p_from, :p_to, :p_mode,
                     :p_thru, :p_rcpt, TO_NUMBER(:p_amt, '99999999990.99'), :p_rem, SYSDATE, :p_by, :p_site, :p_dlv, :p_dlvd, 'A')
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
    eppOutStoreDocuments($docs, $saved, $f['subject'], $stored);
    oci_commit($sql___func___con);

    apiResponse(true, $id !== '' ? "Outward updated." : "Outward saved.", ['record' => eppOutGet($saved, $site)]);
} catch (Throwable $e) {
    oci_rollback($sql___func___con);
    eppOutDeleteStored($stored);
    error_log("saveOutward: " . $e->getMessage());
    apiResponse(false, "Unable to save the outward. Nothing was changed.", null, 500);
}
