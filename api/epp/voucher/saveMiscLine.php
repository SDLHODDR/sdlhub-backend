<?php
/*
 * Voucher > Miscellaneous / Advance Voucher (old misc_voucher_sv.php saveDet / saveDetAdv, see
 * miscCommon.php): adds or changes a line, works out its tax (GET_TAX, replacing the line's
 * BCS_TAX_TRAN rows) and sets the voucher's amount / tax / net.
 * Request:  POST { kind, tranId, id ("" = new line), acct, cctr, anal, amount (may be negative), env, hsn, remarks }
 * Response: the page (getMisc.php ?id=).
 */

require_once __DIR__ . "/miscCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    $kind = eppMvKind($data['kind'] ?? '');
    eppMvAccess($empCode, $kind, true);
    $ctx = eppVchContext();
    $mv = eppMvMustEdit(eppMvRow($kind, eppItemText($data['tranId'] ?? ''), $ctx['site']), $ctx);
    $lineId = trim((string)($data['id'] ?? ''));
    $old = null;
    if ($lineId !== '') {
        $old = multiRec(
            "SELECT TRIM(ACCT_CODE) AS ACCT, TRIM(CCTR_CODE) AS CCTR, TRIM(ANAL_CODE) AS ANAL, TRIM(TAX_ENV) AS ENV
               FROM BCS_MISC_VOUCHER_DET WHERE ID = :p_id AND TRAN_ID = :p_tran",
            [':p_id' => $lineId, ':p_tran' => $mv['TRAN_ID']]
        )[0] ?? null;
        if (!$old) {
            apiResponse(false, "This line isn't there any more. Please reload the page.", null, 404);
        }
    }

    $errors = [];
    $acct = eppItemText($data['acct'] ?? '');
    if ($acct === '') {
        $errors['acct'] = "Please select the account.";
    } elseif (!eppTsPickable($acct, eppMvLineAccounts($kind, [$acct]), $old && $old['ACCT'] === $acct ? [$acct] : [])) {
        $errors['acct'] = $kind === 'MV' ? "Please select an active expense account (sundry type Others)." : "Please select an active account.";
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
    if ($env !== '' && !eppTsPickable($env, eppMvTaxEnvs($kind, [$env]), $old && (string)$old['ENV'] === $env ? [$env] : [])) {
        $errors['env'] = "Please select an active tax environment.";
    }
    $hsn = eppTsText($errors, 'hsn', $data['hsn'] ?? '', 'HSN no', 50, false);
    $remarks = eppTsText($errors, 'remarks', $data['remarks'] ?? '', 'remarks', 60, false);
    eppTsErrors($errors);

    $b = [
        ':p_tran' => $mv['TRAN_ID'], ':p_acct' => $acct, ':p_cctr' => $cctr, ':p_amt' => $amount, ':p_anal' => $anal === '' ? null : $anal,
        ':p_env' => $env === '' ? null : $env, ':p_rem' => $remarks === '' ? null : $remarks, ':p_hsn' => $hsn === '' ? null : $hsn,
        ':p_emp' => eppAcBy($empCode),
    ];
    $n = eppObN(':p_amt');
    if ($old) {
        $b[':p_id'] = $lineId;
        eppTaskExec(
            "UPDATE BCS_MISC_VOUCHER_DET
                SET ACCT_CODE = :p_acct, CCTR_CODE = :p_cctr, AMOUNT = {$n}, ANAL_CODE = :p_anal, TAX_AMT = 0, BILL_AMT = {$n},
                    TAX_CLASS = NULL, TAX_CHAP = NULL, TAX_ENV = :p_env, REMARKS = :p_rem, HSN_NO = :p_hsn, EMP_CODE = :p_emp
              WHERE ID = :p_id AND TRAN_ID = :p_tran",
            $b
        );
    } else {
        $b[':o_id'] = '';
        eppTaskExec(
            "INSERT INTO BCS_MISC_VOUCHER_DET (TRAN_ID, ACCT_CODE, CCTR_CODE, AMOUNT, ANAL_CODE, TAX_AMT, BILL_AMT, TAX_ENV, REMARKS, HSN_NO, EMP_CODE)
             VALUES (:p_tran, :p_acct, :p_cctr, {$n}, :p_anal, 0, {$n}, :p_env, :p_rem, :p_hsn, :p_emp)
             RETURNING TO_CHAR(ID) INTO :o_id",
            $b,
            [':o_id']
        );
        $lineId = (string)$b[':o_id'];
    }

    // The line's tax: GET_TAX replaces its BCS_TAX_TRAN rows; without an environment they are removed.
    if ($env !== '') {
        $tax = eppMvGetTax($mv['TRAN_ID'], $mv['TRAN_DATE'], $env, $amount, $empCode, $lineId);
        $tb = [':p_tax' => $tax, ':p_id' => $lineId];
        eppTaskExec(
            "UPDATE BCS_MISC_VOUCHER_DET SET TAX_AMT = " . eppObN(':p_tax') . ", BILL_AMT = AMOUNT + " . eppObN(':p_tax') . " WHERE ID = :p_id",
            $tb
        );
    } else {
        $tb = [':p_tran' => $mv['TRAN_ID'], ':p_id' => $lineId];
        eppTaskExec("DELETE FROM BCS_TAX_TRAN WHERE TRAN_ID = :p_tran AND TAX_ON = :p_id", $tb);
    }
    eppMvChanged($kind, $mv, $empCode);
    eppTsCommit();

    apiResponse(true, $old ? "Line changed." : "Line added.", eppMvPage($kind, $ctx, 'edit', $mv['TRAN_ID']));
} catch (Throwable $e) {
    eppAcFail($e, "saveMiscLine", "Unable to save the line.");
}
