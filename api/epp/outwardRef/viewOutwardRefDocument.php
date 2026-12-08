<?php
/*
 * Outward Reference: opens a document of a reference in the user's departments.
 * Request: GET ?id=<document id>
 */

require_once __DIR__ . "/outwardRefCommon.php";

try {
    [$site] = eppOrfContext();
    eppOutSendDocument(
        (int)($_GET['id'] ?? 0),
        $site,
        "AND EXISTS (SELECT 1 FROM BCS_OUTWARD_REF R WHERE R.DOC_REF = O.DOC_REF AND R.SITE_CODE = :p_site
                      AND R.DEPT_CODE IN (SELECT A.DEPT_CODE FROM BCS_USER_DEPT_ACCESS A WHERE A.EMP_CODE = :p_emp))",
        [':p_emp' => $empCode]
    );
} catch (Throwable $e) {
    error_log("viewOutwardRefDocument: " . $e->getMessage());
    apiResponse(false, "Unable to open the document.", null, 500);
}
