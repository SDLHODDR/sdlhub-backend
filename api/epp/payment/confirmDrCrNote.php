<?php
/*
 * Payment > Debit / Credit Note Pay (old drcr_note_sv.php confirm, see dnCommon.php): confirms a
 * debit note with the supplier's credit note no / date, posts it (DRNPAY) and makes its payable.
 * Request:  POST { tranId, suppNote, suppNoteDate }
 * Response: the page (getDrCrNote.php ?supp=) with note: the note confirmed.
 */

require_once __DIR__ . "/dnCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppDnAccess($empCode, true);
    $ctx = eppVchContext();
    $dn = eppDnRow(eppItemText($data['tranId'] ?? ''), $ctx['site']);
    if (!$dn) {
        apiResponse(false, "This note isn't there any more. Please reload the page.", null, 404);
    }
    if ($dn['C'] !== 'N') {
        apiResponse(false, "Debit note {$dn['TRAN_ID']} is already confirmed.", null, 409);
    }
    if ($dn['TRAN_DATE'] < $ctx['yearStart'] || $dn['TRAN_DATE'] > $ctx['yearEnd']) {
        apiResponse(false, "Debit note {$dn['TRAN_ID']} is dated in another year. Please choose that year to confirm it.", null, 409);
    }
    if ((string)$dn['PO'] === '' || (string)$dn['ITEM_SER'] === '') {
        apiResponse(false, "The purchase order of return {$dn['RET']} wasn't found: the note can't be posted.", null, 409);
    }
    $errors = [];
    $note = eppTsText($errors, 'suppNote', $data['suppNote'] ?? '', 'supplier credit note', 100, false);
    $noteDate = eppObDate($errors, 'suppNoteDate', $data['suppNoteDate'] ?? '', 'credit note date', false);
    eppTsErrors($errors);

    $prd = trim((string)(multiRec(
        "SELECT MIN(CODE) AS C FROM BCS_PERIOD WHERE TO_DATE(:p_date, 'YYYY-MM-DD') BETWEEN FR_DATE AND TO_DATE AND ACCT_PRD = :p_year",
        [':p_date' => $dn['TRAN_DATE'], ':p_year' => $ctx['year']]
    )[0]['C'] ?? ''));
    if ($prd === '') {
        apiResponse(false, "There is no period of {$ctx['year']} for the note's date. Please contact IT.", null, 409);
    }
    $by = eppAcBy($empCode);
    $b = [':p_note' => $note === '' ? null : $note, ':p_ndate' => $noteDate === '' ? null : $noteDate, ':p_emp' => $by, ':p_id' => $dn['TRAN_ID']];
    if (eppTaskExec(
        "UPDATE BCS_DRCR_PAY SET SUPP_CR_NOTE = :p_note, SUPP_CR_NOTE_DATE = TO_DATE(:p_ndate, 'YYYY-MM-DD'), CONFIRMED = 'Y', CONF_DATE = SYSDATE,
                EMP_CODE_APRV = :p_emp
          WHERE TRAN_ID = :p_id AND NVL(CONFIRMED, 'N') = 'N'",
        $b
    ) !== 1) {
        eppTsRollback();
        apiResponse(false, "Debit note {$dn['TRAN_ID']} was just confirmed by someone else. Please reload the page.", null, 409);
    }

    // Posting (DRNPAY): p1 / p2 the note's amount, as the old page.
    $nulls = implode(', ', array_fill(0, 15, 'NULL'));
    $res = eppVchPlsql(
        "DECLARE vgen NUMBER; vamt NUMBER := " . eppObN(':p_amt') . ";
         BEGIN
           bcs_gentran.gentran('DRNPAY', :p_id, TO_DATE(:p_date, 'YYYY-MM-DD'), :p_site, :p_ser, :p_year, :p_prd, :p_supp, NULL, :p_curr,
                               :p_type, NULL, :p_user, vamt, vamt, NULL, NULL, NULL, {$nulls}, vgen);
           :o_gen := TO_CHAR(vgen);
         END;",
        [
            ':p_amt' => $dn['AMT'], ':p_id' => $dn['TRAN_ID'], ':p_date' => $dn['TRAN_DATE'], ':p_site' => $ctx['site'], ':p_ser' => $dn['ITEM_SER'],
            ':p_year' => $ctx['year'], ':p_prd' => $prd, ':p_supp' => $dn['SUPP'], ':p_curr' => $dn['CURR'], ':p_type' => $dn['PORD_TYPE'] ?: null,
            ':p_user' => $by,
        ],
        [':o_gen']
    );
    if ((string)$res[':o_gen'] !== '1') {
        eppTsRollback();
        apiResponse(false, "Posting of debit note {$dn['TRAN_ID']} failed (its account set-up for DRNPAY / item series {$dn['ITEM_SER']}, or the "
            . "period). Nothing was saved.", null, 409);
    }

    // The payable (PP): due after the order's credit term (the note's date when it has none).
    $pp = trim((string)(multiRec(
        "SELECT UTILITY_PROC.GET_TRANID(:p_site, :p_year, 'PP') AS T FROM DUAL",
        [':p_site' => $ctx['site'], ':p_year' => $ctx['year']]
    )[0]['T'] ?? ''));
    if ($pp === '') {
        throw new RuntimeException("No payable number from GET_TRANID for {$ctx['site']} {$ctx['year']}");
    }
    $pb = [':p_pp' => $pp, ':p_id' => $dn['TRAN_ID'], ':p_term' => (string)$dn['PO_CR_TERM'], ':p_site' => $ctx['site'], ':p_fin' => $ctx['fin']];
    eppTaskExec(
        "INSERT INTO BCS_MISC_PAYABLES (TRAN_ID, TRAN_SER, TRAN_DATE, REF_NO, REF_DATE, BILL_NO, BILL_DATE, CURR_CODE, EXCH_RATE, SUNDRY_CODE,
                                        ACCT_CODE, CCTR_CODE, DUE_DATE, SITE_CODE, FIN_ENTITY, TOT_AMT, ADJ_AMT, STATUS, STATUS_DATE, CHG_ON,
                                        SUNDRY_TYPE, REF_SER_ORG)
         SELECT :p_pp, 'DRNPAY', D.TRAN_DATE, D.TRAN_ID, D.TRAN_DATE, D.BILL_NO, D.BILL_DATE, D.CURR_CODE, D.EXCH_RATE, D.SUPP_CODE,
                D.ACCT_CODE, D.CCTR_CODE,
                D.TRAN_DATE + NVL((SELECT MAX(T.CR_DAYS) FROM BCS_CREDIT_TERMS T WHERE T.CR_TERM = :p_term), 0),
                :p_site, :p_fin, D.AMOUNT, 0, 'A', SYSDATE, SYSDATE, 'S', 'DRNPAY'
           FROM BCS_DRCR_PAY D WHERE D.TRAN_ID = :p_id",
        $pb
    );
    eppTsCommit();

    $page = eppDnPage($ctx, 'edit', $dn['SUPP']);
    $page['note'] = eppDnView(eppDnRow($dn['TRAN_ID'], $ctx['site']), 'edit', $ctx);
    apiResponse(true, "Debit note {$dn['TRAN_ID']} confirmed and posted.", $page);
} catch (Throwable $e) {
    eppAcFail($e, "confirmDrCrNote", "Unable to confirm the debit note.");
}
