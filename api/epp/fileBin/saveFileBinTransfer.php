<?php
/*
 * Bin-Bin Transfer: move volumes to another bin.
 * Request:  POST { binFrom, binTo, ids: [owner row id] }
 * Response: { fromBins, toBins, bin, rows } the bins and what is left in binFrom.
 * As the old page: each volume's current row ends yesterday (TO_DATE = SYSDATE - 1) and a new
 * row in binTo starts today, same holder, STATUS 'O'.
 */

require_once __DIR__ . "/fileBinCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}
$site = eppFbnSite();
$from = trim((string)($data['binFrom'] ?? ''));
$to = trim((string)($data['binTo'] ?? ''));
$ids = is_array($data['ids'] ?? null) ? array_values(array_unique(array_map('strval', $data['ids']))) : [];

$errors = [];
if ($from === '') {
    $errors['binFrom'] = "Please select the bin to move from.";
}
if ($to === '') {
    $errors['binTo'] = "Please select the bin to move to.";
} elseif ($to === $from) {
    $errors['binTo'] = "Please select a different bin.";
}
if (!$errors && !$ids) {
    $errors['ids'] = "Please tick the files to move.";
}
if ($errors) {
    apiResponse(false, reset($errors), null, 400, $errors);
}
foreach ($ids as $i) {
    if (!ctype_digit($i)) {
        apiResponse(false, "Invalid request.", null, 400);
    }
}
if (count($ids) > 1000) {
    apiResponse(false, "Please move at most 1000 files at a time.", null, 400);
}

try {
    if (!in_array($to, array_column(eppFbnToBins($site), 'value'), true)) {
        apiResponse(false, "Please select a bin from the list.", null, 400, ['binTo' => "Please select a bin from the list."]);
    }
    $by = mb_substr(mb_strtoupper($empCode), 0, 10);
    foreach ($ids as $i) {
        // Still a current row of this site in binFrom (locked).
        $row = multiRec(
            "SELECT O.FILE_ID, O.DET_ID, O.EMP_CODE " . EPP_FBN_CURRENT . " AND O.BIN_NO = :p_bin AND O.ID = TO_NUMBER(:p_id) FOR UPDATE OF O.TO_DATE",
            [':p_site' => $site, ':p_bin' => $from, ':p_id' => $i]
        )[0] ?? null;
        if (!$row) {
            oci_rollback($sql___func___con);
            apiResponse(false, "A file is no longer in {$from}. Please reload.", null, 409);
        }
        $b = [':p_id' => $i, ':p_by' => $by];
        eppItemExec("UPDATE BCS_FILE_OWNER SET TO_DATE = SYSDATE - 1, CHG_ON = SYSDATE, CHG_BY = :p_by WHERE ID = TO_NUMBER(:p_id)", $b);
        $n = [':p_file' => (string)$row['FILE_ID'], ':p_det' => (string)$row['DET_ID'], ':p_emp' => (string)$row['EMP_CODE'], ':p_bin' => $to, ':p_by' => $by];
        eppItemExec(
            "INSERT INTO BCS_FILE_OWNER (FILE_ID, DET_ID, EMP_CODE, BIN_NO, FROM_DATE, TO_DATE, STATUS, CHG_ON, CHG_BY)
             VALUES (TO_NUMBER(:p_file), TO_NUMBER(:p_det), :p_emp, :p_bin, SYSDATE, NULL, 'O', SYSDATE, :p_by)",
            $n
        );
    }
    oci_commit($sql___func___con);
    apiResponse(true, count($ids) === 1 ? "1 file moved to {$to}." : count($ids) . " files moved to {$to}.", [
        'fromBins' => eppFbnFromBins($site),
        'toBins'   => eppFbnToBins($site),
        'bin'      => $from,
        'rows'     => eppFbnRows($site, $from),
    ]);
} catch (Throwable $e) {
    oci_rollback($sql___func___con);
    error_log("saveFileBinTransfer: " . $e->getMessage());
    apiResponse(false, "Unable to move the files. Nothing was changed.", null, 500);
}
