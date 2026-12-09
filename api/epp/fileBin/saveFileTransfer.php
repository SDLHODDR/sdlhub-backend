<?php
/*
 * File-Associate Transfer: moves the ticked associate files into the chosen one.
 * Request:  POST { site, file, det, ids: [BCS_FILE_DET.ID] }
 * Response: as getFileTransfer.php, for the same picks
 */

require_once __DIR__ . "/fileTransferCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    $site = trim((string)($data['site'] ?? ''));
    $file = trim((string)($data['file'] ?? ''));
    $det = trim((string)($data['det'] ?? ''));
    $ids = array_values(array_unique(array_map('strval', is_array($data['ids'] ?? null) ? $data['ids'] : [])));

    $picked = eppFtrData($empCode, $site, $file, $det);
    $errors = [];
    if ($picked['site'] !== $site || $site === '') $errors['site'] = "Please select the site.";
    elseif ($picked['file'] !== $file || $file === '') $errors['file'] = "Please select the file.";
    elseif ($picked['det'] !== $det || $det === '') $errors['det'] = "Please select the associate file to move into.";
    elseif (!$ids) $errors['ids'] = "Please tick the associate files to move.";
    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }

    // Each one must still be offered (held by the user, closed, not moved yet).
    $allowed = array_column($picked['rows'], null, 'id');
    $missing = array_diff($ids, array_keys($allowed));
    if ($missing) {
        apiResponse(false, "Some of the ticked associate files can no longer be moved. Please reload and try again.", null, 409);
    }

    $to = multiRec("SELECT FILE_ID, FILE_SEQ FROM BCS_FILE_DET WHERE ID = TO_NUMBER(:p_id)", [':p_id' => $det])[0];
    $by = mb_substr(mb_strtoupper($empCode), 0, 10);
    foreach ($ids as $id) {
        $from = multiRec("SELECT FILE_ID, FILE_SEQ FROM BCS_FILE_DET WHERE ID = TO_NUMBER(:p_id)", [':p_id' => $id])[0];
        eppFlbExec(
            "INSERT INTO BCS_FILE_TRANSFER (TRAN_DATE, FILE_ID_TO, FILE_SEQ_TO, FILE_ID_FROM, FILE_SEQ_FROM, CHG_ON, CHG_BY)
             VALUES (SYSDATE, TO_NUMBER(:p_fto), TO_NUMBER(:p_sto), TO_NUMBER(:p_ffr), TO_NUMBER(:p_sfr), SYSDATE, :p_by)",
            [
                ':p_fto' => (string)$to['FILE_ID'], ':p_sto' => (string)$to['FILE_SEQ'],
                ':p_ffr' => (string)$from['FILE_ID'], ':p_sfr' => (string)$from['FILE_SEQ'], ':p_by' => $by,
            ]
        );
    }
    oci_commit($sql___func___con);

    $target = array_column($picked['targets'], 'label', 'value')[$det] ?? '';
    apiResponse(true, count($ids) . " associate file(s) moved into {$target}.", eppFtrData($empCode, $site, $file, $det));
} catch (Throwable $e) {
    if (isset($sql___func___con)) oci_rollback($sql___func___con);
    error_log("saveFileTransfer: " . $e->getMessage());
    apiResponse(false, "Unable to move the associate files. Please try again.", null, 500);
}
