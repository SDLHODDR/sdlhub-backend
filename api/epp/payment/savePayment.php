<?php
/*
 * Payment > Payment Voucher (old misc_payment_sv.php saveData, see mpCommon.php): adds or changes a
 * payment's header. The bank's currency and accounts are saved with it; another party clears the
 * items picked. The net amount is worked out again.
 * Request:  POST { id ("" = new), date, type, code, sundryBank, sundryBranch, sundryIfsc, sundryAcno, payMode, chqName,
 *                  refNo, bank, tranType, bankCharges, anal, rndAcct, rndAmt, remarks }
 * Response: the page (getPayment.php ?id=) of the payment saved.
 */

require_once __DIR__ . "/mpCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppMpAccess($empCode, true);
    $ctx = eppVchContext();
    $id = eppItemText($data['id'] ?? '');
    $old = $id !== '' ? eppMpMustEdit(eppMpRow($id, $ctx['site']), $ctx) : null;

    $errors = [];
    $date = eppVchYearDate($errors, 'date', $data['date'] ?? '', 'payment date', $ctx);
    [$type, $code] = eppPayParty($errors, $data, $ctx, $old ? [$old['TYPE'], $old['CODE']] : null);
    $sameParty = $old && $old['TYPE'] === $type && $old['CODE'] === $code;
    $pb = eppPayPartyBank($errors, $data, 25);
    $payMode = strtoupper(trim((string)($data['payMode'] ?? '')));
    if (!eppTsPickable($payMode, eppPayModes(), [])) {
        $errors['payMode'] = "Please select the payment mode.";
    }
    $chqName = eppTsText($errors, 'chqName', $data['chqName'] ?? '', 'cheque name', 140, false, false);
    $refNo = eppTsText($errors, 'refNo', $data['refNo'] ?? '', 'reference no', 20);
    $bankCode = eppItemText($data['bank'] ?? '');
    $bank = null;
    if ($bankCode === '') {
        $errors['bank'] = "Please select the bank.";
    } elseif (!eppTsPickable($bankCode, eppPayBanks($ctx, [$bankCode]), $old && $old['BANK'] === $bankCode ? [$bankCode] : [])) {
        $errors['bank'] = "Please select an active bank of {$ctx['site']}.";
    } else {
        $bank = eppPayBank($bankCode);
        if (!$bank || $bank['bal'] === '' || $bank['balCctr'] === '') {
            $errors['bank'] = "This bank has no balance account / cost centre. Please set them in the Bank master first.";
        }
    }
    $tranType = strtoupper(trim((string)($data['tranType'] ?? '')));
    if (!eppTsIn($tranType, EPP_MP_TRAN_TYPES)) {
        $errors['tranType'] = "Please select the transaction type.";
    }
    $bankCharges = eppObAmt($errors, 'bankCharges', $data['bankCharges'] ?? '', 'bank charges', 11);
    if (!isset($errors['bankCharges']) && $bankCharges !== '0.00' && $bank && ($bank['bc'] === '' || $bank['bcCctr'] === '')) {
        $errors['bankCharges'] = "This bank has no bank charges account / cost centre. Please set them in the Bank master first.";
    }
    $anal = eppItemText($data['anal'] ?? '');
    if ($anal !== '' && !eppTsPickable($anal,
        eppTsActiveOrKept("SELECT TRIM(ANAL_CODE) AS V, DESCR AS D, STATUS FROM BCS_ANALYSIS", "STATUS = 'A'", "TRIM(ANAL_CODE)", [$anal]),
        $old && $old['ANAL'] === $anal ? [$anal] : [])) {
        $errors['anal'] = "Please select an active analysis.";
    }
    $rndAmt = eppObAmt($errors, 'rndAmt', $data['rndAmt'] ?? '', 'rounding amount', 11, true);
    $rndAcct = eppItemText($data['rndAcct'] ?? '');
    if ($rndAcct !== '' && !eppTsPickable($rndAcct, eppTsAccounts([$rndAcct]), $old && $old['RND_ACCT'] === $rndAcct ? [$rndAcct] : [])) {
        $errors['rndAcct'] = "Please select an active account.";
    } elseif ($rndAcct === '' && !isset($errors['rndAmt']) && $rndAmt !== '0.00') {
        $errors['rndAcct'] = "Please select the rounding account: there is a rounding amount.";
    }
    $remarks = eppTsText($errors, 'remarks', $data['remarks'] ?? '', 'remarks', 60, false);
    eppTsErrors($errors);

    $by = eppAcBy($empCode);
    $n = fn($v) => $v === '' ? null : $v;
    $b = [
        ':p_date' => $date, ':p_ttype' => $tranType, ':p_mode' => $payMode, ':p_bank' => $bankCode, ':p_code' => $code, ':p_ref' => $refNo,
        ':p_curr' => $bank['curr'] !== '' ? $bank['curr'] : $ctx['curr'], ':p_bal' => $bank['bal'], ':p_balc' => $bank['balCctr'],
        ':p_cf' => $n($bank['cf']), ':p_cfc' => $n($bank['cfCctr']), ':p_bc' => $n($bank['bc']), ':p_bcc' => $n($bank['bcCctr']),
        ':p_rate' => $ctx['rate'], ':p_type' => $type, ':p_chg' => $bankCharges, ':p_chq' => $n($chqName), ':p_anal' => $n($anal),
        ':p_rnda' => $n($rndAcct), ':p_rnd' => $rndAmt, ':p_sb' => $n($pb['bank']), ':p_sbr' => $n($pb['branch']), ':p_sifsc' => $n($pb['ifsc']),
        ':p_sac' => $n($pb['acNo']), ':p_rem' => $n($remarks), ':p_by' => $by,
    ];
    $rate = "TO_NUMBER(:p_rate, '99999999999D999999', 'NLS_NUMERIC_CHARACTERS=''.,''')";
    if ($old) {
        $b[':p_id'] = $old['TRAN_ID'];
        $done = eppTaskExec(
            "UPDATE BCS_MISC_PAYMENT
                SET TRAN_DATE = TO_DATE(:p_date, 'YYYY-MM-DD'), TRAN_TYPE = :p_ttype, PAY_MODE = :p_mode, BANK_CODE = :p_bank,
                    SUNDRY_CODE = :p_code, REF_NO = :p_ref, REF_DATE = TO_DATE(:p_date, 'YYYY-MM-DD'), CURR_CODE = :p_curr,
                    ACCT_CODE_BAL = :p_bal, CCTR_CODE_BAL = :p_balc, ACCT_CODE_CF = :p_cf, CCTR_CODE_CF = :p_cfc, ACCT_CODE_BC = :p_bc,
                    CCTR_CODE_BC = :p_bcc, EXCH_RATE = {$rate}, SUNDRY_TYPE = :p_type, BANK_CHARGES = " . eppObN(':p_chg') . ",
                    CHQ_NAME = :p_chq, ANAL_CODE = :p_anal, ACCT_CODE_RND = :p_rnda, RND_AMT = " . eppObN(':p_rnd') . ",
                    SUNDRY_BANK = :p_sb, SUNDRY_BRANCH = :p_sbr, SUNDRY_IFSC = :p_sifsc, SUNDRY_ACNO = :p_sac, REMARKS = :p_rem,
                    CHG_ON = SYSDATE, CHG_BY = :p_by
              WHERE TRAN_ID = :p_id AND NVL(CONFIRMED, 'N') <> 'Y' AND NVL(STATUS, 'N') IN ('N', 'T')",
            $b
        );
        if ($done !== 1) {
            eppTsRollback();
            apiResponse(false, "Payment {$old['TRAN_ID']} was just authorized or changed by someone else. Please reload the page.", null, 409);
        }
        $id = $old['TRAN_ID'];
        $cleared = 0;
        if (!$sameParty) { // another party: the items picked are the old party's
            $db = [':p_id' => $id];
            $cleared = eppTaskExec("DELETE FROM BCS_MISC_PAYMENT_DET WHERE TRAN_ID = :p_id", $db);
        }
    } else {
        $id = trim((string)(multiRec(
            "SELECT UTILITY_PROC.GET_TRANID(:p_site, :p_year, 'MP') AS TRAN_ID FROM DUAL",
            [':p_site' => $ctx['site'], ':p_year' => $ctx['year']]
        )[0]['TRAN_ID'] ?? ''));
        if ($id === '') {
            throw new RuntimeException("No payment number from GET_TRANID for {$ctx['site']} {$ctx['year']}");
        }
        $b += [':p_id' => $id, ':p_site' => $ctx['site'], ':p_fin' => $ctx['fin']];
        eppTaskExec(
            "INSERT INTO BCS_MISC_PAYMENT (TRAN_ID, TRAN_DATE, TRAN_TYPE, PAY_MODE, BANK_CODE, SUNDRY_CODE, REF_NO, REF_DATE, CURR_CODE,
                                           ACCT_CODE_BAL, CCTR_CODE_BAL, ACCT_CODE_CF, CCTR_CODE_CF, ACCT_CODE_BC, CCTR_CODE_BC, EXCH_RATE,
                                           SUNDRY_TYPE, BANK_CHARGES, CHQ_NAME, ANAL_CODE, ACCT_CODE_RND, RND_AMT, SUNDRY_BANK, SUNDRY_BRANCH,
                                           SUNDRY_IFSC, SUNDRY_ACNO, REMARKS, CHG_ON, CHG_BY, SITE_CODE, FIN_ENTITY, AUTO_PAID, NET_AMT,
                                           NET_AMT_BC, STATUS, CONFIRMED)
             VALUES (:p_id, TO_DATE(:p_date, 'YYYY-MM-DD'), :p_ttype, :p_mode, :p_bank, :p_code, :p_ref, TO_DATE(:p_date, 'YYYY-MM-DD'),
                     :p_curr, :p_bal, :p_balc, :p_cf, :p_cfc, :p_bc, :p_bcc, {$rate}, :p_type, " . eppObN(':p_chg') . ", :p_chq, :p_anal,
                     :p_rnda, " . eppObN(':p_rnd') . ", :p_sb, :p_sbr, :p_sifsc, :p_sac, :p_rem, SYSDATE, :p_by, :p_site, :p_fin, 'N', 0, 0,
                     'N', 'N')",
            $b
        );
    }
    eppMpChanged($old ?: ['TRAN_ID' => $id, 'STATE' => 'N'], $empCode);
    eppTsCommit();

    $msg = $old ? "Payment {$id} saved." . (!empty($cleared) ? " Another party: the items picked were cleared, please pick them again." : '')
        : "Payment {$id} created. Now add its details.";
    apiResponse(true, $msg, eppMpPage($ctx, 'edit', $id));
} catch (Throwable $e) {
    eppAcFail($e, "savePayment", "Unable to save the payment.");
}
