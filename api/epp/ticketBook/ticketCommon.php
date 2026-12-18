<?php
/*
 * EPP > Admin > Transaction > Ticket Booking and Ticket Booking Voucher (old ticket_book.php,
 * ticket_voucher.php, ticket_voucher_det.php, ticket_book_sv.php). Shared helpers.
 *
 * Tickets: BCS_TRVL_TICKET (of the chosen EPP site), their documents BCS_TRVL_BILLS_DOC
 * (TICKET_ID; a bill's documents also carry BILL_ID). Supplier bills: BCS_TRVL_BILLS with
 * one BCS_TRVL_BILLS_DET line per ticket. IDs come from triggers.
 *
 * Documents uploaded here are kept under uploads/epp/tickets; old ones
 * (assets/tran_doc/ticket_voucher/...) open only when EPP_OLD_ROOT is set.
 */

require_once __DIR__ . "/../item/itemCommon.php";
require_once __DIR__ . "/../common/eppUpload.php";

const EPP_TKT_PROC = 'ticket_book';
const EPP_TKT_SCREEN = 'Ticket Booking';
const EPP_TKV_PROC = 'ticket_voucher';
const EPP_TKV_SCREEN = 'Ticket Booking Voucher';
const EPP_TKT_MODES = ['F' => 'Flight', 'T' => 'Train', 'B' => 'Bus'];

/** The chosen EPP site, year and company; stops when not chosen. */
function eppTktContext(): array
{
    $ctx = $_SESSION['epp_context'] ?? null;
    if (empty($ctx['site'])) {
        apiResponse(false, "Please choose your EPP year and site first.", null, 400);
    }
    $site = (string)$ctx['site'];
    $fin = multiRec("SELECT TRIM(FIN_ENTITY) AS F FROM BCS_SITE WHERE SITE_CODE = :p_site", [':p_site' => $site]);
    return [
        'site'   => $site,
        'year'   => trim((string)($ctx['year'] ?? '')),
        'frDate' => (string)($ctx['frDate'] ?? ''),
        'toDate' => (string)($ctx['toDate'] ?? ''),
        'fin'    => (string)($fin[0]['F'] ?? ''),
    ];
}

/** Decoded, trimmed string. */
function eppTktStr($v): string
{
    return trim(html_entity_decode((string)($v ?? ''), ENT_QUOTES));
}

/** Rows {V, D} -> [{value, label}] ($join: "V - D"). */
function eppTktOpts(array $rows, bool $join = true): array
{
    return array_map(function ($r) use ($join) {
        $v = eppTktStr($r['V']);
        $d = eppTktStr($r['D'] ?? '');
        return ['value' => $v, 'label' => $join && $d !== '' && $d !== $v ? "{$v} - {$d}" : ($d !== '' ? $d : $v)];
    }, $rows);
}

/** A Y-m-d date or ''. */
function eppTktDate($value): string
{
    $value = trim((string)$value);
    $d = DateTime::createFromFormat('!Y-m-d', $value);
    return ($d && $d->format('Y-m-d') === $value) ? $value : '';
}

/** An HH:MM time or ''. */
function eppTktTime($value): string
{
    $value = trim((string)$value);
    return preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $value) ? $value : '';
}

/** A number as text ('' = 0), at most 2 decimals; null when not a number. */
function eppTktNum($value): ?string
{
    $value = trim(str_replace(',', '', (string)$value));
    if ($value === '') {
        return '0';
    }
    return preg_match('/^-?\d{1,13}(\.\d{1,2})?$/', $value) ? $value : null;
}

/** Suppliers of the site (active, not black-listed): [{value, label}]. $withTickets: only those with tickets. */
function eppTktSuppliers(string $site, bool $withTickets = false): array
{
    $join = $withTickets ? "AND EXISTS (SELECT 1 FROM BCS_TRVL_TICKET T WHERE T.SUPP_CODE = A.SUPP_CODE)" : '';
    return eppTktOpts(multiRec(
        "SELECT A.SUPP_CODE AS V, A.SUPP_NAME AS D
           FROM BCS_SUPPLIER A JOIN BCS_SITE_SUPPLIER B ON B.SUPP_CODE = A.SUPP_CODE
          WHERE B.SITE_CODE = :p_site AND A.STATUS = 'A' AND NVL(A.BLACK_LIST, 'N') = 'N' {$join}
          ORDER BY A.SUPP_NAME",
        [':p_site' => $site]
    ) ?: []);
}

