<?php
/*
 * Outward Reference: remove a document (STATUS 'D', the file is kept, as the old page).
 * Request:  POST { id }  (document id)
 * Response: { record } the reference with its remaining documents.
 */

require_once __DIR__ . "/outwardRefCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}
[$site] = eppOrfContext();
$id = trim((string)($data['id'] ?? ''));
if ($id === '' || !ctype_digit($id)) {
    apiResponse(false, "Invalid request.", null, 400);
}

try {
    $rows = multiRec(
        "SELECT TO_CHAR(R.ID) AS RID FROM BCS_OUTWARD_DOCS D
           JOIN BCS_OUTWARD O ON O.ID = D.OUTWARD_ID
           JOIN BCS_OUTWARD_REF R ON R.DOC_REF = O.DOC_REF AND R.SITE_CODE = :p_site
                AND R.DEPT_CODE IN (SELECT A.DEPT_CODE FROM BCS_USER_DEPT_ACCESS A WHERE A.EMP_CODE = :p_emp)
          WHERE D.ID = TO_NUMBER(:p_id) AND D.STATUS = 'R' AND ROWNUM = 1",
        [':p_id' => $id, ':p_site' => $site, ':p_emp' => $empCode]
    );
    if (empty($rows)) {
        eppOutFail("This document is no longer there. Please reload.", [], 404);
    }
    $b = [':p_id' => $id];
    eppItemExec("UPDATE BCS_OUTWARD_DOCS SET STATUS = 'D' WHERE ID = TO_NUMBER(:p_id) AND STATUS = 'R'", $b);
    oci_commit($sql___func___con);
    apiResponse(true, "Document removed.", ['record' => eppOrfGet((string)$rows[0]['RID'], $site, $empCode)]);
} catch (Throwable $e) {
    oci_rollback($sql___func___con);
    error_log("deleteOutwardRefDoc: " . $e->getMessage());
    apiResponse(false, "Unable to remove the document. Nothing was changed.", null, 500);
}
