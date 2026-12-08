<?php
/*
 * Inward: remove a document from an inward (as the old page: STATUS = 'D'; the file is kept).
 * Request:  POST { id }  (document id)
 * Response: { record } the inward with its remaining documents.
 */

require_once __DIR__ . "/inwardCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}
$id = trim((string)($data['id'] ?? ''));
if ($id === '' || !ctype_digit($id)) {
    apiResponse(false, "Invalid request.", null, 400);
}

try {
    $rows = multiRec(
        "SELECT TO_CHAR(D.INWARD_ID) AS INW FROM BCS_INWARD_DOCS D JOIN BCS_INWARD I ON I.ID = D.INWARD_ID AND I.STATUS = 'A'
          WHERE D.ID = TO_NUMBER(:p_id) AND NVL(D.STATUS, 'A') <> 'D' FOR UPDATE OF D.STATUS",
        [':p_id' => $id]
    );
    if (empty($rows)) {
        eppInwFail("This document is no longer there. Please reload.", [], 404);
    }
    $b = [':p_id' => $id];
    eppItemExec("UPDATE BCS_INWARD_DOCS SET STATUS = 'D' WHERE ID = TO_NUMBER(:p_id)", $b);
    oci_commit($sql___func___con);
    apiResponse(true, "Document removed.", ['record' => eppInwGet((string)$rows[0]['INW'])]);
} catch (Throwable $e) {
    oci_rollback($sql___func___con);
    error_log("deleteInwardDoc: " . $e->getMessage());
    apiResponse(false, "Unable to remove the document. Nothing was changed.", null, 500);
}
