<?php
/*
 * Payment > Direct Payment (old payment_exp_sv.php saveData, see dpCommon.php): adds or changes a
 * payment's header, with an optional document. The bank's balance account is saved with it.
 * Request:  POST multipart { id ("" = new), date, type, code, sundryBank, sundryBranch, sundryIfsc, sundryAcno, payMode,
 *                            chqName, bank, refNo, refDate, remarks, anal, submitBy, submitDate } + file "document"
 * Response: the page (getDirectPayment.php ?id=) of the payment saved.
 */

require_once __DIR__ . "/dpCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

$stored = '';
try {
    $in = !empty($_POST) ? $_POST : $data;
    eppDpAccess($empCode, true);
    $ctx = eppVchContext();
    $id = eppItemText($in['id'] ?? '');
    $old = $id !== '' ? eppDpMustEdit(eppDpRow($id, $ctx['site']), $ctx) : null;

    $errors = [];
    $date = eppVchYearDate($errors, 'date', $in['date'] ?? '', 'payment date', $ctx);
    [$type, $code] = eppPayParty($errors, $in, $ctx, $old ? [$old['TYPE'], $old['CODE']] : null);
    $pb = eppPayPartyBank($errors, $in, 20);
    $payMode = strtoupper(trim((string)($in['payMode'] ?? '')));
    if (!eppTsPickable($payMode, eppPayModes(), [])) {
        $errors['payMode'] = "Please select the payment mode.";
    }
    $chqName = eppTsText($errors, 'chqName', $in['chqName'] ?? '', 'cheque name', 160, false, false);
    $bankCode = eppItemText($in['bank'] ?? '');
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
    $refNo = eppTsText($errors, 'refNo', $in['refNo'] ?? '', 'reference no', 20, false);
    $refDate = eppObDate($errors, 'refDate', $in['refDate'] ?? '', 'reference date', false);
    $remarks = eppTsText($errors, 'remarks', $in['remarks'] ?? '', 'remarks', 500, false);
    $anal = eppItemText($in['anal'] ?? '');
    if ($anal !== '' && !eppTsPickable($anal, eppDpAnalyses([$anal]), $old && $old['ANAL'] === $anal ? [$anal] : [])) {
        $errors['anal'] = "Please select an active analysis.";
    }
    $submitBy = eppItemText($in['submitBy'] ?? '');
    if ($submitBy !== '' && !eppTsPickable($submitBy, eppTsEmployees([$submitBy]), $old && $old['SUBMT_BY'] === $submitBy ? [$submitBy] : [])) {
        $errors['submitBy'] = "Please select an employee who is still with us.";
    }
    $submitDate = eppObDate($errors, 'submitDate', $in['submitDate'] ?? '', 'document submitted date');
    eppTsErrors($errors);
    $doc = eppVchDocument();

    $by = eppAcBy($empCode);
    $n = fn($v) => $v === '' ? null : $v;
    $b = [
        ':p_date' => $date, ':p_type' => $type, ':p_code' => $code, ':p_mode' => $payMode, ':p_bank' => $bankCode, ':p_ref' => $n($refNo),
        ':p_refdt' => $n($refDate), ':p_rem' => $n($remarks), ':p_bal' => $bank['bal'], ':p_balc' => $bank['balCctr'], ':p_chq' => $n($chqName),
        ':p_anal' => $n($anal), ':p_sdate' => $submitDate, ':p_sby' => $n($submitBy), ':p_sb' => $n($pb['bank']), ':p_sbr' => $n($pb['branch']),
        ':p_sifsc' => $n($pb['ifsc']), ':p_sac' => $n($pb['acNo']), ':p_by' => $by,
    ];
    $set = "TRAN_DATE = TO_DATE(:p_date, 'YYYY-MM-DD'), EFF_DATE = TO_DATE(:p_date, 'YYYY-MM-DD'), SUNDRY_TYPE = :p_type,
            SUNDRY_CODE = :p_code, PAY_MODE = :p_mode, BANK_CODE = :p_bank, REF_NO = :p_ref, REF_DATE = TO_DATE(:p_refdt, 'YYYY-MM-DD'),
            REMARKS = :p_rem, ACCT_CODE_BAL = :p_bal, CCTR_CODE_BAL = :p_balc, CHQ_NAME = :p_chq, ANAL_CODE = :p_anal,
            BILL_SUBMT_DATE = TO_DATE(:p_sdate, 'YYYY-MM-DD'), BILL_SUBMT_BY = :p_sby, SUNDRY_BANK = :p_sb, SUNDRY_BRANCH = :p_sbr,
            SUNDRY_IFSC = :p_sifsc, SUNDRY_ACNO = :p_sac, CHG_DATE = SYSDATE, CHG_USER = :p_by";
    if ($old) {
        $b[':p_id'] = $old['TRAN_ID'];
        if (eppTaskExec("UPDATE BCS_PAYMENT_EXP SET {$set} WHERE TRAN_ID = :p_id AND NVL(CONFIRMED, 'N') IN ('N', 'T')", $b) !== 1) {
            eppTsRollback();
            apiResponse(false, "Payment {$old['TRAN_ID']} was just authorized or changed by someone else. Please reload the page.", null, 409);
        }
        $id = $old['TRAN_ID'];
    } else {
        $id = trim((string)(multiRec(
            "SELECT UTILITY_PROC.GET_TRANID(:p_site, :p_year, :p_ser) AS TRAN_ID FROM DUAL",
            [':p_site' => $ctx['site'], ':p_year' => $ctx['year'], ':p_ser' => 'D' . $payMode]
        )[0]['TRAN_ID'] ?? ''));
        if ($id === '') {
            throw new RuntimeException("No payment number from GET_TRANID for {$ctx['site']} {$ctx['year']} D{$payMode}");
        }
        $b += [':p_id' => $id, ':p_site' => $ctx['site'], ':p_fin' => $ctx['fin'], ':p_curr' => $ctx['curr'], ':p_rate' => $ctx['rate']];
        eppTaskExec(
            "INSERT INTO BCS_PAYMENT_EXP (TRAN_ID, TRAN_DATE, EFF_DATE, TRAN_TYPE, SUNDRY_TYPE, SUNDRY_CODE, PAY_MODE, BANK_CODE, REF_NO, REF_DATE,
                                          REMARKS, NET_AMT, CURR_CODE, EXCH_RATE, NET_AMT_BC, SITE_CODE, FIN_ENTITY, ACCT_CODE_BAL, CCTR_CODE_BAL,
                                          CONFIRMED, CHQ_NAME, ANAL_CODE, AMOUNT, TAX_AMT, CHG_DATE, CHG_USER, BILL_SUBMT_BY, BILL_SUBMT_DATE,
                                          SUNDRY_BANK, SUNDRY_BRANCH, SUNDRY_IFSC, SUNDRY_ACNO)
             VALUES (:p_id, TO_DATE(:p_date, 'YYYY-MM-DD'), TO_DATE(:p_date, 'YYYY-MM-DD'), 'DP', :p_type, :p_code, :p_mode, :p_bank, :p_ref,
                     TO_DATE(:p_refdt, 'YYYY-MM-DD'), :p_rem, 0, :p_curr, TO_NUMBER(:p_rate, '99999999999D999999', 'NLS_NUMERIC_CHARACTERS=''.,'''),
                     0, :p_site, :p_fin, :p_bal, :p_balc, 'N', :p_chq, :p_anal, 0, 0, SYSDATE, :p_by, :p_sby, TO_DATE(:p_sdate, 'YYYY-MM-DD'),
                     :p_sb, :p_sbr, :p_sifsc, :p_sac)",
            $b
        );
    }
    eppDpChanged($old ?: ['TRAN_ID' => $id, 'STATE' => 'N'], $empCode);

    $oldDocs = [];
    if ($doc) {
        $oldDocs = array_column(multiRec(
            "SELECT DOC_PATH FROM BCS_TRAN_DOC WHERE TRAN_ID = :p_id AND TRAN_SER = :p_ser",
            [':p_id' => $id, ':p_ser' => EPP_DP_SER]
        ) ?: [], 'DOC_PATH');
        $stored = eppUploadStore($doc, 'direct_payment', strtolower($id) . '_');
        $db = [':p_id' => $id, ':p_ser' => EPP_DP_SER];
        eppTaskExec("DELETE FROM BCS_TRAN_DOC WHERE TRAN_ID = :p_id AND TRAN_SER = :p_ser", $db);
        $db += [':p_name' => mb_substr(pathinfo($doc['name'], PATHINFO_FILENAME) ?: $id, 0, 500), ':p_path' => $stored, ':p_by' => $by];
        eppTaskExec(
            "INSERT INTO BCS_TRAN_DOC (TRAN_ID, TRAN_SER, REF_ID, DOC_NAME, DOC_PATH, CHG_BY, CHG_ON)
             VALUES (:p_id, :p_ser, NULL, :p_name, :p_path, :p_by, SYSDATE)",
            $db
        );
    }
    eppTsCommit();
    if ($oldDocs) {
        eppUploadDelete($oldDocs); // only files this server stored
    }
    apiResponse(true, $old ? "Payment {$id} saved." : "Payment {$id} created. Now add its lines.", eppDpPage($ctx, 'edit', $id));
} catch (Throwable $e) {
    if ($stored !== '') {
        eppUploadDelete([$stored]);
    }
    eppAcFail($e, "saveDirectPayment", "Unable to save the payment.");
}
