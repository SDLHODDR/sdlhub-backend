<?php
/*
 * Payment > Payment Voucher (old misc_payment_sv.php saveDet, see mpCommon.php): replaces the
 * payment's items with those given an amount (each up to what is left on it, keeping its sign)
 * and works out the net amount. The payment (credits - debits) can't be negative.
 * Request:  POST { tranId, rows: [{ id (the item's TRAN_ID), amount ("" = not on the payment) }] }
 * Response: the page (getPayment.php ?id=).
 */

require_once __DIR__ . "/mpCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppMpAccess($empCode, true);
    $ctx = eppVchContext();
    $mp = eppMpMustEdit(eppMpRow(eppItemText($data['tranId'] ?? ''), $ctx['site']), $ctx);

    $items = [];
    foreach (eppMpOpenItems($mp, $ctx) as $it) {
        $items[$it['id']] = $it;
    }
    $errors = [];
    $picked = [];
    $cr = '0.000';
    $dr = '0.000';
    foreach (is_array($data['rows'] ?? null) ? $data['rows'] : [] as $row) {
        $itemId = eppItemText($row['id'] ?? '');
        $field = "amt_{$itemId}";
        $text = trim((string)($row['amount'] ?? ''));
        if ($text === '') {
            continue;
        }
        if (!isset($items[$itemId])) {
            $errors[$field] = "This item can't be paid now (paid, or on another payment). Please reload the page.";
            continue;
        }
        $it = $items[$itemId];
        $amt = eppObAmt($errors, $field, $text, 'amount', 15, true);
        if (isset($errors[$field]) || $amt === '0.00') {
            continue;
        }
        $leftNeg = str_starts_with($it['left'], '-');
        if (str_starts_with($amt, '-') !== $leftNeg) {
            $errors[$field] = $leftNeg ? "This item's balance is negative: please enter a negative amount." : "The amount can't be negative.";
        } elseif (!str_starts_with(eppObSub(ltrim($it['left'], '-'), ltrim($amt, '-')), '-')) {
            $picked[] = [$it, $amt];
            if ($it['debit']) {
                $dr = eppObSub($dr, '-' . $amt);
            } else {
                $cr = eppObSub($cr, '-' . $amt);
            }
        } else {
            $errors[$field] = (float)$it['left'] == 0
                ? "{$it['bill']} is already settled in full elsewhere. Please clear its amount to take it off this payment."
                : "At most " . number_format((float)$it['left'], 2) . " is left on {$it['bill']}.";
        }
    }
    if (!$errors && str_starts_with(eppObSub($cr, $dr), '-')) {
        $errors['items'] = "The debits picked (" . number_format((float)$dr, 2) . ") are more than the credits ("
            . number_format((float)$cr, 2) . "): the payment can't be negative.";
    }
    eppTsErrors($errors);

    $db = [':p_id' => $mp['TRAN_ID']];
    eppTaskExec("DELETE FROM BCS_MISC_PAYMENT_DET WHERE TRAN_ID = :p_id", $db);
    // Copied from the item itself, as the old page (its currency, rate, account, cost centre and party).
    $src = $mp['TYPE'] === 'C'
        ? "SELECT X.TRAN_ID, X.REF_SER_ORG, X.TRAN_DATE, X.TOT_AMT, X.CURR_CODE, X.EXCH_RATE, X.ACCT_CODE, X.CCTR_CODE,
                  'C' AS SUNDRY_TYPE, X.CUST_CODE AS SUNDRY_CODE FROM BCS_RECEIVABLES X"
        : "SELECT X.TRAN_ID, X.REF_SER_ORG, X.TRAN_DATE, X.TOT_AMT, X.CURR_CODE, X.EXCH_RATE, X.ACCT_CODE, X.CCTR_CODE,
                  X.SUNDRY_TYPE, X.SUNDRY_CODE FROM BCS_MISC_PAYABLES X";
    foreach ($picked as [$it, $amt]) {
        $ib = [':p_id' => $mp['TRAN_ID'], ':p_vno' => $it['id'], ':p_amt' => $amt, ':p_flag' => $it['debit'] ? 'D' : 'C'];
        // A bill (VOUCH) keeps its total as the net amount, any other item the amount paid (as before).
        $done = eppTaskExec(
            "INSERT INTO BCS_MISC_PAYMENT_DET (TRAN_ID, TRAN_SER, VOUCH_NO, VOUCH_DATE, NET_AMT, PAY_AMT, CURR_CODE, EXCH_RATE_VOUCH,
                                               DIFF_AMT_EXCH, ACCT_CODE_AP, CCTR_CODE_AP, SUNDRY_TYPE, SUNDRY_CODE, DRCR_FLAG)
             SELECT :p_id, Y.REF_SER_ORG, TRIM(Y.TRAN_ID), Y.TRAN_DATE,
                    CASE WHEN Y.REF_SER_ORG = 'VOUCH' THEN Y.TOT_AMT ELSE " . eppObN(':p_amt') . " END, " . eppObN(':p_amt') . ",
                    Y.CURR_CODE, Y.EXCH_RATE, Y.EXCH_RATE, Y.ACCT_CODE, Y.CCTR_CODE, Y.SUNDRY_TYPE, Y.SUNDRY_CODE, :p_flag
               FROM ({$src}) Y
              WHERE Y.TRAN_ID = :p_vno",
            $ib
        );
        if ($done !== 1) {
            eppTsRollback();
            apiResponse(false, "Item {$it['bill']} isn't there any more. Please reload the page.", null, 409);
        }
    }
    eppMpChanged($mp, $empCode);
    eppTsCommit();
    apiResponse(true, $picked ? "Payment details saved." : "Payment details cleared.", eppMpPage($ctx, 'edit', $mp['TRAN_ID']));
} catch (Throwable $e) {
    eppAcFail($e, "savePaymentItems", "Unable to save the payment details.");
}
