<?php
/*
 * EPP > Admin > Transaction > Remove BIN File (old file_label_sv.php saveBinRemoveFile):
 * takes file volumes out of their bin. The volume stays with the same holder, without a bin.
 * Request:  POST { bin, ids: [owner row id] }
 * Response: { bins, bin, rows } the bins and what is left in the bin.
 * As the old page: each volume's current row ends yesterday (TO_DATE = SYSDATE - 1) and a new
 * row starts today with no BIN_NO, same holder, STATUS 'O'. All or nothing.
 * (The old page stopped before committing, so it never saved; this one does.)
 */

define('EPP_FBN_PROC', 'file_bin_remove.php');
define('EPP_FBN_SCREEN', 'Remove BIN File');
require_once __DIR__ . "/fileBinCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}
$site = eppFbnSite();
$bin = trim((string)($data['bin'] ?? ''));
$ids = is_array($data['ids'] ?? null) ? array_values(array_unique(array_map('strval', $data['ids']))) : [];

if ($bin === '') {
    apiResponse(false, "Please select the bin.", null, 400, ['bin' => "Please select the bin."]);
}
if (!$ids) {
    apiResponse(false, "Please tick the files to remove from the bin.", null, 400, ['ids' => "Please tick the files to remove from the bin."]);
}
foreach ($ids as $i) {
    if (!ctype_digit($i)) {
        apiResponse(false, "Invalid request.", null, 400);
    }
}
if (count($ids) > 1000) {
    apiResponse(false, "Please remove at most 1000 files at a time.", null, 400);
}

try {
    $by = mb_substr(mb_strtoupper($empCode), 0, 10);
    foreach ($ids as $i) {
        // Still a current row of this site in the bin (locked).
        $row = multiRec(
            "SELECT O.FILE_ID, O.DET_ID, O.EMP_CODE " . EPP_FBN_CURRENT . " AND O.BIN_NO = :p_bin AND O.ID = TO_NUMBER(:p_id) FOR UPDATE OF O.TO_DATE",
            [':p_site' => $site, ':p_bin' => $bin, ':p_id' => $i]
        )[0] ?? null;
        if (!$row) {
            oci_rollback($sql___func___con);
            apiResponse(false, "A file is no longer in {$bin}. Please reload.", null, 409);
        }
        // eppItemExec binds by reference: the values must be in variables.
        $b = [':p_id' => $i, ':p_by' => $by];
        eppItemExec("UPDATE BCS_FILE_OWNER SET TO_DATE = SYSDATE - 1, CHG_ON = SYSDATE, CHG_BY = :p_by WHERE ID = TO_NUMBER(:p_id)", $b);
        $n = [':p_file' => (string)$row['FILE_ID'], ':p_det' => (string)$row['DET_ID'], ':p_emp' => (string)$row['EMP_CODE'], ':p_by' => $by];
        eppItemExec(
            "INSERT INTO BCS_FILE_OWNER (FILE_ID, DET_ID, EMP_CODE, BIN_NO, FROM_DATE, TO_DATE, STATUS, CHG_ON, CHG_BY)
             VALUES (TO_NUMBER(:p_file), TO_NUMBER(:p_det), :p_emp, NULL, SYSDATE, NULL, 'O', SYSDATE, :p_by)",
            $n
        );
    }
    oci_commit($sql___func___con);
    apiResponse(true, count($ids) === 1 ? "1 file removed from {$bin}." : count($ids) . " files removed from {$bin}.", [
        'bins' => eppFbnFromBins($site),
        'bin'  => $bin,
        'rows' => eppFbnRows($site, $bin),
    ]);
} catch (Throwable $e) {
    oci_rollback($sql___func___con);
    error_log("saveFileBinRemove: " . $e->getMessage());
    apiResponse(false, "Unable to remove the files. Nothing was changed.", null, 500);
}
