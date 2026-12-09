<?php
/*
 * Discard - Empty File: marks the ticked associate files Empty, or Discards them.
 * Request:  POST { action: "empty" | "discard", type, emp, ids: [BCS_FILE_DET.ID] }
 * Response: as getFileDiscard.php, for the same picks
 */

require_once __DIR__ . "/fileDiscardCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

$site = eppFdsSite();
$action = (string)($data['action'] ?? '');
$type = trim((string)($data['type'] ?? ''));
$emp = trim((string)($data['emp'] ?? ''));
$ids = is_array($data['ids'] ?? null) ? array_values(array_unique(array_map('strval', $data['ids']))) : [];

$errors = [];
if (!in_array($action, ['empty', 'discard'], true)) apiResponse(false, "Invalid action.", null, 400);
if (!in_array($type, EPP_FDS_TYPES, true)) $errors['type'] = "Please choose File, Bin or Retention.";
if ($emp === '') $errors['emp'] = "Please select the file owner.";
if (!$errors && !$ids) $errors['ids'] = "Please tick the files.";
if ($errors) {
    apiResponse(false, reset($errors), null, 400, $errors);
}
foreach ($ids as $i) {
    if (!ctype_digit($i)) {
        apiResponse(false, "Invalid request.", null, 400);
    }
}
if (count($ids) > EPP_FDS_MAX) {
    apiResponse(false, "Please choose at most " . EPP_FDS_MAX . " files at a time.", null, 400);
}

try {
    $by = mb_substr(mb_strtoupper($empCode), 0, 10);
    foreach ($ids as $i) {
        // Still listed for this owner and type (locked).
        $row = multiRec(
            "SELECT D.ID, D.FILE_ID, O.BIN_NO " . EPP_FDS_HELD . eppFdsTypeSql($type) . "
                AND O.EMP_CODE = :p_emp AND D.ID = TO_NUMBER(:p_id) FOR UPDATE OF D.STATUS",
            [':p_site' => $site, ':p_emp' => $emp, ':p_id' => $i]
        )[0] ?? null;
        if (!$row) {
            oci_rollback($sql___func___con);
            apiResponse(false, "A file was already changed by someone else. Please reload.", null, 409);
        }
        if ($action === 'discard') {
            eppFlbExec(
                "INSERT INTO BCS_FILE_BIN_DISCARD (TRAN_DATE, FILE_ID, DET_ID, BIN_NO, CHG_ON, CHG_BY)
                 VALUES (SYSDATE, TO_NUMBER(:p_file), TO_NUMBER(:p_det), :p_bin, SYSDATE, :p_by)",
                [':p_file' => (string)$row['FILE_ID'], ':p_det' => $i, ':p_bin' => $row['BIN_NO'] === '' ? null : (string)$row['BIN_NO'], ':p_by' => $by]
            );
        }
        eppFlbExec(
            "UPDATE BCS_FILE_DET SET STATUS = :p_st, CHG_ON = SYSDATE, CHG_BY = :p_by WHERE ID = TO_NUMBER(:p_id)",
            [':p_st' => $action === 'discard' ? 'X' : 'E', ':p_by' => $by, ':p_id' => $i]
        );
    }
    oci_commit($sql___func___con);
    $done = $action === 'discard' ? 'discarded' : 'marked empty';
    apiResponse(true, count($ids) . " file(s) {$done}.", eppFdsData($site, $type, $emp));
} catch (Throwable $e) {
    oci_rollback($sql___func___con);
    error_log("saveFileDiscard: " . $e->getMessage());
    apiResponse(false, "Unable to save. Nothing was changed.", null, 500);
}
