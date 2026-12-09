<?php
/*
 * File Label: adds the next associate file of a file (status New, held by the user), to be sent
 * for authorization. Only when the file has no associate file still open.
 * Request:  POST { fileId, type: BOX | FLAT, openDate: YYYY-MM-DD }
 */

require_once __DIR__ . "/fileLabelCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppFlbAccess($empCode, true);
    $file = eppFlbOwnFile($empCode, trim((string)($data['fileId'] ?? '')));
    eppFlbRequireActive($file);
    $type = strtoupper(trim((string)($data['type'] ?? '')));
    $open = eppFlbDate($data, 'openDate', 'open date');

    $errors = [];
    if (!in_array($type, EPP_FLB_TYPES, true)) $errors['type'] = "Please select the file type.";
    if ($open === '') $errors['openDate'] = "Please enter the open date.";
    elseif ($open > date('Y-m-d')) $errors['openDate'] = "The open date can't be in the future.";
    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }

    $fid = (string)$file['ID'];
    $last = multiRec(
        "SELECT NVL(MAX(FILE_SEQ), 0) AS SEQ,
                SUM(CASE WHEN TO_DATE IS NULL THEN 1 ELSE 0 END) AS OPEN_N,
                TO_CHAR(MAX(TO_DATE), 'YYYY-MM-DD') AS LAST_CLOSE
           FROM BCS_FILE_DET WHERE FILE_ID = TO_NUMBER(:p_fid)",
        [':p_fid' => $fid]
    )[0] ?? [];
    if ((int)($last['OPEN_N'] ?? 0) > 0) {
        apiResponse(false, "File {$file['FILE_NO']} has an associate file that isn't closed yet; close it first.", null, 409);
    }
    if (!empty($last['LAST_CLOSE']) && $open <= $last['LAST_CLOSE']) {
        $msg = "The open date must be after the previous associate file's close date (" . date('d-M-Y', strtotime($last['LAST_CLOSE'])) . ").";
        apiResponse(false, $msg, null, 400, ['openDate' => $msg]);
    }
    $seq = (int)($last['SEQ'] ?? 0) + 1;
    $by = mb_substr(mb_strtoupper($empCode), 0, 10);

    $binds = [':p_fid' => $fid, ':p_seq' => (string)$seq, ':p_type' => $type, ':p_open' => $open, ':p_by' => $by, ':o_id' => ''];
    eppTaskExec(   // by reference: :o_id comes back
        "INSERT INTO BCS_FILE_DET (FILE_ID, FILE_SEQ, FILE_TYPE, FROM_DATE, STATUS, CHG_ON, CHG_BY)
         VALUES (TO_NUMBER(:p_fid), TO_NUMBER(:p_seq), :p_type, TO_DATE(:p_open, 'YYYY-MM-DD'), 'N', SYSDATE, :p_by)
         RETURNING ID INTO :o_id",
        $binds,
        [':o_id']
    );
    $own = [':p_fid' => $fid, ':p_det' => (string)$binds[':o_id'], ':p_emp' => $empCode, ':p_open' => $open, ':p_by' => $by];
    eppFlbExec(
        "INSERT INTO BCS_FILE_OWNER (FILE_ID, DET_ID, EMP_CODE, FROM_DATE, TO_DATE, BIN_NO, STATUS, CHG_ON, CHG_BY)
         VALUES (TO_NUMBER(:p_fid), TO_NUMBER(:p_det), :p_emp, TO_DATE(:p_open, 'YYYY-MM-DD'), NULL, NULL, 'N', SYSDATE, :p_by)",
        $own
    );
    oci_commit($sql___func___con);
    apiResponse(true, "Associate file {$file['FILE_NO']}/{$seq} added. Send it for authorization.", ['id' => (string)$binds[':o_id']]);
} catch (Throwable $e) {
    if (isset($sql___func___con)) oci_rollback($sql___func___con);
    error_log("saveFileLabelDet: " . $e->getMessage());
    apiResponse(false, "Unable to add the associate file. Please try again.", null, 500);
}
