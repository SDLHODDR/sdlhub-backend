<?php
/*
 * Voucher > Miscellaneous / Advance Voucher: opens a voucher's document (the path comes from the database).
 * Request: GET ?kind=&id=<TRAN_ID>
 */

require_once __DIR__ . "/miscCommon.php";

try {
    $kind = eppMvKind($_GET['kind'] ?? '');
    eppMvAccess($empCode, $kind);
    $ctx = eppVchContext();
    $mv = eppMvRow($kind, eppItemText($_GET['id'] ?? ''), $ctx['site']);
    if (!$mv) {
        apiResponse(false, "Voucher not found.", null, 404);
    }
    $doc = multiRec(
        "SELECT DOC_NAME, DOC_PATH FROM BCS_TRAN_DOC WHERE TRAN_ID = :p_id AND TRAN_SER = :p_ser
          UNION
         SELECT DC.DOC_NAME, DC.DOC_PATH FROM BCS_TRVL_BILLS B
           JOIN BCS_TRVL_BILLS_DET D ON B.ID = D.BILL_ID
           JOIN BCS_TRVL_BILLS_DOC DC ON DC.TICKET_ID = D.TICKET_ID
          WHERE B.VOUCHER_NO = :p_id",
        [':p_id' => $mv['TRAN_ID'], ':p_ser' => EPP_MV_DOC_SER]
    )[0] ?? null;
    eppUploadSend((string)($doc['DOC_PATH'] ?? ''), (string)($doc['DOC_NAME'] ?? '') ?: "mv_{$mv['TRAN_ID']}");
} catch (Throwable $e) {
    eppAcFail($e, "viewMiscDoc", "Unable to open the document.");
}
