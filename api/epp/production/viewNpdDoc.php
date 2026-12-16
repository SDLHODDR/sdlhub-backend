<?php
/*
 * NPD: opens a document of a progress entry.
 * Request: GET ?id=<BCS_NPD_ACTVT_TRAN_DOC.ID>   (the path comes from the database)
 * Open to whoever may see the NPD.
 */

require_once __DIR__ . "/npdCommon.php";

try {
    $id = trim((string)($_GET['id'] ?? ''));
    $d = ctype_digit($id) ? (multiRec(
        "SELECT TO_CHAR(NPD_ID) AS NPD_ID, DOC_DESC, DOC_PATH FROM BCS_NPD_ACTVT_TRAN_DOC WHERE ID = TO_NUMBER(:p_id)",
        [':p_id' => $id]
    )[0] ?? null) : null;
    if (!$d || !eppNpdRecord((string)$d['NPD_ID'], $empCode, eppNpdMenuUser($empCode))) {
        apiResponse(false, "Document not found.", null, 404);
    }
    eppUploadSend(eppNpdStr($d['DOC_PATH']), eppNpdStr($d['DOC_DESC']) ?: "document_{$id}");
} catch (Throwable $e) {
    error_log("viewNpdDoc: " . $e->getMessage());
    apiResponse(false, "Unable to open the document.", null, 500);
}
