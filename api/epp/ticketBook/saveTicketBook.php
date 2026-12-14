<?php
/*
 * Ticket Booking: add or change a ticket (old ticket_book_sv.php?saveData).
 * Request:  POST multipart { id ("" = add), BOOK_DATE, PERSON ("E:<code>" | "N:<name>"), EVENT_ID, SUPP_CODE,
 *           TRVL_MODE, TRVL_LOC_FROM, TRVL_LOC, TRVL_DESC, TRVL_DATE, TRVL_DPAR (HH:MM), TRVL_ARVL, ARVL_TIME,
 *           TRVL_TFNO, TRVL_CLASS, TRVL_PNR, REMARKS, PERS_BOOK (Y/N), TRVL_CANCEL (Y/N, change only),
 *           TRVL_NOTUSE (Y/N, change only, not when billed), DOC_PATH[] (files) }
 * As the old page, a change puts the ticket back to booked (STATUS 'A', voucher flag cleared);
 * "Not in Use" makes it 'X'. Dates are Y-m-d. All or nothing.
 * Response: the ticket (as getTicketBook.php?kind=ticket); field errors as errors: { FIELD: message }.
 */

require_once __DIR__ . "/ticketBookCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}
eppItemAccess($empCode, EPP_TKT_PROC, EPP_TKT_SCREEN, null, true);
$ctx = eppTktContext();
$site = $ctx['site'];
$in = $_POST ?: $data;

$id = trim((string)($in['id'] ?? ''));
$old = null;
if ($id !== '') {
    $old = eppTktGet($id, $site);
    if (!$old) {
        apiResponse(false, "This ticket is not of your EPP site.", null, 404);
    }
}

$v = [];
$errors = [];
$text = ['TRVL_LOC_FROM' => 100, 'TRVL_LOC' => 100, 'TRVL_DESC' => 100, 'TRVL_TFNO' => 50, 'TRVL_CLASS' => 50, 'TRVL_PNR' => 50, 'REMARKS' => 100];
foreach ($text as $k => $max) {
    $v[$k] = eppItemText($in[$k] ?? '');
    if (mb_strlen($v[$k]) > $max) {
        $errors[$k] = "At most {$max} characters.";
    }
}
foreach (['BOOK_DATE', 'TRVL_DATE', 'TRVL_ARVL'] as $k) {
    $raw = trim((string)($in[$k] ?? ''));
    $v[$k] = eppTktDate($raw);
    if ($raw !== '' && $v[$k] === '') {
        $errors[$k] = "Please enter a valid date.";
    }
}
foreach (['TRVL_DPAR', 'ARVL_TIME'] as $k) {
    $raw = trim((string)($in[$k] ?? ''));
    $v[$k] = eppTktTime($raw);
    if ($raw !== '' && $v[$k] === '') {
        $errors[$k] = "Time as HH:MM (24 hours), e.g. 20:55.";
    }
}
foreach (['PERSON', 'EVENT_ID', 'SUPP_CODE', 'TRVL_MODE'] as $k) {
    $v[$k] = trim((string)($in[$k] ?? ''));
}
foreach (['PERS_BOOK', 'TRVL_CANCEL', 'TRVL_NOTUSE'] as $k) {
    $v[$k] = ($in[$k] ?? '') === 'Y' ? 'Y' : 'N';
}
$need = [
    'BOOK_DATE' => "Please select the date.", 'PERSON' => "Please select the person.", 'EVENT_ID' => "Please select the event.",
    'SUPP_CODE' => "Please select the supplier.", 'TRVL_MODE' => "Please select the mode.",
    'TRVL_LOC_FROM' => "Please enter travelling from.", 'TRVL_LOC' => "Please enter travelling to.",
    'TRVL_DESC' => "Please select the transportation name.", 'TRVL_DATE' => "Please select the date of travelling.",
    'TRVL_TFNO' => "Please enter the train / flight number.", 'TRVL_CLASS' => "Please select the class.", 'TRVL_PNR' => "Please enter the PNR.",
];
foreach ($need as $k => $msg) {
    if ($v[$k] === '' && !isset($errors[$k])) {
        $errors[$k] = $msg;
    }
}
if ($v['ARVL_TIME'] !== '' && $v['TRVL_ARVL'] === '' && !isset($errors['TRVL_ARVL'])) {
    $errors['TRVL_ARVL'] = "Please select the date of arrival for the arrival time.";
}
if ($v['TRVL_MODE'] !== '' && !isset(EPP_TKT_MODES[$v['TRVL_MODE']])) {
    $errors['TRVL_MODE'] = "Please select from the list.";
}
if ($v['EVENT_ID'] !== '' && !multiRec("SELECT 1 AS OK FROM BCS_EVENTS WHERE TO_CHAR(EVENT_ID) = :p_ev", [':p_ev' => $v['EVENT_ID']])) {
    $errors['EVENT_ID'] = "Please select from the list.";
}
if ($v['SUPP_CODE'] !== '' && !in_array($v['SUPP_CODE'], array_column(eppTktSuppliers($site), 'value'), true)
    && !($old && eppTktStr($old['SUPP_CODE']) === $v['SUPP_CODE'])) {
    $errors['SUPP_CODE'] = "Please select a supplier of the site.";
}

