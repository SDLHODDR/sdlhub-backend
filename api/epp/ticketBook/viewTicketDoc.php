<?php
/*
 * Ticket Booking / Ticket Booking Voucher: opens a document of a ticket or bill of the EPP site.
 * Request: GET ?id=<document id>   (the path comes from the database)
 */

require_once __DIR__ . "/ticketCommon.php";

eppTktAnyAccess($empCode);
try {
    $id = trim((string)($_GET['id'] ?? ''));
    $ctx = eppTktContext();
    if (!ctype_digit($id)) {
        apiResponse(false, "Document not found.", null, 404);
    }
    $row = multiRec(
        "SELECT D.DOC_PATH, D.DOC_NAME FROM BCS_TRVL_BILLS_DOC D
          WHERE D.ID = :p_id
            AND (EXISTS (SELECT 1 FROM BCS_TRVL_TICKET T WHERE T.ID = D.TICKET_ID AND T.SITE_CODE = :p_site)
                 OR EXISTS (SELECT 1 FROM BCS_TRVL_BILLS B WHERE B.ID = D.BILL_ID AND B.SITE_CODE = :p_site))",
        [':p_id' => $id, ':p_site' => $ctx['site']]
    );
    if (!$row) {
        apiResponse(false, "Document not found.", null, 404);
    }
    eppUploadSend(eppTktStr($row[0]['DOC_PATH']), eppTktStr($row[0]['DOC_NAME']) ?: "document_{$id}");
} catch (Throwable $e) {
    error_log("viewTicketDoc: " . $e->getMessage());
    apiResponse(false, "Unable to open the document.", null, 500);
}
