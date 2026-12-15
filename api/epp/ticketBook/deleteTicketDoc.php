<?php
/*
 * Ticket Booking / Ticket Booking Voucher: deletes a document (old ticket_book_sv.php?delticket).
 * Request:  POST { id: <document id> }
 * Response: { docs: the ticket's documents now }
 */

require_once __DIR__ . "/ticketCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}
eppTktAnyAccess($empCode, true);
$ctx = eppTktContext();
$id = trim((string)($data['id'] ?? ''));
if (!ctype_digit($id)) {
    apiResponse(false, "Document not found.", null, 404);
}
try {
    $row = multiRec(
        "SELECT D.DOC_PATH, D.TICKET_ID FROM BCS_TRVL_BILLS_DOC D
          WHERE D.ID = :p_id
            AND (EXISTS (SELECT 1 FROM BCS_TRVL_TICKET T WHERE T.ID = D.TICKET_ID AND T.SITE_CODE = :p_site)
                 OR EXISTS (SELECT 1 FROM BCS_TRVL_BILLS B WHERE B.ID = D.BILL_ID AND B.SITE_CODE = :p_site))",
        [':p_id' => $id, ':p_site' => $ctx['site']]
    );
    if (!$row) {
        apiResponse(false, "Document not found.", null, 404);
    }
    $b = [':p_id' => $id];
    eppItemExec("DELETE FROM BCS_TRVL_BILLS_DOC WHERE ID = :p_id", $b);
    if (!oci_commit($sql___func___con)) {
        throw new RuntimeException(oci_error($sql___func___con)['message'] ?? 'Commit failed.');
    }
    eppUploadDelete([eppTktStr($row[0]['DOC_PATH'])]);
    apiResponse(true, "Document deleted.", ['docs' => eppTktDocs(eppTktStr($row[0]['TICKET_ID']))]);
} catch (Throwable $e) {
    oci_rollback($sql___func___con);
    error_log("deleteTicketDoc: " . $e->getMessage());
    apiResponse(false, "Unable to delete the document.", null, 500);
}