/** Documents of a ticket (or of a bill's ticket): [{id, name}]. */
function eppTktDocs(string $ticketId): array
{
    return array_map(fn($r) => [
        'id'   => eppTktStr($r['ID']),
        'name' => basename(str_replace('\\', '/', eppTktStr($r['NM']))) ?: 'Document',
        'billId' => eppTktStr($r['BILL_ID']),
    ], multiRec(
        "SELECT ID, NVL(DOC_NAME, DOC_PATH) AS NM, BILL_ID FROM BCS_TRVL_BILLS_DOC WHERE TICKET_ID = :p_tkt AND DOC_PATH IS NOT NULL ORDER BY ID",
        [':p_tkt' => $ticketId]
    ) ?: []);
}

/** Stores uploaded documents for a ticket (and bill) in the open transaction; returns the stored paths. */
function eppTktSaveDocs(array $files, string $ticketId, ?string $billId, string $empCode): array
{
    $stored = [];
    $by = mb_substr(mb_strtoupper($empCode), 0, 10);
    foreach ($files as $f) {
        $path = eppUploadStore($f, 'tickets', 't' . $ticketId . '_');
        $stored[] = $path;
        $name = mb_substr(pathinfo($f['name'], PATHINFO_FILENAME) ?: 'document', 0, 100);
        $b = [':p_bill' => $billId, ':p_tkt' => $ticketId, ':p_path' => $path, ':p_name' => $name, ':p_by' => $by];
        eppItemExec(
            "INSERT INTO BCS_TRVL_BILLS_DOC (BILL_ID, TICKET_ID, DOC_PATH, DOC_NAME, CHG_ON, CHG_BY)
             VALUES (TO_NUMBER(:p_bill), TO_NUMBER(:p_tkt), :p_path, :p_name, SYSDATE, :p_by)",
            $b
        );
    }
    return $stored;
}

/** A ticket of the site (row) or null. */
function eppTktGet(string $id, string $site): ?array
{
    if (!ctype_digit($id)) {
        return null;
    }
    return multiRec(
        "SELECT ID, TO_CHAR(BOOK_DATE, 'YYYY-MM-DD') AS BOOK_DATE, EMP_CODE, PERSON_NAME, EVENT_ID, SUPP_CODE, TRVL_MODE,
                TO_CHAR(TRVL_DATE, 'YYYY-MM-DD') AS TRVL_DATE, TO_CHAR(TRVL_DPAR, 'HH24:MI') AS DPAR_TIME,
                TO_CHAR(TRVL_ARVL, 'YYYY-MM-DD') AS ARVL_DATE, TO_CHAR(TRVL_ARVL, 'HH24:MI') AS ARVL_TIME,
                TRVL_LOC_FROM, TRVL_LOC, TRVL_DESC, TRVL_TFNO, TRVL_CLASS, TRVL_PNR, REMARKS, PERS_BOOK, TRVL_CANCEL,
                STATUS, BOOK_CONF, TO_CHAR(CHG_ON, 'DD-Mon-YYYY') AS CHG_ON, CHG_BY,
                (SELECT COUNT(*) FROM BCS_TRVL_BILLS_DET D WHERE D.TICKET_ID = T.ID) AS BILLED
           FROM BCS_TRVL_TICKET T WHERE ID = :p_id AND SITE_CODE = :p_site",
        [':p_id' => $id, ':p_site' => $site]
    )[0] ?? null;
}

