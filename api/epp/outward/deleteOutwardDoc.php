<?php
/*
 * Outward: remove a document from an outward (as the old page: STATUS = 'D'; the file is kept).
 * Request:  POST { id }  (document id)
 * Response: { record } the outward with its remaining documents.
 */

require_once __DIR__ . "/outwardCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}
[$site] = eppOutContext();
$id = trim((string)($data['id'] ?? ''));
if ($id === '' || !ctype_digit($id)) {
    apiResponse(false, "Invalid request.", null, 400);
}

try {
    $rows = multiRec(
        "SELECT TO_CHAR(D.OUTWARD_ID) AS OUTW FROM BCS_OUTWARD_DOCS D
           JOIN BCS_OUTWARD O ON O.ID = D.OUTWARD_ID AND O.STATUS = 'A' AND O.SITE_CODE = :p_site
          WHERE D.ID = TO_NUMBER(:p_id) AND NVL(D.STATUS, 'A') <> 'D' FOR UPDATE OF D.STATUS",
        [':p_id' => $id, ':p_site' => $site]
    );
    if (empty($rows)) {
        eppOutFail("This document is no longer there. Please reload.", [], 404);
    }
    $b = [':p_id' => $id];
    eppItemExec("UPDATE BCS_OUTWARD_DOCS SET STATUS = 'D' WHERE ID = TO_NUMBER(:p_id)", $b);
    oci_commit($sql___func___con);
    apiResponse(true, "Document removed.", ['record' => eppOutGet((string)$rows[0]['OUTW'], $site)]);
} catch (Throwable $e) {
    oci_rollback($sql___func___con);
    error_log("deleteOutwardDoc: " . $e->getMessage());
    apiResponse(false, "Unable to remove the document. Nothing was changed.", null, 500);
}
