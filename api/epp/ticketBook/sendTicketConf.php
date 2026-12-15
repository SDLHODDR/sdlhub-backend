<?php
/*
 * Ticket Booking: mails the booking confirmation to the person (old ticket_book_sv.php?sendMailConf).
 * Request:  POST { id: <ticket id> }
 * The person's office e-mail (else personal) gets the old mail with the ticket's documents
 * attached; the ticket is marked confirmed (BOOK_CONF 'Y', BOOK_CONF_ON).
 * Only when EPP_TICKET_MAIL=1 in .env: the mail sender (old mailbox_scheduler.php) reads the
 * attachments from the old EPP folder and can't see documents uploaded here yet.
 * Response: { mailed: true }
 */

require_once __DIR__ . "/ticketBookCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}
eppItemAccess($empCode, EPP_TKT_PROC, EPP_TKT_SCREEN, null, true);
if (($_ENV['EPP_TICKET_MAIL'] ?? '') !== '1') {
    apiResponse(false, "Sending ticket mails from the new EPP isn't switched on yet.", null, 503);
}
$ctx = eppTktContext();
$id = trim((string)($data['id'] ?? ''));
if (!ctype_digit($id)) {
    apiResponse(false, "Ticket not found.", null, 404);
}

try {
    $t = multiRec(
        "SELECT ID, EMP_CODE, PERSON_NAME, TRVL_MODE, TO_CHAR(TRVL_DPAR, 'DD-Mon-YYYY') AS DEPRDT,
                TO_CHAR(TRVL_DPAR, 'HH24MI') AS DEPR, TO_CHAR(TRVL_ARVL, 'HH24MI') AS ARVL,
                TRVL_TFNO, TRVL_PNR, TRVL_LOC_FROM, TRVL_LOC, TRVL_DESC
           FROM BCS_TRVL_TICKET WHERE ID = :p_id AND SITE_CODE = :p_site",
        [':p_id' => $id, ':p_site' => $ctx['site']]
    )[0] ?? null;
    if (!$t) {
        apiResponse(false, "This ticket is not of your EPP site.", null, 404);
    }
    $t = array_map('eppTktStr', $t);
    $email = '';
    if ($t['EMP_CODE'] !== '') {
        $email = eppTktStr(multiRec(
            "SELECT NVL(EMAIL_ID_OFF, EMAIL_ID_PER) AS E FROM BCS_EMPLOYEE WHERE EMP_CODE = :p_emp",
            [':p_emp' => $t['EMP_CODE']]
        )[0]['E'] ?? '');
    }
    if ($email === '') {
        apiResponse(false, "Mail send failed: the person has no e-mail address.", null, 400);
    }
    $attachments = array_map(fn($r) => eppTktStr($r['DOC_PATH']), multiRec(
        "SELECT DOC_PATH FROM BCS_TRVL_BILLS_DOC WHERE TICKET_ID = :p_id AND DOC_PATH IS NOT NULL ORDER BY ID",
        [':p_id' => $id]
    ) ?: []);
    [$subject, $body] = eppTktConfMail($t);
    eppTktQueueMail($email, $subject, $body, $attachments, 'MIS Admin', $empCode);
    $b = [':p_id' => $id];
    eppItemExec("UPDATE BCS_TRVL_TICKET SET BOOK_CONF = 'Y', BOOK_CONF_ON = SYSDATE WHERE ID = :p_id", $b);
    if (!oci_commit($sql___func___con)) {
        throw new RuntimeException(oci_error($sql___func___con)['message'] ?? 'Commit failed.');
    }
    apiResponse(true, "Mail sent successfully.", ['mailed' => true]);
} catch (Throwable $e) {
    oci_rollback($sql___func___con);
    error_log("sendTicketConf: " . $e->getMessage());
    apiResponse(false, "Mail send failed.", null, 500);
}