// The person: an employee / inward person, or a free name.
$personCode = null;
$personName = '';
if ($v['PERSON'] !== '' && !isset($errors['PERSON'])) {
    if (strpos($v['PERSON'], 'E:') === 0) {
        $code = trim(substr($v['PERSON'], 2));
        $p = multiRec(
            "SELECT EMP_CODE, EMP_FNAME || ' ' || EMP_LNAME AS NM FROM BCS_EMPLOYEE WHERE EMP_CODE = :p_code
             UNION ALL
             SELECT EMP_CODE, EMP_DESC AS NM FROM BCS_INWARD_EMPMST WHERE EMP_CODE = :p_code",
            [':p_code' => $code]
        );
        if (!$p || mb_strlen($code) > 10) {
            $errors['PERSON'] = "Please select from the list.";
        } else {
            $personCode = $code;
            $personName = eppItemText(eppTktStr($p[0]['NM']));
        }
    } elseif (strpos($v['PERSON'], 'N:') === 0) {
        $personName = eppItemText(substr($v['PERSON'], 2));
        if ($personName === '') {
            $errors['PERSON'] = "Please select the person.";
        }
    } else {
        $errors['PERSON'] = "Please select from the list.";
    }
    if (!isset($errors['PERSON']) && mb_strlen($personName) > 100) {
        $errors['PERSON'] = "The name can be at most 100 characters.";
    }
}
if ($errors) {
    apiResponse(false, reset($errors), null, 400, $errors);
}
$files = eppUploadFiles('DOC_PATH', EPP_UPLOAD_DOCS, 10);

