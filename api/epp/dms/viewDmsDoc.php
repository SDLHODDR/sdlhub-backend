<?php
/*
 * DMS Transaction: opens a document attached to a stage log.
 * Request: GET ?id=<document id>   (the path comes from the database)
 * Open to DMS Transaction users, and to the run's stage employees and the DMS owner.
 */

require_once __DIR__ . "/dmsCommon.php";

// DMS Transaction users, or (from the DMS task) the stage's employee and the DMS owner.
$menuUser = eppDmsMenuUser($empCode);
try {
    $id = trim((string)($_GET['id'] ?? ''));
    $row = ctype_digit($id)
        ? multiRec(
            "SELECT C.DOC_URL, C.DOC_LABEL,
                    (SELECT COUNT(1) FROM BCS_PROJ_TRAN_DET D JOIN BCS_PROJ_SETUP S ON S.ID = D.PROJ_ID
                      WHERE D.PROJ_TRAN_ID = C.PROJ_TRAN_ID AND (UPPER(TRIM(D.EMP_CODE_ASS)) = :p_me OR UPPER(TRIM(S.PROJ_OWNER)) = :p_me)) AS MINE
               FROM BCS_PROJ_TRAN_DOC C WHERE C.ID = TO_NUMBER(:p_id)",
            [':p_id' => $id, ':p_me' => mb_strtoupper(trim($empCode))]
        )
        : [];
    if (empty($row)) {
        apiResponse(false, "Document not found.", null, 404);
    }
    if (!$menuUser && (int)$row[0]['MINE'] === 0) {
        apiResponse(false, "You don't have access to this document.", null, 403);
    }
    eppUploadSend(eppDmsStr($row[0]['DOC_URL']), eppDmsStr($row[0]['DOC_LABEL']) ?: "document_{$id}");
} catch (Throwable $e) {
    error_log("viewDmsDoc: " . $e->getMessage());
    apiResponse(false, "Unable to open the document.", null, 500);
}
