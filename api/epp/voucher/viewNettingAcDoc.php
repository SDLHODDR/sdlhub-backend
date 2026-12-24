<?php
/*
 * Voucher > Netting Off JV - Ac: opens a voucher's document (the path comes from the database).
 * Request: GET ?id=<TRAN_ID>
 */

require_once __DIR__ . "/nettingAcCommon.php";

try {
    eppNaAccess($empCode);
    $ctx = eppVchContext();
    $jv = eppNaRow(eppItemText($_GET['id'] ?? ''), $ctx['site']);
    if (!$jv) {
        apiResponse(false, "Voucher not found.", null, 404);
    }
    eppUploadSend((string)$jv['TRAN_DOC_URL'], "jv_{$jv['TRAN_ID']}");
} catch (Throwable $e) {
    eppAcFail($e, "viewNettingAcDoc", "Unable to open the document.");
}
