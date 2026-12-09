<?php
/*
 * File-Bin Transfer: puts the ticked files into a bin.
 * Request:  POST { site, dept, emp, bin, ids: [holder row id] }
 * Response: as getFileClose.php, for the same picks
 */

require_once __DIR__ . "/fileCloseCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

$site = trim((string)($data['site'] ?? ''));
$dept = trim((string)($data['dept'] ?? ''));
$emp = trim((string)($data['emp'] ?? ''));
$bin = trim((string)($data['bin'] ?? ''));
$ids = is_array($data['ids'] ?? null) ? array_values(array_unique(array_map('strval', $data['ids']))) : [];

$errors = [];
if ($site === '') $errors['site'] = "Please select the site.";
if ($bin === '') $errors['bin'] = "Please select the bin.";
if (!$errors && !$ids) $errors['ids'] = "Please tick the files to put in the bin.";
if ($errors) {
    apiResponse(false, reset($errors), null, 400, $errors);
}
foreach ($ids as $i) {
    if (!ctype_digit($i)) {
        apiResponse(false, "Invalid request.", null, 400);
    }
}
if (count($ids) > EPP_FCL_MAX) {
    apiResponse(false, "Please put at most " . EPP_FCL_MAX . " files at a time.", null, 400);
}

try {
    if (eppFlbPick($site, eppFclSites($empCode)) === '') {
        apiResponse(false, "Please select a site from the list.", null, 400, ['site' => "Please select a site from the list."]);
    }
    if (!in_array($bin, array_column(eppFclBins($site), 'value'), true)) {
        apiResponse(false, "Please select a bin from the list.", null, 400, ['bin' => "Please select a bin from the list."]);
    }
    $by = mb_substr(mb_strtoupper($empCode), 0, 10);
    foreach ($ids as $i) {
        // Still waiting for a bin (locked).
        $row = multiRec(
            "SELECT O.ID " . EPP_FCL_WAITING . " AND O.ID = TO_NUMBER(:p_id) FOR UPDATE OF O.BIN_NO",
            [':p_site' => $site, ':p_id' => $i]
        )[0] ?? null;
        if (!$row) {
            oci_rollback($sql___func___con);
            apiResponse(false, "A file was already put in a bin or changed. Please reload.", null, 409);
        }
        eppFlbExec(
            "UPDATE BCS_FILE_OWNER SET BIN_NO = :p_bin, CHG_ON = SYSDATE, CHG_BY = :p_by WHERE ID = TO_NUMBER(:p_id)",
            [':p_bin' => $bin, ':p_by' => $by, ':p_id' => $i]
        );
    }
    oci_commit($sql___func___con);
    apiResponse(true, count($ids) . " file(s) put in {$bin}.", eppFclData($empCode, $site, $dept, $emp));
} catch (Throwable $e) {
    oci_rollback($sql___func___con);
    error_log("saveFileClose: " . $e->getMessage());
    apiResponse(false, "Unable to put the files in the bin. Nothing was changed.", null, 500);
}
