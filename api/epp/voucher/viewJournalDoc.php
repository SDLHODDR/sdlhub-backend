<?php
/*
 * Voucher > Journal Voucher: opens a voucher's document (the path comes from the database).
 * Request: GET ?id=<TRAN_ID>
 */

require_once __DIR__ . "/journalCommon.php";

try {
    eppJvAccess($empCode);
    $ctx = eppVchContext();
    $jv = eppJvRow(eppItemText($_GET['id'] ?? ''), $ctx['site']);
    if (!$jv) {
        apiResponse(false, "Voucher not found.", null, 404);
    }
    eppUploadSend((string)$jv['TRAN_DOC_URL'], "jv_{$jv['TRAN_ID']}");
} catch (Throwable $e) {
    eppAcFail($e, "viewJournalDoc", "Unable to open the document.");
}
