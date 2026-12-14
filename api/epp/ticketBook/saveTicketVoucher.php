<?php
/*
 * Ticket Booking Voucher: add or change a bill's header (old ticket_book_sv.php?saveVouch).
 * Request:  POST { id ("" = add), TRAN_DATE, SUPP_CODE, REF_NO, REF_DATE, TRAN_TYPE (I/C), REMARKS, PERS_BOOK (Y/N) }
 * The transaction date must be in the chosen EPP year. A change keeps the bill un-posted
 * (STATUS 'N'); changing the supplier, type or personal flag drops its lines (they were for the
 * old ones). Posted bills can't be changed.
 * Response: { bill (as getTicketVoucher.php?kind=bill), bills }; field errors as errors: { FIELD: message }.
 */

require_once __DIR__ . "/ticketVoucherCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}
eppItemAccess($empCode, EPP_TKV_PROC, EPP_TKV_SCREEN, null, true);
$ctx = eppTktContext();
$site = $ctx['site'];

$id = trim((string)($data['id'] ?? ''));
$old = null;
if ($id !== '') {
    $old = eppTkvGetBill($id, $site);
    if (!$old) {
        apiResponse(false, "This bill is not of your EPP site.", null, 404);
    }
    if ($old['STATUS'] === 'C') {
        apiResponse(false, "This bill is already posted and can't be changed.", null, 409);
    }
}

$v = [
    'TRAN_DATE' => eppTktDate($data['TRAN_DATE'] ?? ''),
    'REF_DATE'  => eppTktDate($data['REF_DATE'] ?? ''),
    'SUPP_CODE' => trim((string)($data['SUPP_CODE'] ?? '')),
    'TRAN_TYPE' => trim((string)($data['TRAN_TYPE'] ?? '')),
    'REF_NO'    => eppItemText($data['REF_NO'] ?? ''),
    'REMARKS'   => eppItemText($data['REMARKS'] ?? ''),
    'PERS_BOOK' => ($data['PERS_BOOK'] ?? '') === 'Y' ? 'Y' : '',
];
$errors = [];
$need = ['TRAN_DATE' => "Please select the tran date.", 'SUPP_CODE' => "Please select the supplier.", 'REF_NO' => "Please enter the bill no.",
    'REF_DATE' => "Please select the bill date.", 'TRAN_TYPE' => "Please select the type."];
foreach ($need as $k => $msg) {
    if ($v[$k] === '') {
        $errors[$k] = $msg;
    }
}
if (!isset($errors['TRAN_DATE']) && ($v['TRAN_DATE'] < $ctx['frDate'] || $v['TRAN_DATE'] > $ctx['toDate'])) {
    $errors['TRAN_DATE'] = "The tran date must be in the EPP year you chose.";
}
if (mb_strlen($v['REF_NO']) > 15) {
    $errors['REF_NO'] = "At most 15 characters.";
}
if (mb_strlen($v['REMARKS']) > 100) {
    $errors['REMARKS'] = "At most 100 characters.";
}
if ($v['TRAN_TYPE'] !== '' && !isset(EPP_TKV_TYPES[$v['TRAN_TYPE']])) {
    $errors['TRAN_TYPE'] = "Please select from the list.";
}
if ($v['SUPP_CODE'] !== '' && !in_array($v['SUPP_CODE'], array_column(eppTktSuppliers($site, true), 'value'), true)
    && !($old && $old['SUPP_CODE'] === $v['SUPP_CODE'])) {
    $errors['SUPP_CODE'] = "Please select a supplier of the site.";
}
if ($errors) {
    apiResponse(false, reset($errors), null, 400, $errors);
}

try {
    $b = [
        ':p_tdate' => $v['TRAN_DATE'], ':p_supp' => $v['SUPP_CODE'], ':p_type' => $v['TRAN_TYPE'], ':p_ref' => $v['REF_NO'],
        ':p_rdate' => $v['REF_DATE'], ':p_rem' => $v['REMARKS'], ':p_pers' => $v['PERS_BOOK'],
        ':p_by' => mb_substr(mb_strtoupper($empCode), 0, 10),
    ];
    if ($old) {
        eppTkvLock($id);
        $b[':p_id'] = $id;
        eppItemExec(
            "UPDATE BCS_TRVL_BILLS SET PERS_BOOK = :p_pers, TRAN_DATE = TO_DATE(:p_tdate, 'YYYY-MM-DD'), SUPP_CODE = :p_supp,
                    TRAN_TYPE = :p_type, REF_NO = :p_ref, REF_DATE = TO_DATE(:p_rdate, 'YYYY-MM-DD'), REMARKS = :p_rem,
                    STATUS = 'N', CHG_ON = SYSDATE, CHG_BY = :p_by
              WHERE ID = :p_id AND NVL(STATUS, 'N') <> 'C'",
            $b
        );
        if ($old['SUPP_CODE'] !== $v['SUPP_CODE'] || $old['TRAN_TYPE'] !== $v['TRAN_TYPE'] || ($old['PERS_BOOK'] === 'Y') !== ($v['PERS_BOOK'] === 'Y')) {
            $db = [':p_id' => $id];
            eppItemExec("DELETE FROM BCS_TRVL_BILLS_DET WHERE BILL_ID = :p_id", $db);
            eppTkvUpdateTotals($id);
        }
        $msg = "Bill updated.";
    } else {
        $b[':p_site'] = $site;
        $b[':p_new'] = '';
        eppTaskExec(
            "INSERT INTO BCS_TRVL_BILLS (TRAN_DATE, SITE_CODE, SUPP_CODE, TRAN_TYPE, REF_NO, REF_DATE, AMOUNT, SERV_AMT, TAX_AMT,
                    NET_AMT, REMARKS, STATUS, PERS_BOOK, CHG_ON, CHG_BY)
             VALUES (TO_DATE(:p_tdate, 'YYYY-MM-DD'), :p_site, :p_supp, :p_type, :p_ref, TO_DATE(:p_rdate, 'YYYY-MM-DD'), 0, 0, 0,
                    0, :p_rem, 'N', :p_pers, SYSDATE, :p_by)
             RETURNING TO_CHAR(ID) INTO :p_new",
            $b,
            [':p_new']
        );
        $id = trim((string)$b[':p_new']);
        $msg = "Bill saved. Now tick its tickets below.";
    }
    if (!oci_commit($sql___func___con)) {
        throw new RuntimeException(oci_error($sql___func___con)['message'] ?? 'Commit failed.');
    }
    apiResponse(true, $msg, ['bill' => eppTkvRecord(eppTkvGetBill($id, $site), $ctx), 'bills' => eppTkvBills($ctx)]);
} catch (Throwable $e) {
    oci_rollback($sql___func___con);
    error_log("saveTicketVoucher: " . $e->getMessage());
    apiResponse(false, "Unable to save the bill.", null, 500);
}
