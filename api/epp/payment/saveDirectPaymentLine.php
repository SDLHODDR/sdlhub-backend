<?php
/*
 * Payment > Direct Payment (old payment_exp_sv.php saveDet, see dpCommon.php): adds or changes a
 * line, works out its tax (GET_TAX 'E-PAY', replacing the line's BCS_TAX_TRAN rows) and sets the
 * payment's amount / tax / net.
 * Request:  POST { tranId, id ("" = new line), acct, cctr, anal, hsn, env, amount (may be negative), remarks }
 * Response: the page (getDirectPayment.php ?id=).
 */

require_once __DIR__ . "/dpCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppDpAccess($empCode, true);
    $ctx = eppVchContext();
    $dp = eppDpMustEdit(eppDpRow(eppItemText($data['tranId'] ?? ''), $ctx['site']), $ctx);
    $lineId = trim((string)($data['id'] ?? ''));
    $old = null;
    if ($lineId !== '') {
        $old = multiRec(
            "SELECT TRIM(ACCT_CODE) AS ACCT, TRIM(CCTR_CODE) AS CCTR, TRIM(ANAL_CODE) AS ANAL, TRIM(TAX_ENV) AS ENV
               FROM BCS_PAYMENT_EXP_DET WHERE ID = TO_NUMBER(:p_id) AND TRAN_ID = :p_tran",
            [':p_id' => preg_match('/^\d+$/', $lineId) ? $lineId : '0', ':p_tran' => $dp['TRAN_ID']]
        )[0] ?? null;
        if (!$old) {
            apiResponse(false, "This line isn't there any more. Please reload the page.", null, 404);
        }
    }

    $errors = [];
    $acct = eppItemText($data['acct'] ?? '');
    if ($acct === '') {
        $errors['acct'] = "Please select the account.";
    } elseif (!eppTsPickable($acct, eppDpLineAccounts([$acct]), $old && $old['ACCT'] === $acct ? [$acct] : [])) {
        $errors['acct'] = "Please select an active expense account (sundry type Others).";
    }
    $cctr = eppItemText($data['cctr'] ?? '');
    if ($cctr === '') {
        $errors['cctr'] = "Please select the cost centre.";
    } elseif (!isset($errors['acct']) && !eppTsPickable($cctr, eppObAcctCctrs($acct, [$cctr]), $old && $old['ACCT'] === $acct && $old['CCTR'] === $cctr ? [$cctr] : [])) {
        $errors['cctr'] = "Please select a cost centre of this account.";
    }
    $anal = eppItemText($data['anal'] ?? '');
    if ($anal !== '' && !isset($errors['acct'])
        && !eppTsPickable($anal, eppVchAnalyses($acct, [$anal]), $old && $old['ACCT'] === $acct && (string)$old['ANAL'] === $anal ? [$anal] : [])) {
        $errors['anal'] = "Please select an analysis of this account.";
    }
    $amount = eppObAmt($errors, 'amount', $data['amount'] ?? '', 'amount', 11, true);
    if (!isset($errors['amount']) && $amount === '0.00') {
        $errors['amount'] = trim((string)($data['amount'] ?? '')) === '' ? "Please enter the amount." : "The amount can't be zero.";
    }
    $env = eppItemText($data['env'] ?? '');
    if ($env !== '' && !eppTsPickable($env, eppDpTaxEnvs([$env]), $old && (string)$old['ENV'] === $env ? [$env] : [])) {
        $errors['env'] = "Please select an active tax environment.";
    }
    $hsn = eppTsText($errors, 'hsn', $data['hsn'] ?? '', 'HSN no', 50, false);
    $remarks = eppTsText($errors, 'remarks', $data['remarks'] ?? '', 'remarks', 60, false);
    eppTsErrors($errors);

    $b = [
        ':p_tran' => $dp['TRAN_ID'], ':p_acct' => $acct, ':p_cctr' => $cctr, ':p_amt' => $amount, ':p_anal' => $anal === '' ? null : $anal,
        ':p_env' => $env === '' ? null : $env, ':p_rem' => $remarks === '' ? null : $remarks, ':p_hsn' => $hsn === '' ? null : $hsn,
        ':p_emp' => eppAcBy($empCode),
    ];
    $num = eppObN(':p_amt');
    if ($old) {
        $b[':p_id'] = $lineId;
        eppTaskExec(
            "UPDATE BCS_PAYMENT_EXP_DET
                SET ACCT_CODE = :p_acct, CCTR_CODE = :p_cctr, AMOUNT = {$num}, ANAL_CODE = :p_anal, TAX_AMT = 0, NET_AMT = {$num},
                    TAX_CLASS = NULL, TAX_CHAP = NULL, TAX_ENV = :p_env, REMARKS = :p_rem, HSN_NO = :p_hsn, EMP_CODE = :p_emp
              WHERE ID = TO_NUMBER(:p_id) AND TRAN_ID = :p_tran",
            $b
        );
    } else {
        $b[':o_id'] = '';
        eppTaskExec(
            "INSERT INTO BCS_PAYMENT_EXP_DET (TRAN_ID, ACCT_CODE, CCTR_CODE, AMOUNT, ANAL_CODE, TAX_AMT, NET_AMT, TAX_ENV, REMARKS, HSN_NO, EMP_CODE)
             VALUES (:p_tran, :p_acct, :p_cctr, {$num}, :p_anal, 0, {$num}, :p_env, :p_rem, :p_hsn, :p_emp)
             RETURNING TO_CHAR(ID) INTO :o_id",
            $b,
            [':o_id']
        );
        $lineId = (string)$b[':o_id'];
    }
    // The line's tax: GET_TAX replaces its BCS_TAX_TRAN rows; without an environment they are removed.
    if ($env !== '') {
        $tax = eppDpGetTax($dp['TRAN_ID'], $dp['TRAN_DATE'], $env, $amount, $empCode, $lineId);
        $tb = [':p_tax' => $tax, ':p_id' => $lineId];
        eppTaskExec(
            "UPDATE BCS_PAYMENT_EXP_DET SET TAX_AMT = " . eppObN(':p_tax') . ", NET_AMT = AMOUNT + " . eppObN(':p_tax') . " WHERE ID = TO_NUMBER(:p_id)",
            $tb
        );
    } else {
        $tb = [':p_tran' => $dp['TRAN_ID'], ':p_id' => $lineId];
        eppTaskExec("DELETE FROM BCS_TAX_TRAN WHERE TRAN_ID = :p_tran AND TAX_ON = :p_id", $tb);
    }
    eppDpChanged($dp, $empCode);
    eppTsCommit();
    apiResponse(true, $old ? "Line changed." : "Line added.", eppDpPage($ctx, 'edit', $dp['TRAN_ID']));
} catch (Throwable $e) {
    eppAcFail($e, "saveDirectPaymentLine", "Unable to save the line.");
}