/** The mail for a ticket's booking confirmation (old ticket_book_sv.php?sendMailConf). */
function eppTktConfMail(array $t): array
{
    $mode = EPP_TKT_MODES[$t['TRVL_MODE']] ?? '';
    $subject = 'Ticket Booking Confirmation ' . $t['TRVL_LOC_FROM'] . ' to  ' . $t['TRVL_LOC'] . '  dated-' . $t['DEPRDT'];
    $body = '
		To, ' . $t['PERSON_NAME'] . '<br><br>

		Your ' . $t['TRVL_LOC_FROM'] . ' to ' . $t['TRVL_LOC'] . ' ' . $mode . ' is confirmed.<br><br>

		Your ticket is attached along with this email.<br><br>

		' . $t['TRVL_DESC'] . ' - ' . $t['TRVL_TFNO'] . '<br><br>

		' . $t['TRVL_LOC_FROM'] . ' to  ' . $t['TRVL_LOC'] . ' <br><br>

		' . $t['DEPRDT'] . ',&nbsp;&nbsp;&nbsp;  Dep : ' . $t['DEPR'] . ' - Arr : ' . ($t['ARVL'] === '0000' || $t['ARVL'] === '' ? '-' : $t['ARVL']) . '<br><br>

		PNR : ' . $t['TRVL_PNR'] . '<br><br>

		<br><br>

		Regards<br>
		Administrator<br>
		<br><br>

		Note: This is a system generated Email, please do not reply to it. It is also subject to E & O.E.<br><br>';
    return [$subject, $body];
}

/** Queues one mail in BCS_MAILBOX_EPP (body in 3500-character parts, as the old bcs_bulk_mail). */
function eppTktQueueMail(string $to, string $subject, string $body, array $attachments, string $descr, string $empCode): void
{
    $mb = [':p_sub' => mb_substr(trim($subject), 0, 500), ':p_by' => mb_substr(mb_strtoupper($empCode), 0, 10), ':p_descr' => mb_substr($descr, 0, 50), ':o_id' => ''];
    for ($i = 0; $i < 5; $i++) {
        $mb[":p_b{$i}"] = trim(substr($body, $i * 3500, 3500));
    }
    eppTaskExec(
        "INSERT INTO BCS_MAILBOX_EPP (SUBJECT, MAIL_BODY, MAIL_BODY1, MAIL_BODY2, MAIL_BODY3, MAIL_BODY4, ATTACHMENT, STATUS, CHG_ON, CHG_BY, MAIL_DESCR)
         VALUES (:p_sub, :p_b0, :p_b1, :p_b2, :p_b3, :p_b4, NULL, 'N', SYSDATE, :p_by, :p_descr) RETURNING TO_CHAR(ID) INTO :o_id",
        $mb,
        [':o_id']
    );
    foreach ($attachments as $att) {
        $ab = [':p_id' => $mb[':o_id'], ':p_att' => $att];
        eppTaskExec("INSERT INTO BCS_MAILBOX_EPP_ATTACHMENT (MAIL_ID, ATTACHMENT) VALUES (TO_NUMBER(:p_id), :p_att)", $ab);
    }
    $db = [':p_id' => $mb[':o_id'], ':p_to' => $to];
    eppTaskExec("INSERT INTO BCS_MAILBOX_EPP_DETAILS (MAIL_ID, EMAIL_TO, EMAIL_CC, EMAIL_BCC) VALUES (TO_NUMBER(:p_id), :p_to, NULL, NULL)", $db);
}

/** Access by either ticket screen (documents are shared by both); stops with 403 otherwise. */
function eppTktAnyAccess(string $empCode, bool $needEdit = false): void
{
    $menu = multiRec(
        "SELECT 1 AS OK
           FROM BCS_USER_RIGHTS B
           JOIN BCS_PROFILE_MENU C ON C.PROFILE_ID = B.PROFILE_ID AND C.STATUS = 'A'
           JOIN BCS_SUBMENU F ON F.ID = C.SUB_MENU_ID AND F.STATUS = 'A'
          WHERE TRIM(B.USER_CODE) = :p_emp_code AND NVL(B.STATUS, 'A') = 'A'
            AND (LOWER(TRIM(F.PROC)) LIKE 'ticket_book%' OR LOWER(TRIM(F.PROC)) LIKE 'ticket_voucher%')
            AND ROWNUM = 1",
        [':p_emp_code' => $empCode]
    );
    if (empty($menu)) {
        apiResponse(false, $needEdit ? "You can't change ticket documents." : "You don't have access to ticket documents.", null, 403);
    }
}
