<?php
/*
 * Voucher > Purchase Voucher (old po_voucher_sv.php saveData, see poVoucherCommon.php): adds or
 * changes a voucher's header.
 * Request:  POST { id ("" = new), date, supp, crTerm, billNo, billDate, dueOn (B | T | G | Q),
 *                  submitBy, submitDate, remarks, rndAcct, rndAmt }
 * Response: the page (getPoVoucher.php ?id=) of the voucher saved.
 */

require_once __DIR__ . "/poVoucherCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppPvAccess($empCode, true);
    $ctx = eppVchContext();
    $id = eppItemText($data['id'] ?? '');
    $old = $id !== '' ? eppPvLockForChange($id, $ctx, $empCode) : null;

    $errors = [];
    $date = eppVchYearDate($errors, 'date', $data['date'] ?? '', 'voucher date', $ctx);
    $supp = eppItemText($data['supp'] ?? '');
    $sameSupp = $old && $old['SUPP'] === $supp;
    if ($supp === '') {
        $errors['supp'] = "Please select the supplier.";
    } elseif (!$sameSupp && !eppTsIn($supp, eppPvSuppliers($ctx['site']))) {
        $errors['supp'] = "Please select an active supplier of {$ctx['site']} with a purchase order here.";
    }
    $billNo = eppTsText($errors, 'billNo', $data['billNo'] ?? '', 'bill no', 30);
    $billDate = eppObDate($errors, 'billDate', $data['billDate'] ?? '', 'bill date');
    if ($billDate !== '' && $date !== '' && $billDate > $ctx['today'] && !isset($errors['billDate'])) {
        $errors['billDate'] = "The bill date can't be after today.";
    }

    $crTerm = eppItemText($data['crTerm'] ?? '');
    $term = null;
    foreach (eppMvCreditTerms([$crTerm]) as $t) {
        $term = $t['value'] === $crTerm ? $t : $term;
    }
    if ($crTerm === '') {
        $errors['crTerm'] = "Please select the credit term.";
    } elseif (!$term || (!empty($term['inactive']) && !($old && $old['CR_TERM'] === $crTerm))) {
        $errors['crTerm'] = "Please select an active credit term.";
    }
    $dueOn = strtoupper(trim((string)($data['dueOn'] ?? '')));
    if (!in_array($dueOn, array_column(EPP_PV_DUE_ON, 'value'), true)) {
        $errors['dueOn'] = "Please select what the due date counts from.";
    }
    $days = $term ? (int)$term['days'] : 0;
    $due = null;
    if ($dueOn === 'B' && $billDate !== '') {
        $due = date('Y-m-d', strtotime($billDate . " +{$days} days"));
    } elseif ($dueOn === 'T' && $date !== '') {
        $due = date('Y-m-d', strtotime($date . " +{$days} days"));
    } elseif (in_array($dueOn, ['G', 'Q'], true) && $old) {
        $due = $old['DUE_DATE'] ?: null; // worked out again from the GRNs below
    }

    $submitDate = eppObDate($errors, 'submitDate', $data['submitDate'] ?? '', 'document submitted date');
    if ($submitDate !== '' && $submitDate > $ctx['today'] && !isset($errors['submitDate'])) {
        $errors['submitDate'] = "The document submitted date can't be after today.";
    }
    $submitBy = eppItemText($data['submitBy'] ?? '');
    if ($submitBy !== '' && !eppTsPickable($submitBy, eppTsEmployees([$submitBy]), $old && $old['SUBMT_BY'] === $submitBy ? [$submitBy] : [])) {
        $errors['submitBy'] = "Please select an employee who is still with us.";
    } elseif (strlen($submitBy) > 6) {
        $errors['submitBy'] = "This employee can't be saved on a purchase voucher.";
    }
    $remarks = eppTsText($errors, 'remarks', $data['remarks'] ?? '', 'remarks', 100, false);

    $rndAmt = eppObAmt($errors, 'rndAmt', $data['rndAmt'] ?? '', 'rounding amount', 3, true);
    if (!isset($errors['rndAmt']) && abs((float)$rndAmt) > EPP_PV_MAX_RND) {
        $errors['rndAmt'] = "The rounding can be at most " . EPP_PV_MAX_RND . " either way.";
    }
    $rndAcct = eppItemText($data['rndAcct'] ?? '');
    if ($rndAcct !== '' && (strlen($rndAcct) > 6 || !eppTsPickable($rndAcct, eppTsAccounts([$rndAcct]), $old && $old['RND_ACCT'] === $rndAcct ? [$rndAcct] : []))) {
        $errors['rndAcct'] = "Please select an active account for the rounding.";
    } elseif ($rndAcct === '' && (float)$rndAmt != 0.0) {
        $errors['rndAcct'] = "Please select the rounding account.";
    }

    if ($billNo !== '' && $supp !== '' && !isset($errors['billNo']) && !isset($errors['supp'])) {
        $dup = multiRec(
            "SELECT TRIM(TRAN_ID) AS TRAN_ID FROM BCS_PO_VOUCHER
              WHERE SUPP_CODE = :p_supp AND UPPER(TRIM(BILL_NO)) = :p_bill AND TRAN_ID <> :p_id
                AND TRAN_DATE BETWEEN TO_DATE(:p_from, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD') AND ROWNUM = 1",
            [':p_supp' => $supp, ':p_bill' => mb_strtoupper($billNo), ':p_id' => $old['TRAN_ID'] ?? '-',
             ':p_from' => $ctx['yearStart'], ':p_to' => $ctx['yearEnd']]
        )[0]['TRAN_ID'] ?? '';
        if ($dup !== '') {
            $errors['billNo'] = "Bill no {$billNo} of this supplier is already on voucher {$dup}.";
        }
    }
    if ($errors) {
        eppTsRollback();
    }
    eppTsErrors($errors);

    $by = eppAcBy($empCode);
    $b = [
        ':p_date' => $date, ':p_supp' => $supp, ':p_bill' => $billNo, ':p_billdt' => $billDate, ':p_curr' => $ctx['curr'], ':p_rate' => $ctx['rate'],
        ':p_term' => $crTerm, ':p_due' => $due, ':p_dueon' => $dueOn, ':p_days' => (string)$days, ':p_rem' => $remarks === '' ? null : $remarks,
        ':p_rnd' => $rndAmt, ':p_racct' => $rndAcct === '' ? null : $rndAcct, ':p_sdate' => $submitDate,
        ':p_sby' => $submitBy === '' ? null : $submitBy, ':p_by' => $by,
    ];
    $rate = "TO_NUMBER(:p_rate, '99999999999D999999', 'NLS_NUMERIC_CHARACTERS=''.,''')";
    if ($old) {
        $id = $old['TRAN_ID'];
        if (!$sameSupp) { // another supplier's voucher: its GRNs and adjustments were the first one's
            $db = [':p_id' => $id];
            eppTaskExec("DELETE FROM BCS_PO_VOUCHER_DETAILS WHERE TRAN_ID = :p_id", $db);
            $db = [':p_id' => $id];
            eppTaskExec("DELETE FROM BCS_PO_VOUCHER_ADJ WHERE TRAN_ID = :p_id", $db);
        }
        $b[':p_id'] = $id;
        eppTaskExec(
            "UPDATE BCS_PO_VOUCHER V
                SET TRAN_DATE = TO_DATE(:p_date, 'YYYY-MM-DD'), EFF_DATE = TO_DATE(:p_date, 'YYYY-MM-DD'), SUPP_CODE = :p_supp,
                    ACCT_CODE = NVL((SELECT S.ACCT_CODE_AP FROM BCS_SUPPLIER S WHERE S.SUPP_CODE = :p_supp), V.ACCT_CODE),
                    CCTR_CODE = NVL((SELECT S.CCTR_CODE_AP FROM BCS_SUPPLIER S WHERE S.SUPP_CODE = :p_supp), V.CCTR_CODE),
                    BILL_NO = :p_bill, BILL_DATE = TO_DATE(:p_billdt, 'YYYY-MM-DD'), CURR_CODE = :p_curr, EXCH_RATE = {$rate},
                    CR_TERM = :p_term, DUE_DATE = TO_DATE(:p_due, 'YYYY-MM-DD'), DUE_DATE_ON = :p_dueon, CREDIT_DAYS = TO_NUMBER(:p_days),
                    REMARKS = :p_rem, RND_AMT = " . eppObN(':p_rnd') . ", ACCT_CODE_RND = :p_racct,
                    BILL_SUBMT_DATE = TO_DATE(:p_sdate, 'YYYY-MM-DD'), BILL_SUBMT_BY = :p_sby, CONFIRMED = 'N', CHG_ON = SYSDATE, CHG_BY = :p_by
              WHERE TRAN_ID = :p_id",
            $b
        );
    } else {
        $id = trim((string)(multiRec(
            "SELECT UTILITY_PROC.GET_TRANID(:p_site, :p_year, 'PV') AS TRAN_ID FROM DUAL",
            [':p_site' => $ctx['site'], ':p_year' => $ctx['year']]
        )[0]['TRAN_ID'] ?? ''));
        if ($id === '') {
            throw new RuntimeException("No voucher number from GET_TRANID for {$ctx['site']} {$ctx['year']}");
        }
        $b += [':p_id' => $id, ':p_site' => $ctx['site'], ':p_fin' => $ctx['fin'], ':p_emp' => mb_substr($empCode, 0, 10)];
        eppTaskExec(
            "INSERT INTO BCS_PO_VOUCHER (TRAN_ID, TRAN_DATE, EFF_DATE, SUPP_CODE, BILL_NO, BILL_DATE, CURR_CODE, EXCH_RATE, ACCT_CODE,
                                         CCTR_CODE, AUTO_PAY, ADV_AMT, CR_TERM, DUE_DATE, DUE_DATE_ON, CREDIT_DAYS, SITE_CODE, FIN_ENTITY,
                                         BILL_AMT, TAX_AMT, TOT_AMT, NET_AMT, NET_AMT_BC, CONFIRMED, EMP_CODE, REMARKS, RND_AMT,
                                         ACCT_CODE_RND, BILL_SUBMT_DATE, BILL_SUBMT_BY, CHG_ON, CHG_BY)
             SELECT :p_id, TO_DATE(:p_date, 'YYYY-MM-DD'), TO_DATE(:p_date, 'YYYY-MM-DD'), :p_supp, :p_bill, TO_DATE(:p_billdt, 'YYYY-MM-DD'),
                    :p_curr, {$rate}, S.ACCT_CODE_AP, S.CCTR_CODE_AP, 'N', 0, :p_term, TO_DATE(:p_due, 'YYYY-MM-DD'), :p_dueon,
                    TO_NUMBER(:p_days), :p_site, :p_fin, 0, 0, 0, 0, 0, 'N', :p_emp, :p_rem, " . eppObN(':p_rnd') . ", :p_racct,
                    TO_DATE(:p_sdate, 'YYYY-MM-DD'), :p_sby, SYSDATE, :p_by
               FROM BCS_SUPPLIER S WHERE S.SUPP_CODE = :p_supp",
            $b
        );
    }
    eppPvRetotal($id, $empCode);
    eppTsCommit();

    apiResponse(true, $old ? EPP_PV_NAME . " {$id} saved." : EPP_PV_NAME . " {$id} created. Now pick its GRNs.", eppPvPage($ctx, 'edit', $id));
} catch (Throwable $e) {
    eppAcFail($e, "savePoVoucher", "Unable to save the voucher.");
}
