<?php
/*
 * Payment > Salary Payment (old payment_salary_sv.php saveData, see spCommon.php): adds or changes
 * a salary payment's header. The bank's currency and accounts are saved with it; the net amount
 * is worked out again.
 * Request:  POST { id ("" = new), date, bank, payMode, bankCharges, chqName, refNo, anal, remarks }
 * Response: the page (getSalaryPayment.php ?id=) of the payment saved.
 */

require_once __DIR__ . "/spCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppSpAccess($empCode, true);
    $ctx = eppVchContext();
    $id = eppItemText($data['id'] ?? '');
    $old = $id !== '' ? eppSpMustEdit(eppSpRow($id, $ctx['site']), $ctx) : null;

    $errors = [];
    $date = eppVchYearDate($errors, 'date', $data['date'] ?? '', 'payment date', $ctx);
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
    $payMode = strtoupper(trim((string)($data['payMode'] ?? '')));
    if (!eppTsPickable($payMode, eppPayModes(), [])) {
        $errors['payMode'] = "Please select the payment mode.";
    }
    $bankCharges = eppObAmt($errors, 'bankCharges', $data['bankCharges'] ?? '', 'bank charges', 11);
    if (!isset($errors['bankCharges']) && $bankCharges !== '0.00' && $bank && ($bank['bc'] === '' || $bank['bcCctr'] === '')) {
        $errors['bankCharges'] = "This bank has no bank charges account / cost centre. Please set them in the Bank master first.";
    }
    $chqName = eppTsText($errors, 'chqName', $data['chqName'] ?? '', 'cheque name', 140, false, false);
    $refNo = eppTsText($errors, 'refNo', $data['refNo'] ?? '', 'reference no', 20);
    $anal = eppItemText($data['anal'] ?? '');
    if ($anal !== '' && !eppTsPickable($anal,
        eppTsActiveOrKept("SELECT TRIM(ANAL_CODE) AS V, DESCR AS D, STATUS FROM BCS_ANALYSIS", "STATUS = 'A'", "TRIM(ANAL_CODE)", [$anal]),
        $old && $old['ANAL'] === $anal ? [$anal] : [])) {
        $errors['anal'] = "Please select an active analysis.";
    }
    $remarks = eppTsText($errors, 'remarks', $data['remarks'] ?? '', 'remarks', 60);
    eppTsErrors($errors);

    $by = eppAcBy($empCode);
    $n = fn($v) => $v === '' ? null : $v;
    $b = [
        ':p_date' => $date, ':p_mode' => $payMode, ':p_bank' => $bankCode, ':p_ref' => $refNo,
        ':p_curr' => $bank['curr'] !== '' ? $bank['curr'] : $ctx['curr'], ':p_bal' => $bank['bal'], ':p_balc' => $bank['balCctr'],
        ':p_bc' => $n($bank['bc']), ':p_bcc' => $n($bank['bcCctr']), ':p_chg' => $bankCharges, ':p_chq' => $n($chqName),
        ':p_anal' => $n($anal), ':p_rem' => $remarks, ':p_by' => $by,
    ];
    if ($old) {
        $b[':p_id'] = $old['TRAN_ID'];
        $done = eppTaskExec(
            "UPDATE BCS_MISC_PAYMENT
                SET TRAN_DATE = TO_DATE(:p_date, 'YYYY-MM-DD'), PAY_MODE = :p_mode, BANK_CODE = :p_bank, REF_NO = :p_ref, CURR_CODE = :p_curr,
                    ACCT_CODE_BAL = :p_bal, CCTR_CODE_BAL = :p_balc, ACCT_CODE_BC = :p_bc, CCTR_CODE_BC = :p_bcc,
                    BANK_CHARGES = " . eppObN(':p_chg') . ", CHQ_NAME = :p_chq, ANAL_CODE = :p_anal, REMARKS = :p_rem,
                    CHG_ON = SYSDATE, CHG_BY = :p_by
              WHERE TRAN_ID = :p_id AND SUNDRY_TYPE = 'E' AND SUNDRY_CODE IS NULL
                AND NVL(CONFIRMED, 'N') <> 'Y' AND NVL(STATUS, 'N') IN ('N', 'T')",
            $b
        );
        if ($done !== 1) {
            eppTsRollback();
            apiResponse(false, "Salary payment {$old['TRAN_ID']} was just authorized or changed by someone else. Please reload the page.", null, 409);
        }
        $id = $old['TRAN_ID'];
    } else {
        $id = trim((string)(multiRec(
            "SELECT UTILITY_PROC.GET_TRANID(:p_site, :p_year, 'MP') AS TRAN_ID FROM DUAL",
            [':p_site' => $ctx['site'], ':p_year' => $ctx['year']]
        )[0]['TRAN_ID'] ?? ''));
        if ($id === '') {
            throw new RuntimeException("No payment number from GET_TRANID for {$ctx['site']} {$ctx['year']}");
        }
        $b += [
            ':p_id' => $id, ':p_site' => $ctx['site'], ':p_fin' => $ctx['fin'], ':p_rate' => $ctx['rate'],
            ':p_cf' => $n($bank['cf']), ':p_cfc' => $n($bank['cfCctr']),
        ];
        // As the old save: TRAN_TYPE BP, no sundry code, the EPP's exchange rate.
        eppTaskExec(
            "INSERT INTO BCS_MISC_PAYMENT (TRAN_ID, TRAN_TYPE, SUNDRY_CODE, PAY_MODE, BANK_CODE, REF_NO, REMARKS, NET_AMT, CURR_CODE, EXCH_RATE,
                                           NET_AMT_BC, SITE_CODE, FIN_ENTITY, ACCT_CODE_BAL, CCTR_CODE_BAL, ANAL_CODE, AUTO_PAID, CHG_ON,
                                           CHG_BY, TRAN_DATE, SUNDRY_TYPE, CONFIRMED, STATUS, ACCT_CODE_CF, CCTR_CODE_CF, BANK_CHARGES,
                                           ACCT_CODE_BC, CCTR_CODE_BC, CHQ_NAME)
             VALUES (:p_id, 'BP', NULL, :p_mode, :p_bank, :p_ref, :p_rem, 0, :p_curr,
                     TO_NUMBER(:p_rate, '99999999999D999999', 'NLS_NUMERIC_CHARACTERS=''.,'''), 0, :p_site, :p_fin, :p_bal, :p_balc,
                     :p_anal, 'N', SYSDATE, :p_by, TO_DATE(:p_date, 'YYYY-MM-DD'), 'E', 'N', 'N', :p_cf, :p_cfc, " . eppObN(':p_chg') . ",
                     :p_bc, :p_bcc, :p_chq)",
            $b
        );
    }
    eppSpChanged($old ?: ['TRAN_ID' => $id, 'STATE' => 'N'], $empCode);
    eppTsCommit();

    apiResponse(true, $old ? "Salary payment {$id} saved." : "Salary payment {$id} created. Now add the employees' bills.", eppSpPage($ctx, 'edit', $id));
} catch (Throwable $e) {
    eppAcFail($e, "saveSalaryPayment", "Unable to save the salary payment.");
}
