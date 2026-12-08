<?php
/*
 * Outward Reference: take a new reference number, or change / cancel one, with documents.
 * Request:  POST multipart { id ('' = new), date, dept, type, mode, fromEmp, to, place, subject,
 *                            remarks, cancel ('Y', changes only), cancelRemark, documents[] }
 * Response: { record } as getOutwardRefList rows; field errors in errors.
 * Required: dept (one of the user's), type, mode, fromEmp, to, place; a new one's date in the
 * EPP year (a saved one keeps its date); cancelRemark when cancelling.
 *
 * As the old page: a new reference gets the number MMYY/SITE/DEPT SHORT CODE/TYPE/<sequence>
 * and an outward (BCS_OUTWARD) with the same number, mode, subject...; changing the department
 * or type changes those parts of the number (the sequence stays); its outwards follow the
 * changes, and cancelling sets them to deleted (STATUS 'X'). Documents are stored against the
 * reference's outward with STATUS 'R'.
 */

require_once __DIR__ . "/outwardRefCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}
if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0 && empty($_POST) && empty($_FILES)) {
    $msg = "The documents are too large to send together. All documents together can be at most "
        . (EPP_OUT_DOC_MAX_TOTAL / 1024 / 1024) . " MB.";
    apiResponse(false, $msg, null, 413, ['documents' => $msg]);
}
[$site, $fyFrom, $fyTo, $year] = eppOrfContext();

$in = $_POST;
$id = trim((string)($in['id'] ?? ''));
if ($id !== '' && !ctype_digit($id)) {
    apiResponse(false, "Invalid request.", null, 400);
}
$date = eppOutDate($in['date'] ?? '');
$f = [];
foreach (['to', 'place', 'subject', 'remarks', 'cancelRemark', 'mode'] as $k) {
    $f[$k] = eppOutText($in[$k] ?? '');
}
$dept = trim((string)($in['dept'] ?? ''));
$type = trim((string)($in['type'] ?? ''));
$fromEmp = trim((string)($in['fromEmp'] ?? ''));
$cancel = $id !== '' && ($in['cancel'] ?? '') === 'Y';