$stored = [];
try {
    $b = [
        ':p_book' => $v['BOOK_DATE'], ':p_emp' => $personCode, ':p_name' => mb_substr($personName, 0, 100),
        ':p_supp' => $v['SUPP_CODE'], ':p_mode' => $v['TRVL_MODE'], ':p_tdate' => $v['TRVL_DATE'],
        ':p_loc' => $v['TRVL_LOC'], ':p_from' => $v['TRVL_LOC_FROM'],
        ':p_dpar' => $v['TRVL_DATE'] . ' ' . ($v['TRVL_DPAR'] ?: '00:00'),
        ':p_arvl' => $v['TRVL_ARVL'] !== '' ? $v['TRVL_ARVL'] . ' ' . ($v['ARVL_TIME'] ?: '00:00') : '',
        ':p_class' => $v['TRVL_CLASS'], ':p_desc' => $v['TRVL_DESC'], ':p_tfno' => $v['TRVL_TFNO'], ':p_pnr' => $v['TRVL_PNR'],
        ':p_rem' => $v['REMARKS'], ':p_pers' => $v['PERS_BOOK'] === 'Y' ? 'Y' : '', ':p_event' => $v['EVENT_ID'],
        ':p_by' => mb_substr(mb_strtoupper($empCode), 0, 10),
    ];
    $dpar = "TO_DATE(:p_dpar, 'YYYY-MM-DD HH24:MI')";
    $arvl = "TO_DATE(:p_arvl, 'YYYY-MM-DD HH24:MI')";

    if ($old) {
        $b[':p_cancel'] = $v['TRVL_CANCEL'] === 'Y' ? 'Y' : '';
        $b[':p_id'] = $id;
        eppItemExec(
            "UPDATE BCS_TRVL_TICKET SET
                BOOK_DATE = TO_DATE(:p_book, 'YYYY-MM-DD'), EMP_CODE = :p_emp, PERSON_NAME = :p_name, SUPP_CODE = :p_supp,
                TRVL_MODE = :p_mode, TRVL_DATE = TO_DATE(:p_tdate, 'YYYY-MM-DD'), TRVL_LOC = :p_loc, TRVL_LOC_FROM = :p_from,
                TRVL_DPAR = {$dpar}, TRVL_ARVL = {$arvl}, TRVL_CLASS = :p_class, TRVL_DESC = :p_desc, TRVL_TFNO = :p_tfno,
                TRVL_PNR = :p_pnr, REMARKS = :p_rem, PERS_BOOK = :p_pers, TRVL_CANCEL = :p_cancel, EVENT_ID = TO_NUMBER(:p_event),
                STATUS = 'A', VOUCH_CREATED = NULL, CHG_ON = SYSDATE, CHG_BY = :p_by
              WHERE ID = :p_id",
            $b
        );
        if ($v['TRVL_NOTUSE'] === 'Y' && (int)$old['BILLED'] === 0) {
            $nb = [':p_id' => $id];
            eppItemExec("UPDATE BCS_TRVL_TICKET SET STATUS = 'X' WHERE ID = :p_id", $nb);
        }
        $msg = "Ticket updated.";
    } else {
        $b[':p_site'] = $site;
        $b[':p_new'] = '';
        eppTaskExec(
            "INSERT INTO BCS_TRVL_TICKET (BOOK_DATE, EMP_CODE, PERSON_NAME, SUPP_CODE, TRVL_MODE, TRVL_DATE, TRVL_LOC, TRVL_LOC_FROM,
                    TRVL_DPAR, TRVL_ARVL, TRVL_CLASS, TRVL_DESC, TRVL_TFNO, TRVL_PNR, EVENT_ID, REMARKS, PERS_BOOK, STATUS,
                    SITE_CODE, VOUCH_CREATED, CHG_ON, CHG_BY)
             VALUES (TO_DATE(:p_book, 'YYYY-MM-DD'), :p_emp, :p_name, :p_supp, :p_mode, TO_DATE(:p_tdate, 'YYYY-MM-DD'), :p_loc, :p_from,
                    {$dpar}, {$arvl}, :p_class, :p_desc, :p_tfno, :p_pnr, TO_NUMBER(:p_event), :p_rem, :p_pers, 'A',
                    :p_site, NULL, SYSDATE, :p_by)
             RETURNING TO_CHAR(ID) INTO :p_new",
            $b,
            [':p_new']
        );
        $id = trim((string)$b[':p_new']);
        $msg = "Ticket saved.";
    }

    $stored = eppTktSaveDocs($files, $id, null, $empCode);

    if (!oci_commit($sql___func___con)) {
        throw new RuntimeException(oci_error($sql___func___con)['message'] ?? 'Commit failed.');
    }
    apiResponse(true, $msg, eppTkbRecord(eppTktGet($id, $site)));
} catch (Throwable $e) {
    oci_rollback($sql___func___con);
    eppUploadDelete($stored);
    error_log("saveTicketBook: " . $e->getMessage());
    apiResponse(false, "Unable to save the ticket.", null, 500);
}
