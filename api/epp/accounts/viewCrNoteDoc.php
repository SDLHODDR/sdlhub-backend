<?php
/*
 * Accounts > Receipt > Misc Credit Note / Misc Debit Note: opens a note's document (the path comes from the database).
 * Request: GET ?id=<TRAN_ID>[&kind=D]
 */

require_once __DIR__ . "/crNoteCommon.php";

try {
    $kd = eppCrnKind($_GET['kind'] ?? '');
    eppItemAccess($empCode, $kd['proc'], $kd['screen'], $kd['task']);
    $ctx = eppVchContext();
    $crn = eppCrnRow(trim((string)($_GET['id'] ?? '')), $ctx['site'], $kd);
    if (!$crn) {
        apiResponse(false, "{$kd['name']} not found.", null, 404);
    }
    $doc = multiRec(
        "SELECT DOC_NAME, DOC_PATH FROM BCS_TRAN_DOC WHERE TRAN_ID = :p_id AND TRAN_SER = :p_ser AND ROWNUM = 1",
        [':p_id' => $crn['id'], ':p_ser' => $kd['ser']]
    )[0] ?? null;
    eppUploadSend((string)($doc['DOC_PATH'] ?? ''), (string)($doc['DOC_NAME'] ?? '') ?: "cn_{$crn['id']}");
} catch (Throwable $e) {
    eppAcFail($e, "viewCrNoteDoc", "Unable to open the document.");
}
