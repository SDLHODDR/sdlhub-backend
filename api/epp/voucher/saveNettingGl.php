<?php
/*
 * Voucher > Netting of Journal Voucher (old journal_knowking_sv.php saveAdjData, General
 * Ledger, see nettingCommon.php): adds a General Ledger line (Sundry To = General Ledger).
 * Request:  POST { tranId, acct, cctr, amount, drcr (D | C) }
 * Response: the page (getNetting.php ?id=).
 */

require_once __DIR__ . "/nettingCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppNjAccess($empCode, true);
    $ctx = eppVchContext();
    $jv = eppNjLockForChange(eppItemText($data['tranId'] ?? ''), $ctx, $empCode);
    if ($jv['TT'] !== 'G') {
        eppTsRollback();
        apiResponse(false, "General Ledger lines are for a voucher to the General Ledger.", null, 400);
    }
    $errors = [];
    // All active cost centres, as the old popup.
    [$acct, $cctr] = eppObAcctCctr($errors, $data, 'all', true);
    $amount = eppNjAmt($errors, 'amount', $data['amount'] ?? '', 'amount');
    if (!isset($errors['amount']) && $amount === '0.000') {
        $errors['amount'] = trim((string)($data['amount'] ?? '')) === '' ? "Please enter the amount." : "The amount must be more than zero.";
    }
    $drcr = strtoupper(trim((string)($data['drcr'] ?? '')));
    if (!in_array($drcr, ['D', 'C'], true)) {
        $errors['drcr'] = "Please select Debit or Credit.";
    }
    if ($errors) {
        eppTsRollback();
        eppTsErrors($errors);
    }
    $b = [
        ':p_id' => $jv['TRAN_ID'], ':p_date' => $jv['TRAN_DATE'], ':p_amt' => $amount, ':p_curr' => $ctx['curr'], ':p_rate' => $ctx['rate'],
        ':p_acct' => $acct, ':p_cctr' => $cctr, ':p_code' => $jv['CF'], ':p_drcr' => $drcr,
    ];
    $n = "TO_NUMBER(:p_amt, '999999999999999999D999', 'NLS_NUMERIC_CHARACTERS=''.,''')";
    eppTaskExec(
        "INSERT INTO BCS_JOURNAL_ADJ (ID, TRAN_ID, TRAN_SER, VOUCH_NO, VOUCH_DATE, NET_AMT, PAY_AMT, CURR_CODE, EXCH_RATE_VOUCH,
                                      ACCT_CODE_AP, CCTR_CODE_AP, SUNDRY_TYPE, SUNDRY_CODE, DRCR_FLAG, TAB_FLAG)
         VALUES (NULL, :p_id, 'JOUR', :p_id, TO_DATE(:p_date, 'YYYY-MM-DD'), {$n}, {$n}, :p_curr, " . eppObN(':p_rate') . ",
                 :p_acct, :p_cctr, 'G', :p_code, :p_drcr, '2')",
        $b
    );
    eppNjRetotal($jv['TRAN_ID'], eppAcBy($empCode));
    eppTsCommit();
    apiResponse(true, "General Ledger line added.", eppNjPage($ctx, 'edit', $jv['TRAN_ID']));
} catch (Throwable $e) {
    eppAcFail($e, "saveNettingGl", "Unable to add the line.");
}
