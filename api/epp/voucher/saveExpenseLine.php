<?php
/*
 * Voucher > Expense Voucher (old exp_voucher_sv.php saveAccount, see expenseCommon.php): adds or
 * changes an account line (the kind's accounts), its tax from the tax environment (GET_TAX
 * 'M-VOUC', nothing kept), and sets the voucher's amount / tax / net.
 * Request:  POST { tranId (the voucher's ID), id ("" = new), acct, cctr, anal, hsn, env, amount, remarks }
 * Response: the page (getExpense.php ?id=).
 */

require_once __DIR__ . "/expenseCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppExAccess($empCode, true);
    $ctx = eppVchContext();
    $ex = eppExMustEdit(eppExRow(trim((string)($data['tranId'] ?? '')), $ctx['site']), $ctx);
    $lineId = trim((string)($data['id'] ?? ''));
    $old = null;
    if ($lineId !== '') {
        $old = preg_match('/^\d{1,12}$/', $lineId) ? (multiRec(
            "SELECT TRIM(ACCT_CODE) AS ACCT, TRIM(CCTR_CODE) AS CCTR, TRIM(ANAL_CODE) AS ANAL, TRIM(TAX_ENV) AS ENV
               FROM BCS_EXP_TRAN_DET WHERE ID = TO_NUMBER(:p_id) AND EXP_TRAN_ID = TO_NUMBER(:p_tran)",
            [':p_id' => $lineId, ':p_tran' => $ex['ID']]
        )[0] ?? null) : null;
        if (!$old) {
            apiResponse(false, "This line isn't there any more. Please reload the page.", null, 404);
        }
    }

    $errors = [];
    $acct = eppItemText($data['acct'] ?? '');
    $sameAcct = $old && $old['ACCT'] === $acct;
    if ($acct === '') {
        $errors['acct'] = "Please select the account.";
    } elseif (!$sameAcct && !in_array($acct, array_column(eppExLineAccounts($ex['SETUP_ID']), 'value'), true)) {
        $errors['acct'] = "Please select an active account set up for this expense description.";
    }
    $cctr = eppItemText($data['cctr'] ?? '');
    $anal = eppItemText($data['anal'] ?? '');
    $env = eppItemText($data['env'] ?? '');
    // Offered now for the kind and account; a saved line keeps its own values while its account is unchanged.
    $opts = isset($errors['acct']) ? null : eppExLineOptions($ex['SETUP_ID'], $acct);
    $allowed = fn(string $value, string $list, string $oldKey) => in_array($value, array_column(array_filter(
        $opts[$list], fn($o) => empty($o['inactive'])), 'value'), true) || ($sameAcct && (string)$old[$oldKey] === $value);
    if ($cctr === '') {
        $errors['cctr'] = "Please select the cost centre.";
    } elseif ($opts && !$allowed($cctr, 'cctrs', 'CCTR')) {
        $errors['cctr'] = "Please select a cost centre set up for this account.";
    }
    if ($anal !== '' && $opts && !$allowed($anal, 'analyses', 'ANAL')) {
        $errors['anal'] = "Please select an analysis of this account.";
    }
    if ($env !== '' && $opts && !$allowed($env, 'taxEnvs', 'ENV')) {
        $errors['env'] = "Please select a tax environment set up for this account.";
    }
    $amount = eppObAmt($errors, 'amount', $data['amount'] ?? '', 'amount', 11, true);
    if (!isset($errors['amount']) && $amount === '0.00') {
        $errors['amount'] = trim((string)($data['amount'] ?? '')) === '' ? "Please enter the amount." : "The amount can't be zero.";
    }
    $hsn = eppTsText($errors, 'hsn', $data['hsn'] ?? '', 'HSN no', 50, false);
    $remarks = eppTsText($errors, 'remarks', $data['remarks'] ?? '', 'remarks', 60, false);
    eppTsErrors($errors);

    eppExLock($ex);
    $tax = $env !== '' ? eppMvPreviewTax($ex['ID'], $ex['TRAN_DATE'], $env, $amount, $empCode) : '0.00';
    $b = [
        ':p_tran' => $ex['ID'], ':p_acct' => $acct, ':p_cctr' => $cctr, ':p_amt' => $amount, ':p_tax' => $tax,
        ':p_anal' => $anal === '' ? null : $anal, ':p_env' => $env === '' ? null : $env, ':p_hsn' => $hsn === '' ? null : $hsn,
        ':p_rem' => $remarks === '' ? null : $remarks, ':p_by' => eppAcBy($empCode),
    ];
    $n = eppObN(':p_amt');
    $t = eppObN(':p_tax');
    if ($old) {
        $b[':p_id'] = $lineId;
        eppTaskExec(
            "UPDATE BCS_EXP_TRAN_DET
                SET ACCT_CODE = :p_acct, CCTR_CODE = :p_cctr, AMOUNT = {$n}, ANAL_CODE = :p_anal, HSN_NO = :p_hsn, TAX_AMT = {$t},
                    TAX_ENV = :p_env, TOT_AMT = {$n} + {$t}, REMARKS = :p_rem, CHG_ON = SYSDATE, CHG_BY = :p_by
              WHERE ID = TO_NUMBER(:p_id) AND EXP_TRAN_ID = TO_NUMBER(:p_tran)",
            $b
        );
    } else {
        eppTaskExec(
            "INSERT INTO BCS_EXP_TRAN_DET (EXP_TRAN_ID, ACCT_CODE, CCTR_CODE, AMOUNT, ANAL_CODE, HSN_NO, TAX_AMT, TAX_ENV, TOT_AMT, REMARKS, CHG_ON, CHG_BY)
             VALUES (TO_NUMBER(:p_tran), :p_acct, :p_cctr, {$n}, :p_anal, :p_hsn, {$t}, :p_env, {$n} + {$t}, :p_rem, SYSDATE, :p_by)",
            $b
        );
    }
    eppExTotals($ex['ID'], $empCode);
    eppTsCommit();

    apiResponse(true, $old ? "Line changed." : "Line added.", eppExPage($ctx, 'edit', $ex['ID']));
} catch (Throwable $e) {
    eppAcFail($e, "saveExpenseLine", "Unable to save the line.");
}
