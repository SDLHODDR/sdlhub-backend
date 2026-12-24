<?php
/*
 * Voucher > Netting of Journal Voucher: opens a voucher's document (the path comes from the database).
 * Request: GET ?id=<TRAN_ID>
 */

require_once __DIR__ . "/nettingCommon.php";

try {
    eppNjAccess($empCode);
    $ctx = eppVchContext();
    $jv = eppNjRow(eppItemText($_GET['id'] ?? ''), $ctx['site']);
    if (!$jv) {
        apiResponse(false, "Voucher not found.", null, 404);
    }
    eppUploadSend((string)$jv['TRAN_DOC_URL'], "jv_{$jv['TRAN_ID']}");
} catch (Throwable $e) {
    eppAcFail($e, "viewNettingDoc", "Unable to open the document.");
}
