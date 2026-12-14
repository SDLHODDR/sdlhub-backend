<?php
/*
 * Ticket Booking Voucher: attaches documents to a ticket of a bill (old ticket_voucher_det.php /
 * ticket_book_sv.php?saveDoc). Documents are kept with BILL_ID and TICKET_ID.
 * Request:  POST multipart { billId, ticketId, DOC_PATH[] (files) }
 * Response: { docs: the ticket's documents now }
 */

require_once __DIR__ . "/ticketVoucherCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}
eppItemAccess($empCode, EPP_TKV_PROC, EPP_TKV_SCREEN, null, true);
$ctx = eppTktContext();
$in = $_POST ?: $data;
$bill = eppTkvGetBill(trim((string)($in['billId'] ?? '')), $ctx['site']);
if (!$bill) {
    apiResponse(false, "This bill is not of your EPP site.", null, 404);
}
$ticketId = trim((string)($in['ticketId'] ?? ''));
if (!in_array($ticketId, array_map(fn($t) => eppTktStr($t['ID']), eppTkvTickets($bill, $ctx['site'])), true)) {
    apiResponse(false, "This ticket is not on the bill. Please reload.", null, 409);
}
$files = eppUploadFiles('DOC_PATH', EPP_UPLOAD_DOCS, 10);
if (!$files) {
    apiResponse(false, "Please choose the documents.", null, 400, ['DOC_PATH' => "Please choose the documents."]);
}
$stored = [];
try {
    $stored = eppTktSaveDocs($files, $ticketId, $bill['ID'], $empCode);
    if (!oci_commit($sql___func___con)) {
        throw new RuntimeException(oci_error($sql___func___con)['message'] ?? 'Commit failed.');
    }
    apiResponse(true, count($files) . " document(s) attached.", ['docs' => eppTktDocs($ticketId)]);
} catch (Throwable $e) {
    oci_rollback($sql___func___con);
    eppUploadDelete($stored);
    error_log("saveTicketVoucherDocs: " . $e->getMessage());
    apiResponse(false, "Unable to attach the documents.", null, 500);
}
