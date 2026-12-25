<?php
/*
 * Payment > Direct Payment: opens a payment's document (the path comes from the database).
 * Request: GET ?id=<TRAN_ID>
 */

require_once __DIR__ . "/dpCommon.php";

try {
    eppDpAccess($empCode);
    $ctx = eppVchContext();
    $dp = eppDpRow(eppItemText($_GET['id'] ?? ''), $ctx['site']);
    if (!$dp) {
        apiResponse(false, "Payment not found.", null, 404);
    }
    $doc = eppDpDoc($dp['TRAN_ID']);
    eppUploadSend((string)($doc['DOC_PATH'] ?? ''), (string)($doc['DOC_NAME'] ?? '') ?: "dp_{$dp['TRAN_ID']}");
} catch (Throwable $e) {
    eppAcFail($e, "viewDirectPaymentDoc", "Unable to open the document.");
}
