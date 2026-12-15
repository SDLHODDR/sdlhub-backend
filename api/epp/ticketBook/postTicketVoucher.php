<?php
/*
 * Ticket Booking Voucher: "Create Voucher" / "Create Debit Note", or "Confirm" for a personal
 * booking (old ticket_book_sv.php?auth / authDataPers). See ticketVoucherCommon.php for what is
 * posted. All or nothing.
 * Request:  POST { id: <bill id> }
 * Response: { bill (as getTicketVoucher.php?kind=bill), bills }
 */

require_once __DIR__ . "/ticketVoucherCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}
eppItemAccess($empCode, EPP_TKV_PROC, EPP_TKV_SCREEN, null, true);
$ctx = eppTktContext();
$site = $ctx['site'];
$bill = eppTkvGetBill(trim((string)($data['id'] ?? '')), $site);
if (!$bill) {
    apiResponse(false, "This bill is not of your EPP site.", null, 404);
}
if ($bill['STATUS'] === 'C') {
    apiResponse(false, "This bill is already posted.", null, 409);
}
if ((int)$bill['LINES'] === 0) {
    apiResponse(false, "Please tick the bill's tickets and save them first.", null, 400);
}
if ($bill['TRAN_DATE'] < $ctx['frDate'] || $bill['TRAN_DATE'] > $ctx['toDate']) {
    apiResponse(false, "The bill's tran date is not in the EPP year you chose.", null, 400);
}
$id = $bill['ID'];
$by = mb_substr(mb_strtoupper($empCode), 0, 10);

/** Old dd-Mon-yyyy text of a Y-m-d date. */
$dmy = fn($iso) => $iso !== '' ? date('d-M-Y', strtotime($iso)) : '';
$num = fn($n) => "TO_NUMBER({$n}, '999999999999999D999', 'NLS_NUMERIC_CHARACTERS=''.,''')";
$fmt = fn($x) => number_format((float)$x, 3, '.', '');

