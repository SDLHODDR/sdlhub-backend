<?php
/*
 * File Owner Transfer: hands the ticked associate files to another employee.
 * Request:  POST { empFrom, empTo, ids: [holder row id] }
 * Response: as getFileOwnerTransfer.php, for empFrom after the hand-over
 */

require_once __DIR__ . "/fileOwnerCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

$site = eppFowSite();
$from = trim((string)($data['empFrom'] ?? ''));
$to = trim((string)($data['empTo'] ?? ''));
$ids = is_array($data['ids'] ?? null) ? array_values(array_unique(array_map('strval', $data['ids']))) : [];

$errors = [];
if ($from === '') $errors['empFrom'] = "Please select the employee to hand over from.";
if ($to === '') $errors['empTo'] = "Please select the employee to hand over to.";
elseif ($to === $from) $errors['empTo'] = "Please select a different employee.";
if (!$errors && !$ids) $errors['ids'] = "Please tick the files to hand over.";
if ($errors) {
    apiResponse(false, reset($errors), null, 400, $errors);
}
foreach ($ids as $i) {
    if (!ctype_digit($i)) {
        apiResponse(false, "Invalid request.", null, 400);
    }
}
if (count($ids) > EPP_FOW_MAX) {
    apiResponse(false, "Please hand over at most " . EPP_FOW_MAX . " files at a time.", null, 400);
}

try {
    $toEmps = array_column(eppFowToEmps($site), 'label', 'value');
    if (!isset($toEmps[$to])) {
        apiResponse(false, "Please select an employee from the list.", null, 400, ['empTo' => "Please select an employee from the list."]);
    }
    $by = mb_substr(mb_strtoupper($empCode), 0, 10);
    $moved = 0;
    foreach ($ids as $i) {
        // Still held by the employee (locked).
        $row = multiRec(
            "SELECT O.FILE_ID, O.DET_ID, O.BIN_NO, D.FILE_SEQ " . EPP_FOW_CURRENT . "
                AND O.EMP_CODE = :p_emp AND O.ID = TO_NUMBER(:p_id) FOR UPDATE OF O.TO_DATE",
            [':p_site' => $site, ':p_emp' => $from, ':p_id' => $i]
        )[0] ?? null;
        if (!$row) {
            oci_rollback($sql___func___con);
            apiResponse(false, "A file is no longer held by {$from}. Please reload.", null, 409);
        }
        $bin = trim((string)$row['BIN_NO']) === '' ? null : (string)$row['BIN_NO'];
        eppFowHandOver((string)$row['FILE_ID'], (string)$row['DET_ID'], $to, $bin, $by);
        // Files kept inside it go along, into its bin.
        $seen = [(string)$row['DET_ID'] => true];
        foreach (eppFowMovedIn((string)$row['FILE_ID'], (string)$row['FILE_SEQ'], $seen) as [$fid, $did]) {
            eppFowHandOver($fid, $did, $to, $bin, $by);
            $moved++;
        }
    }
    oci_commit($sql___func___con);

    $msg = count($ids) . " file(s) handed over to {$toEmps[$to]}" . ($moved ? ", with {$moved} file(s) kept inside them." : ".");
    apiResponse(true, $msg, eppFowData($site, $from));
} catch (Throwable $e) {
    oci_rollback($sql___func___con);
    error_log("saveFileOwnerTransfer: " . $e->getMessage());
    apiResponse(false, "Unable to hand over the files. Nothing was changed.", null, 500);
}
