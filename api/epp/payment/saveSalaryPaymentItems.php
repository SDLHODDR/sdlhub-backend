<?php
/*
 * Payment > Salary Payment (old payment_salary_sv.php saveDet, see spCommon.php): replaces the
 * rows of the employees shown in the details popup with the bills given an amount (each up to
 * what is left on it, keeping its sign) and works out the net amount. An employee whose bills are
 * all cleared comes off the payment; an employee's recoveries can't be more than their pay.
 * Request:  POST { tranId, emps: [codes shown], rows: [{ id (the bill's TRAN_ID), amount ("" = not on the payment) }] }
 * Response: the page (getSalaryPayment.php ?id=).
 */

require_once __DIR__ . "/spCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppSpAccess($empCode, true);
    $ctx = eppVchContext();
    $sp = eppSpMustEdit(eppSpRow(eppItemText($data['tranId'] ?? ''), $ctx['site']), $ctx);

    $errors = [];
    $codes = eppSpPickedEmployees($errors, $sp, $ctx, $data['emps'] ?? [], '');
    eppTsErrors($errors);
    $items = [];
    $names = [];
    foreach (eppSpOpenItems($sp, $ctx, $codes) as $e) {
        $names[$e['emp']] = $e['name'];
        foreach ($e['items'] as $it) {
            $items[$it['id']] = $it + ['emp' => $e['emp']];
        }
    }
    $picked = [];
    $net = [];
    foreach (is_array($data['rows'] ?? null) ? $data['rows'] : [] as $row) {
        $itemId = eppItemText($row['id'] ?? '');
        $field = "amt_{$itemId}";
        $text = trim((string)($row['amount'] ?? ''));
        if ($text === '') {
            continue;
        }
        if (!isset($items[$itemId])) {
            $errors[$field] = "This bill can't be paid now (paid, or on another payment). Please reload the page.";
            continue;
        }
        $it = $items[$itemId];
        $amt = eppObAmt($errors, $field, $text, 'amount', 15, true);
        if (isset($errors[$field]) || $amt === '0.00') {
            continue;
        }
        $leftNeg = str_starts_with($it['left'], '-');
        if (str_starts_with($amt, '-') !== $leftNeg) {
            $errors[$field] = $leftNeg ? "This bill's balance is negative: please enter a negative amount." : "The amount can't be negative.";
        } elseif (str_starts_with(eppObSub(ltrim($it['left'], '-'), ltrim($amt, '-')), '-')) {
            $errors[$field] = (float)$it['left'] == 0
                ? "{$it['bill']} is already settled in full elsewhere. Please clear its amount to take it off this payment."
                : "At most " . number_format((float)$it['left'], 2) . " is left on {$it['bill']}.";
        } else {
            $picked[] = [$it, $amt];
            $net[$it['emp']] = eppObSub($net[$it['emp']] ?? '0.000', $it['recovered'] ? $amt : '-' . $amt);
        }
    }
    if (!$errors) {
        foreach ($net as $emp => $amt) {
            if (str_starts_with($amt, '-')) {
                $errors["emp_{$emp}"] = "{$names[$emp]}: the recoveries picked are " . number_format(abs((float)$amt), 2)
                    . " more than the pay. An employee's payment can't be negative.";
            }
        }
    }
    eppTsErrors($errors);

    // The employees shown: their old rows go, the bills picked come back (all in this transaction).
    $db = [':p_id' => $sp['TRAN_ID']];
    $in = [];
    foreach ($codes as $i => $c) {
        $in[] = ":p_e{$i}";
        $db[":p_e{$i}"] = $c;
    }
    eppTaskExec("DELETE FROM BCS_MISC_PAYMENT_DET WHERE TRAN_ID = :p_id AND SUNDRY_CODE IN (" . implode(', ', $in) . ")", $db);
    foreach ($picked as [$it, $amt]) {
        $rec = $it['recovered'];
        $ib = [':p_id' => $sp['TRAN_ID'], ':p_vno' => $it['id'], ':p_amt' => $amt, ':p_instr' => $rec ? '0' : '1', ':p_flag' => $rec ? 'C' : 'D'];
        // Copied from the bill itself, as the old save (series, date, total, currency, rate, account, employee).
        $done = eppTaskExec(
            "INSERT INTO BCS_MISC_PAYMENT_DET (TRAN_ID, TRAN_SER, VOUCH_NO, VOUCH_DATE, NET_AMT, PAY_AMT, CURR_CODE, EXCH_RATE_VOUCH,
                                               DIFF_AMT_EXCH, ACCT_CODE_AP, CCTR_CODE_AP, SUNDRY_TYPE, SUNDRY_CODE, INSTR_NO, REF_SER_ORG,
                                               DRCR_FLAG)
             SELECT :p_id, X.TRAN_SER, TRIM(X.TRAN_ID), X.TRAN_DATE, X.TOT_AMT, " . eppObN(':p_amt') . ", X.CURR_CODE, X.EXCH_RATE,
                    X.EXCH_RATE, X.ACCT_CODE, X.CCTR_CODE, 'E', X.SUNDRY_CODE, TO_NUMBER(:p_instr), X.REF_SER_ORG, :p_flag
               FROM BCS_MISC_PAYABLES X
              WHERE X.TRAN_ID = :p_vno AND X.SUNDRY_TYPE = 'E'",
            $ib
        );
        if ($done !== 1) {
            eppTsRollback();
            apiResponse(false, "Bill {$it['bill']} isn't there any more. Please reload the page.", null, 409);
        }
    }
    eppSpChanged($sp, $empCode);
    eppTsCommit();
    $n = count($net);
    apiResponse(true, $picked ? "Bills saved for {$n} employee" . ($n === 1 ? '' : 's') . "." : "Bills cleared.", eppSpPage($ctx, 'edit', $sp['TRAN_ID']));
} catch (Throwable $e) {
    eppAcFail($e, "saveSalaryPaymentItems", "Unable to save the bills.");
}