try {
    eppTkvLock($id);

    // Personal booking: only confirmed.
    if ($bill['PERS_BOOK'] === 'Y') {
        $b = [':p_id' => $id];
        eppItemExec("UPDATE BCS_TRVL_BILLS SET STATUS = 'C' WHERE ID = :p_id", $b);
        if (!oci_commit($sql___func___con)) {
            throw new RuntimeException(oci_error($sql___func___con)['message'] ?? 'Commit failed.');
        }
        apiResponse(true, "Confirmed.", ['bill' => eppTkvRecord(eppTkvGetBill($id, $site), $ctx), 'bills' => eppTkvBills($ctx)]);
    }

    if ($ctx['year'] === '') {
        apiResponse(false, "Please choose your EPP year first.", null, 400);
    }
    $supp = multiRec(
        "SELECT S.SUPP_NAME, S.ACCT_CODE_AP, S.CCTR_CODE_AP, NVL(S.CURR_CODE, 'INR') AS CURR_CODE, SI.CR_TERM
           FROM BCS_SUPPLIER S JOIN BCS_SITE_SUPPLIER SI ON SI.SUPP_CODE = S.SUPP_CODE AND SI.SITE_CODE = :p_site
          WHERE S.SUPP_CODE = :p_supp",
        [':p_site' => $site, ':p_supp' => $bill['SUPP_CODE']]
    );
    if (!$supp) {
        apiResponse(false, "The supplier is not set up for this site.", null, 400);
    }
    $supp = array_map('eppTktStr', $supp[0]);
    if ($supp['ACCT_CODE_AP'] === '') {
        apiResponse(false, "The supplier has no payable account (ACCT_CODE_AP).", null, 400);
    }
    $rate = eppTktStr(multiRec(
        "SELECT C.STD_EXCHRT FROM BCS_SITE A JOIN BCS_FINENT B ON B.FIN_ENTITY = A.FIN_ENTITY
           LEFT JOIN BCS_CURRENCY C ON C.CURR_CODE = B.CURR_CODE WHERE A.SITE_CODE = :p_site",
        [':p_site' => $site]
    )[0]['STD_EXCHRT'] ?? '') ?: '1';
    $suppDesc = $bill['SUPP_CODE'] . ' - ' . $supp['SUPP_NAME'];
    $refText = $bill['REF_NO'] . '-' . $dmy($bill['REF_DATE']);

    $dets = array_map(fn($r) => array_map('eppTktStr', $r), multiRec(
        "SELECT D.ID, D.TICKET_ID, D.ACCT_CODE, D.CCTR_CODE, D.ANAL_CODE, D.ACCT_CODE_SERV, D.CCTR_CODE_SERV, D.TAX_ENV_SERV,
                NVL(D.AMOUNT, 0) AS AMOUNT, NVL(D.SERV_AMT, 0) AS SERV_AMT, D.HSN_NO,
                T.EMP_CODE, T.PERSON_NAME || ' ' || T.TRVL_LOC_FROM || '-' || T.TRVL_LOC AS REMK
           FROM BCS_TRVL_BILLS_DET D LEFT JOIN BCS_TRVL_TICKET T ON T.ID = D.TICKET_ID
          WHERE D.BILL_ID = :p_id ORDER BY D.ID",
        [':p_id' => $id]
    ) ?: []);
    $markTicket = function (string $tid) {
        if ($tid !== '') {
            $tb = [':p_id' => $tid];
            eppItemExec("UPDATE BCS_TRVL_TICKET SET VOUCH_CREATED = 'Y' WHERE ID = :p_id", $tb);
        }
    };

    $voucherNo = '';
    $debitNote = '';

    if ($bill['TRAN_TYPE'] === 'I') {
        // ---- Invoice -> misc. voucher ----
        $voucherNo = eppTktStr(multiRec(
            "SELECT UTILITY_PROC.GET_TRANID(:p_site, :p_year, 'MV') AS T FROM DUAL",
            [':p_site' => $site, ':p_year' => $ctx['year']]
        )[0]['T'] ?? '');
        if ($voucherNo === '') {
            throw new RuntimeException("No MV number for site {$site} / {$ctx['year']}");
        }
        $vb = [
            ':p_tran' => $voucherNo, ':p_date' => $bill['TRAN_DATE'], ':p_supp' => $bill['SUPP_CODE'],
            ':p_billno' => mb_substr($bill['REF_NO'], 0, 30), ':p_rdate' => $bill['REF_DATE'], ':p_curr' => $supp['CURR_CODE'],
            ':p_rate' => $rate, ':p_ap' => $supp['ACCT_CODE_AP'], ':p_apcc' => $supp['CCTR_CODE_AP'], ':p_term' => $supp['CR_TERM'],
            ':p_site' => $site, ':p_fin' => $ctx['fin'], ':p_bamt' => $fmt($bill['NET_AMT']), ':p_tax' => $fmt($bill['TAX_AMT']),
            ':p_tot' => $fmt((float)$bill['AMOUNT'] + (float)$bill['SERV_AMT']), ':p_rem' => $refText,
            ':p_subby' => mb_substr($bill['CHG_BY'], 0, 6), ':p_by' => $by,
        ];
        eppItemExec(
            "INSERT INTO BCS_MISC_VOUCHER (TRAN_ID, TRAN_DATE, TRAN_TYPE, EFF_DATE, VOUCH_TYPE, SUNDRY_CODE, BILL_NO, BILL_DATE,
                    CURR_CODE, EXCH_RATE, ACCT_CODE_AP, CCTR_CODE_AP, CR_TERM, SITE_CODE, FIN_ENTITY, BILL_AMT, TAX_AMT, TOT_AMT,
                    CONFIRMED, SUNDRY_TYPE, REMARKS, BILL_SUBMT_DATE, BILL_SUBMT_BY, DUE_DATE_ON, CREDIT_DAYS, DUE_DATE, CHG_ON, CHG_BY)
             SELECT :p_tran, TO_DATE(:p_date, 'YYYY-MM-DD'), 'MV', TO_DATE(:p_date, 'YYYY-MM-DD'), 'P', :p_supp, :p_billno,
                    TO_DATE(:p_rdate, 'YYYY-MM-DD'), :p_curr, TO_NUMBER(:p_rate), :p_ap, :p_apcc, :p_term, :p_site, :p_fin,
                    {$num(':p_bamt')}, {$num(':p_tax')}, {$num(':p_tot')}, 'T', 'S', :p_rem, TO_DATE(:p_rdate, 'YYYY-MM-DD'), :p_subby,
                    'B', CT.CR_DAYS, TO_DATE(:p_rdate, 'YYYY-MM-DD') + NVL(CT.CR_DAYS, 0), SYSDATE, :p_by
               FROM DUAL LEFT JOIN BCS_CREDIT_TERMS CT ON CT.CR_TERM = :p_term",
            $vb
        );

        $emps = [];
        $lastRemk = '';
        foreach ($dets as $d) {
            if ((float)$d['AMOUNT'] != 0) {
                $lb = [
                    ':p_tran' => $voucherNo, ':p_acct' => $d['ACCT_CODE'], ':p_cctr' => $d['CCTR_CODE'], ':p_amt' => $fmt($d['AMOUNT']),
                    ':p_anal' => $d['ANAL_CODE'], ':p_rem' => $d['REMK'] . ' BASIC CHARGES', ':p_emp' => $by,
                ];
                eppItemExec(
                    "INSERT INTO BCS_MISC_VOUCHER_DET (TRAN_ID, ACCT_CODE, CCTR_CODE, AMOUNT, ANAL_CODE, BILL_AMT, TAX_AMT, REMARKS, EMP_CODE)
                     VALUES (:p_tran, :p_acct, :p_cctr, {$num(':p_amt')}, :p_anal, {$num(':p_amt')}, 0, :p_rem, :p_emp)",
                    $lb
                );
            }
            if ((float)$d['SERV_AMT'] != 0) {
                $sb = [
                    ':p_tran' => $voucherNo, ':p_acct' => $d['ACCT_CODE_SERV'], ':p_cctr' => $d['CCTR_CODE_SERV'],
                    ':p_amt' => $fmt($d['SERV_AMT']), ':p_anal' => $d['ANAL_CODE'], ':p_hsn' => $d['HSN_NO'],
                    ':p_rem' => $d['REMK'] . ' SERVICE CHARGES', ':p_emp' => $by, ':p_new' => '',
                ];
                eppTaskExec(
                    "INSERT INTO BCS_MISC_VOUCHER_DET (TRAN_ID, ACCT_CODE, CCTR_CODE, AMOUNT, ANAL_CODE, TAX_AMT, BILL_AMT, TAX_ENV, HSN_NO, REMARKS, EMP_CODE)
                     VALUES (:p_tran, :p_acct, :p_cctr, {$num(':p_amt')}, :p_anal, 0, {$num(':p_amt')}, NULL, :p_hsn, :p_rem, :p_emp)
                     RETURNING TO_CHAR(ID) INTO :p_new",
                    $sb,
                    [':p_new']
                );
                if ($d['TAX_ENV_SERV'] !== '') {
                    [$tax, $gross] = eppTkvGetTax($voucherNo, $bill['TRAN_DATE'], $d['TAX_ENV_SERV'], number_format((float)$d['SERV_AMT'], 2, '.', ''), $empCode, (string)$sb[':p_new']);
                    $tb = [':p_tax' => $fmt($tax), ':p_gross' => $fmt($gross), ':p_id' => $sb[':p_new']];
                    eppItemExec(
                        "UPDATE BCS_MISC_VOUCHER_DET SET TAX_AMT = {$num(':p_tax')}, BILL_AMT = {$num(':p_gross')} WHERE ID = TO_NUMBER(:p_id)",
                        $tb
                    );
                }
            }
            $markTicket($d['TICKET_ID']);
            $emps[$d['EMP_CODE']] = true;
            $lastRemk = $d['REMK'];
        }
        if (count($emps) === 1) {
            $rb = [':p_rem' => mb_substr($lastRemk . ', ' . $refText, 0, 500), ':p_tran' => $voucherNo];
            eppItemExec("UPDATE BCS_MISC_VOUCHER SET REMARKS = :p_rem WHERE TRAN_ID = :p_tran", $rb);
        }
        if ((float)$bill['RND_AMT'] != 0) {
            $rb = [':p_tran' => $voucherNo, ':p_acct' => $bill['ACCT_CODE_RND'], ':p_amt' => $fmt($bill['RND_AMT']), ':p_emp' => $by];
            eppItemExec(
                "INSERT INTO BCS_MISC_VOUCHER_DET (TRAN_ID, ACCT_CODE, CCTR_CODE, AMOUNT, ANAL_CODE, BILL_AMT, TAX_AMT, REMARKS, EMP_CODE)
                 VALUES (:p_tran, :p_acct, 'CORP', {$num(':p_amt')}, NULL, {$num(':p_amt')}, 0, 'ROUNDING', :p_emp)",
                $rb
            );
        }
        eppTaskRaise('misc_voucher_det', $voucherNo, $suppDesc, $empCode);
        $message = "Voucher {$voucherNo} created.";
    } else {
        // ---- Credit note -> debit note (only when there is a basic amount, as before) ----
        $message = "Confirmed (no basic amount, so no debit note).";
        if ((float)$bill['AMOUNT'] != 0) {
            $debitNote = eppTktStr(multiRec(
                "SELECT UTILITY_PROC.GET_TRANID(:p_site, :p_year, 'MD') AS T FROM DUAL",
                [':p_site' => $site, ':p_year' => $ctx['year']]
            )[0]['T'] ?? '');
            if ($debitNote === '') {
                throw new RuntimeException("No MD number for site {$site} / {$ctx['year']}");
            }
            $hb = [
                ':p_tran' => $debitNote, ':p_date' => $bill['TRAN_DATE'], ':p_fin' => $ctx['fin'], ':p_site' => $site,
                ':p_supp' => $bill['SUPP_CODE'], ':p_ap' => $supp['ACCT_CODE_AP'], ':p_apcc' => $supp['CCTR_CODE_AP'],
                ':p_amt' => $fmt($bill['NET_AMT']), ':p_rnd' => $fmt($bill['RND_AMT']), ':p_curr' => $supp['CURR_CODE'],
                ':p_rate' => $rate, ':p_rem' => mb_substr($bill['REMARKS'], 0, 100), ':p_by' => $by,
            ];
            eppItemExec(
                "INSERT INTO BCS_MISC_DRCR_RCP (TRAN_ID, TRAN_SER, TRAN_DATE, EFF_DATE, FIN_ENTITY, SITE_CODE, SUNDRY_TYPE, SUNDRY_CODE,
                        ACCT_CODE, CCTR_CODE, AMOUNT, ROUND_ADJ, CURR_CODE, EXCH_RATE, REMARKS, DRCR_FLAG, CONFIRMED, TRAN_TYPE, CHG_USER, CHG_DATE)
                 VALUES (:p_tran, 'MDRCRD', TO_DATE(:p_date, 'YYYY-MM-DD'), TO_DATE(:p_date, 'YYYY-MM-DD'), :p_fin, :p_site, 'S', :p_supp,
                        :p_ap, :p_apcc, {$num(':p_amt')}, {$num(':p_rnd')}, :p_curr, TO_NUMBER(:p_rate), :p_rem, 'D', 'T', 'AUT', :p_by, SYSDATE)",
                $hb
            );
            $line = function (string $acct, string $cctr, float $amt, string $anal, string $emp, string $ref, string $hsn = '') use ($debitNote, $num, $fmt) {
                $b = [
                    ':p_tran' => $debitNote, ':p_acct' => $acct, ':p_cctr' => $cctr, ':p_amt' => $fmt($amt),
                    ':p_anal' => $anal, ':p_emp' => $emp, ':p_ref' => $ref, ':p_hsn' => $hsn,
                ];
                eppItemExec(
                    "INSERT INTO BCS_MISC_DRCR_RCPDET (TRAN_ID, LINE_NO, ACCT_CODE, CCTR_CODE, AMOUNT, ANAL_CODE, EMP_CODE, NET_AMT, TAX_AMT, REF_NO, HSN_NO)
                     VALUES (:p_tran, 1, :p_acct, :p_cctr, {$num(':p_amt')}, :p_anal, :p_emp, {$num(':p_amt')}, 0, :p_ref, :p_hsn)",
                    $b
                );
            };
            foreach ($dets as $d) {
                if ($d['ACCT_CODE'] !== '') {
                    $line($d['ACCT_CODE'], $d['CCTR_CODE'], (float)$d['AMOUNT'], $d['ANAL_CODE'], $d['EMP_CODE'], $d['ID']);
                }
                if ((float)$d['SERV_AMT'] != 0) {
                    $line($d['ACCT_CODE_SERV'], $d['CCTR_CODE_SERV'], -(float)$d['SERV_AMT'], $d['ANAL_CODE'], $d['EMP_CODE'], $d['ID'], $d['HSN_NO']);
                    if ($d['TAX_ENV_SERV'] !== '') {
                        eppTkvGetTax($debitNote, $bill['TRAN_DATE'], $d['TAX_ENV_SERV'], number_format((float)$d['SERV_AMT'], 2, '.', ''), $empCode, null);
                        $taxes = multiRec(
                            "SELECT NVL(TRAN.ACCT_CODE, TRAN.ACCT_CODE_RECO) AS ACCT_CODE, TRAN.CCTR_CODE, SUM(TRAN.TAX_AMT) AS TAX_AMT
                               FROM BCS_TAX_TRAN TRAN, BCS_TAX_CODES B, BCS_TAX_SET C, BCS_TAX_SET_RATE D
                              WHERE TRAN.TAX_CODE = B.TAX_CODE AND B.TAX_CODE = C.TAX_CODE AND C.TAX_SET = D.TAX_SET
                                AND TRAN.TRAN_ID = :p_tran AND TRAN.ITEM_CODE = :p_tran
                                AND TO_DATE(:p_date, 'YYYY-MM-DD') BETWEEN EFF_FROM AND NVL(EFF_TO, DATE '3000-01-01')
                                AND NVL(TRAN.TAX_FORM, 'Y') = 'Y'
                              GROUP BY NVL(TRAN.ACCT_CODE, TRAN.ACCT_CODE_RECO), TRAN.CCTR_CODE",
                            [':p_tran' => $debitNote, ':p_date' => $bill['TRAN_DATE']]
                        ) ?: [];
                        foreach ($taxes as $tx) {
                            $line(eppTktStr($tx['ACCT_CODE']), eppTktStr($tx['CCTR_CODE']), -(float)$tx['TAX_AMT'], '', $d['EMP_CODE'], $d['ID']);
                        }
                        $xb = [':p_tran' => $debitNote];
                        eppItemExec("DELETE FROM BCS_TAX_TRAN WHERE TRAN_ID = :p_tran", $xb);
                    }
                }
                $markTicket($d['TICKET_ID']);
            }
            if (count($dets) === 1) {
                $rb = [':p_rem' => mb_substr($dets[0]['REMK'] . ', ' . $refText, 0, 100), ':p_tran' => $debitNote];
                eppItemExec("UPDATE BCS_MISC_DRCR_RCP SET REMARKS = :p_rem WHERE TRAN_ID = :p_tran", $rb);
            }
            if ((float)$bill['RND_AMT'] != 0) {
                $line($bill['ACCT_CODE_RND'], 'CORP', (float)$bill['RND_AMT'], '', '', '');
            }
            eppTaskRaise('misc_dr_note_pay', $debitNote, $suppDesc, $empCode);
            $message = "Debit note {$debitNote} created.";
        }
    }

    $fb = [':p_v' => $voucherNo, ':p_d' => $debitNote, ':p_id' => $id];
    eppItemExec("UPDATE BCS_TRVL_BILLS SET STATUS = 'C', VOUCHER_NO = :p_v, DEBIT_NOTE = :p_d WHERE ID = :p_id", $fb);

    if (!oci_commit($sql___func___con)) {
        throw new RuntimeException(oci_error($sql___func___con)['message'] ?? 'Commit failed.');
    }
    apiResponse(true, $message, ['bill' => eppTkvRecord(eppTkvGetBill($id, $site), $ctx), 'bills' => eppTkvBills($ctx)]);
} catch (Throwable $e) {
    oci_rollback($sql___func___con);
    error_log("postTicketVoucher: " . $e->getMessage());
    apiResponse(false, "Unable to post the bill. Nothing was saved.", null, 500);
}
