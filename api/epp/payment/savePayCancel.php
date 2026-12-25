<?php
/*
 * Payment > Payment Dishonor / Cancel (old payment_dishonor_sv.php saveData, see pcCommon.php):
 * adds one for an authorized payment (its bank, mode, reference and accounts copied), or changes
 * its date, type and remarks (the payment can't be changed).
 * Request:  POST { id ("" = new), paymentNo, date, revTran, remarks }
 * Response: the page (getPayCancel.php ?id=) of the one saved.
 */

require_once __DIR__ . "/pcCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppPcAccess($empCode, true);
    $ctx = eppVchContext();
    $id = eppItemText($data['id'] ?? '');
    $old = $id !== '' ? eppPcMustEdit(eppPcRow($id, $ctx['site']), $ctx) : null;

    $errors = [];
    $pay = null;
    if ($old) {
        $pay = eppPcPayment($old['PAYMENT_NO'], $ctx['site']);
    } else {
        $payNo = eppItemText($data['paymentNo'] ?? '');
        if ($payNo === '') {
            $errors['paymentNo'] = "Please select the payment.";
        } elseif (!eppTsIn($payNo, eppPcPayments($ctx))) {
            $errors['paymentNo'] = "Please select an authorized payment of the last " . EPP_PC_MONTHS . " months without an open dishonor / cancel.";
        } else {
            $pay = eppPcPayment($payNo, $ctx['site']);
            $left = array_filter(eppPcLines($payNo, ''), fn($l) => $l['doneIn'] === '');
            if (!$left) {
                $errors['paymentNo'] = "All the bills of this payment are already dishonored / cancelled.";
            }
        }
    }
    $date = eppVchYearDate($errors, 'date', $data['date'] ?? '', 'date', $ctx);
    if ($date !== '' && !isset($errors['date']) && $pay && $date < $pay['date']) {
        $errors['date'] = "The date can't be before the payment's (" . date('d-m-Y', strtotime($pay['date'])) . ").";
    }
    $rev = strtoupper(trim((string)($data['revTran'] ?? '')));
    if (!eppTsIn($rev, EPP_PC_TYPES)) {
        $errors['revTran'] = "Please select Dishonor or Cancel.";
    }
    $remarks = eppTsText($errors, 'remarks', $data['remarks'] ?? '', 'remarks', 60, true, false);
    eppTsErrors($errors);

    $by = eppAcBy($empCode);
    $b = [':p_date' => $date, ':p_rev' => $rev, ':p_rem' => $remarks, ':p_by' => $by];
    if ($old) {
        $b[':p_id'] = $old['TRAN_ID'];
        $done = eppTaskExec(
            "UPDATE BCS_MISC_PAYMENT_CANC SET TRAN_DATE = TO_DATE(:p_date, 'YYYY-MM-DD'), EFF_DATE = TO_DATE(:p_date, 'YYYY-MM-DD'),
                    REV_TRAN = :p_rev, REMARKS = :p_rem, CHG_ON = SYSDATE, CHG_BY = :p_by
              WHERE TRAN_ID = :p_id AND NVL(CONFIRMED, 'N') IN ('N', 'T')",
            $b
        );
        if ($done !== 1) {
            eppTsRollback();
            apiResponse(false, "{$old['TRAN_ID']} was just authorized or changed by someone else. Please reload the page.", null, 409);
        }
        eppPcChanged($old, $empCode, false);
        $id = $old['TRAN_ID'];
    } else {
        $id = trim((string)(multiRec(
            "SELECT UTILITY_PROC.GET_TRANID(:p_site, :p_year, 'PC') AS TRAN_ID FROM DUAL",
            [':p_site' => $ctx['site'], ':p_year' => $ctx['year']]
        )[0]['TRAN_ID'] ?? ''));
        if ($id === '') {
            throw new RuntimeException("No number from GET_TRANID for {$ctx['site']} {$ctx['year']} PC");
        }
        // As the old save: the payment's own facts (REF_DATE is the payment's date); the total is
        // the payment's until the bills are ticked.
        $b += [':p_id' => $id, ':p_pay' => $pay['id'], ':p_site' => $ctx['site'], ':p_curr' => $ctx['curr']];
        $done = eppTaskExec(
            "INSERT INTO BCS_MISC_PAYMENT_CANC (TRAN_ID, TRAN_DATE, EFF_DATE, TRAN_TYPE, PAYMENT_NO, SUNDRY_TYPE, SUNDRY_CODE, BANK_CODE, PAY_MODE,
                                                REF_DATE, NET_AMT, CURR_CODE, BANK_CHARGES, EXCH_RATE, ACCT_CODE_BC, CCTR_CODE_BC, CURR_CODE_BC,
                                                REMARKS, CCTR_CODE_BAL, CONFIRMED, REF_NO, NET_AMT_BC, SITE_CODE, FIN_ENTITY, EXCH_RATE_BC,
                                                CCTR_CODE_CF, ACCT_CODE_CF, ACCT_CODE_BAL, DIFF_AMT_EXCH, PARENT_TRAN_ID, REV_TRAN, CHG_ON, CHG_BY)
             SELECT :p_id, TO_DATE(:p_date, 'YYYY-MM-DD'), TO_DATE(:p_date, 'YYYY-MM-DD'), P.TRAN_TYPE, P.TRAN_ID, P.SUNDRY_TYPE, P.SUNDRY_CODE,
                    P.BANK_CODE, P.PAY_MODE, TRUNC(P.TRAN_DATE), P.NET_AMT, :p_curr, P.BANK_CHARGES, NVL(P.EXCH_RATE, 1), P.ACCT_CODE_BC,
                    P.CCTR_CODE_BC, P.CURR_CODE, :p_rem, P.CCTR_CODE_BAL, 'N', P.REF_NO, NVL(P.NET_AMT_BC, P.NET_AMT), :p_site, P.FIN_ENTITY,
                    NVL(P.EXCH_RATE, 1), P.CCTR_CODE_CF, P.ACCT_CODE_CF, P.ACCT_CODE_BAL, P.DIFF_AMT_EXCH, P.PARENT_TRAN_ID, :p_rev, SYSDATE, :p_by
               FROM BCS_MISC_PAYMENT P
              WHERE P.TRAN_ID = :p_pay AND P.SITE_CODE = :p_site AND P.CONFIRMED = 'Y'",
            $b
        );
        if ($done !== 1) {
            eppTsRollback();
            apiResponse(false, "Payment {$pay['id']} was just changed by someone else. Please reload the page.", null, 409);
        }
    }
    eppTsCommit();
    apiResponse(true, $old ? "{$id} saved." : "{$id} created. Now tick the bills to reverse.", eppPcPage($ctx, 'edit', $id));
} catch (Throwable $e) {
    eppAcFail($e, "savePayCancel", "Unable to save the payment dishonor / cancel.");
}