$errors = [];
if ($id === '') {
    if ($date === '') {
        $errors['date'] = "Please select the date.";
    } elseif ($date < $fyFrom || $date > $fyTo) {
        $errors['date'] = "The date must be in the EPP year you are working in.";
    }
}
if ($dept === '' || strlen($dept) > 10) {
    $errors['dept'] = "Please select the department.";
}
if ($type === '' || strlen($type) > 20) {
    $errors['type'] = "Please select the type.";
}
if ($f['mode'] === '') {
    $errors['mode'] = "Please select the mode.";
}
if ($fromEmp === '' || strlen($fromEmp) > 10) {
    $errors['fromEmp'] = "Please select whom it is from.";
}
$labels = [
    'to' => ['To', "Please enter whom it is sent to."],
    'place' => ['Place', "Please enter the place."],
    'subject' => ['Subject', null],
    'remarks' => ['Remarks', null],
    'cancelRemark' => ['Cancel remark', $cancel ? "Please enter why it is cancelled." : null],
];
foreach ($labels as $k => [$label, $required]) {
    if ($f[$k] === '' && $required) {
        $errors[$k] = $required;
    } elseif (mb_strlen($f[$k]) > EPP_ORF_MAX[$k]) {
        $errors[$k] = "{$label} can be at most " . EPP_ORF_MAX[$k] . " characters.";
    }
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
        $current = eppOrfGet($id, $site, $empCode);
        if (!$current) {
            eppOutFail("This reference is no longer there. Please reload.", [], 404);
        }
        multiRec("SELECT ID FROM BCS_OUTWARD_REF WHERE ID = TO_NUMBER(:p_id) FOR UPDATE", [':p_id' => $id]);
    }
    $same = fn($k, $v) => $current && $current[$k] === $v;

    $deptRow = array_values(array_filter(eppOrfDepts($empCode), fn($d) => $d['value'] === $dept))[0] ?? null;
    if (!$deptRow) {
        eppOutFail("Please select one of your departments.", ['dept' => "Please select one of your departments."]);
    }
    if ($deptRow['short'] === '') {
        eppOutFail("This department has no short code for the reference number.", ['dept' => "This department has no short code for the reference number."]);
    }
    if (!$same('type', $type) && !in_array($type, array_column(eppOrfTypes(), 'value'), true)) {
        eppOutFail("Please select a type from the list.", ['type' => "Please select a type from the list."]);
    }
    if (!$same('mode', $f['mode']) && !in_array($f['mode'], array_column(eppOrfModes(), 'value'), true)) {
        eppOutFail("Please select a mode from the list.", ['mode' => "Please select a mode from the list."]);
    }
    if (!($same('fromEmp', $fromEmp) && $same('dept', $dept)) && !in_array($fromEmp, array_column(eppOrfEmps($dept), 'value'), true)) {
        eppOutFail("Please select an employee of the department.", ['fromEmp' => "Please select an employee of the department."]);
    }

    $null = fn($v) => $v === '' ? null : $v;
    if ($current) {
        // The department and type parts of the number follow the changes; the sequence stays.
        $oldRef = $current['docRef'];
        $parts = explode('/', $oldRef);
        if (count($parts) >= 5) {
            $parts[2] = $deptRow['short'];
            $parts[3] = $type;
        }
        $ref = mb_strtoupper(implode('/', $parts));
        if ($ref !== $oldRef && !empty(multiRec(
            "SELECT 1 AS X FROM BCS_OUTWARD_REF WHERE DOC_REF = :p_ref AND ID <> TO_NUMBER(:p_id) AND ROWNUM = 1",
            [':p_ref' => $ref, ':p_id' => $id]
        ))) {
            eppOutFail("The reference number {$ref} is already taken.", ['type' => "The reference number {$ref} is already taken."]);
        }
        $b = [
            ':p_id' => $id, ':p_ref' => $ref, ':p_type' => $type, ':p_dept' => $dept, ':p_from' => $fromEmp,
            ':p_to' => $f['to'], ':p_place' => $f['place'], ':p_rem' => $null($f['remarks']),
            ':p_cancel' => $cancel ? $f['cancelRemark'] : null, ':p_by' => $by,
        ];
        eppItemExec(
            "UPDATE BCS_OUTWARD_REF
                SET DOC_REF = :p_ref, OUTWARD_TYPE = :p_type, DEPT_CODE = :p_dept, OUTWARD_FROM = :p_from, OUTWARD_TO = :p_to,
                    PLACE = :p_place, REMARKS = :p_rem, REMARK_CANCEL = :p_cancel, CHG_ON = SYSDATE, CHG_BY = :p_by
              WHERE ID = TO_NUMBER(:p_id)",
            $b
        );
        $outRows = multiRec("SELECT TO_CHAR(ID) AS ID FROM BCS_OUTWARD WHERE DOC_REF = :p_ref ORDER BY ID FOR UPDATE", [':p_ref' => $oldRef]) ?: [];
        $outwardId = (string)($outRows[0]['ID'] ?? '');
        if ($outwardId !== '') {
            $o = [
                ':p_old' => $oldRef, ':p_ref' => $ref, ':p_dept' => $dept, ':p_sub' => $null($f['subject']),
                ':p_place' => $f['place'], ':p_from' => $fromEmp, ':p_to' => $f['to'], ':p_mode' => $f['mode'],
                ':p_rem' => $null($f['remarks']), ':p_st' => $cancel ? 'X' : 'A', ':p_by' => $by,
            ];
            eppItemExec(
                "UPDATE BCS_OUTWARD
                    SET DOC_REF = :p_ref, DEPT_CODE = :p_dept, OUTWARD_SUB = :p_sub, PLACE = :p_place, OUTWARD_FROM_EMP = :p_from,
                        OUTWARD_TO = :p_to, IOMOD_DESC = :p_mode, REMARKS = :p_rem, STATUS = :p_st, CHG_ON = SYSDATE, CHG_BY = :p_by
                  WHERE DOC_REF = :p_old",
                $o
            );
        }
        $saveDate = $current['date'];
        $saved = $id;
    } else {
        // New number: MMYY/SITE/SHORT CODE/TYPE/<next of TRAN_OR_<site>_<year prefix>_SEQ>.
        $prefix = trim((string)(multiRec("SELECT DOC_PREFIX FROM BCS_ACCT_PERIOD WHERE CODE = :p_y", [':p_y' => $year])[0]['DOC_PREFIX'] ?? ''));
        $seq = strtoupper("TRAN_OR_{$site}_{$prefix}_SEQ");
        if ($prefix === '' || !preg_match('/^TRAN_OR_[A-Z0-9]+_[A-Z0-9]+_SEQ$/', $seq)
            || empty(multiRec("SELECT 1 AS X FROM USER_SEQUENCES WHERE SEQUENCE_NAME = :p_s", [':p_s' => $seq]))) {
            eppOutFail("Reference numbers are not set up for this site and year. Please contact IT.", [], 409);
        }
        $no = (string)(multiRec("SELECT {$seq}.NEXTVAL AS N FROM DUAL")[0]['N'] ?? '');
        if ($no === '') {
            throw new RuntimeException("No number from {$seq}");
        }
        $ref = mb_strtoupper(date('my', strtotime($date)) . "/{$site}/{$deptRow['short']}/{$type}/{$no}");

        $b = [
            ':p_dt' => $date, ':p_type' => $type, ':p_ref' => $ref, ':p_dept' => $dept, ':p_from' => $fromEmp,
            ':p_to' => $f['to'], ':p_place' => $f['place'], ':p_rem' => $null($f['remarks']), ':p_by' => $by,
            ':p_site' => $site, ':p_new' => '',
        ];
        $stmt = oci_parse(
            $sql___func___con,
            "INSERT INTO BCS_OUTWARD_REF (OUTWARD_DATE, OUTWARD_TYPE, DOC_REF, DEPT_CODE, OUTWARD_FROM, OUTWARD_TO, PLACE, REMARKS, CHG_ON, CHG_BY, SITE_CODE)
             VALUES (TO_DATE(:p_dt, 'YYYY-MM-DD'), :p_type, :p_ref, :p_dept, :p_from, :p_to, :p_place, :p_rem, SYSDATE, :p_by, :p_site)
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
        $saveDate = $date;
        $outwardId = '';
    }

    // A reference without an outward (new, or an old one) gets one, unless cancelled.
    if ($outwardId === '' && !$cancel) {
        $o = [
            ':p_dt' => $saveDate, ':p_ref' => $ref, ':p_dept' => $dept, ':p_sub' => $null($f['subject']),
            ':p_place' => $f['place'], ':p_from' => $fromEmp, ':p_to' => $f['to'], ':p_mode' => $f['mode'],
            ':p_rem' => $null($f['remarks']), ':p_by' => $by, ':p_site' => $site, ':p_new' => '',
        ];
        $stmt = oci_parse(
            $sql___func___con,
            "INSERT INTO BCS_OUTWARD (ASON_DATE, DOC_REF, DEPT_CODE, OUTWARD_SUB, PLACE, OUTWARD_FROM_EMP, OUTWARD_TO, IOMOD_DESC,
                                      REMARKS, CHG_ON, CHG_BY, SITE_CODE, STATUS)
             VALUES (TO_DATE(:p_dt, 'YYYY-MM-DD'), :p_ref, :p_dept, :p_sub, :p_place, :p_from, :p_to, :p_mode,
                     :p_rem, SYSDATE, :p_by, :p_site, 'A')
             RETURNING ID INTO :p_new"
        );
        foreach ($o as $k => $v) {
            oci_bind_by_name($stmt, $k, $o[$k], $k === ':p_new' ? 20 : -1);
        }
        if (!@oci_execute($stmt, OCI_NO_AUTO_COMMIT)) {
            $err = oci_error($stmt)['message'] ?? 'insert failed';
            oci_free_statement($stmt);
            throw new RuntimeException($err);
        }
        oci_free_statement($stmt);
        $outwardId = (string)$o[':p_new'];
    }
    if ($docs && $outwardId === '') {
        eppOutFail("Documents can't be added to a cancelled reference.", ['documents' => "Documents can't be added to a cancelled reference."]);
    }
    eppOutStoreDocuments($docs, $outwardId, $ref, $stored, 'R');
    oci_commit($sql___func___con);

    $record = eppOrfGet($saved, $site, $empCode);
    $msg = $id !== '' ? ($cancel ? "Reference {$ref} cancelled." : "Reference {$ref} updated.") : "Reference {$ref} saved.";
    apiResponse(true, $msg, ['record' => $record]);
} catch (Throwable $e) {
    oci_rollback($sql___func___con);
    eppOutDeleteStored($stored);
    error_log("saveOutwardRef: " . $e->getMessage());
    apiResponse(false, "Unable to save the reference. Nothing was changed.", null, 500);
}
