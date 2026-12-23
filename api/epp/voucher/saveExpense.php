<?php
/*
 * Voucher > Expense Voucher (old exp_voucher_sv.php saveVoucher, see expenseCommon.php): adds or
 * changes a voucher's header. Kinds of EXP_TYPE 'E-PAY' are for the party "Other" (type O).
 * Request:  POST { id ("" = new), date, setup, type, code, billNo, billDate, acct, cctr, crTerm, remarks }
 * Response: the page (getExpense.php ?id=) of the voucher saved.
 */

require_once __DIR__ . "/expenseCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppExAccess($empCode, true);
    $ctx = eppVchContext();
    $id = trim((string)($data['id'] ?? ''));
    $old = $id !== '' ? eppExMustEdit(eppExRow($id, $ctx['site']), $ctx) : null;

    $errors = [];
    $date = eppVchYearDate($errors, 'date', $data['date'] ?? '', 'voucher date', $ctx);
    $setup = trim((string)($data['setup'] ?? ''));
    if (!eppTsIn($setup, eppExSetups())) {
        $errors['setup'] = "Please select the expense description.";
    } elseif ($old && $old['SETUP_ID'] !== $setup) {
        $n = (int)(multiRec(
            "SELECT (SELECT COUNT(*) FROM BCS_EXP_TRAN_DET WHERE EXP_TRAN_ID = TO_NUMBER(:p_id))
                  + (SELECT COUNT(*) FROM BCS_EXP_TRAN_COL WHERE EXP_TRAN_ID = TO_NUMBER(:p_id)) AS N FROM DUAL",
            [':p_id' => $old['ID']]
        )[0]['N'] ?? 0);
        if ($n > 0) {
            $errors['setup'] = "Please remove the voucher's account lines and detail rows before choosing another expense description.";
        }
    }
    $ePay = !isset($errors['setup']) && eppExSetupType($setup) === 'E-PAY';
    $type = $ePay ? 'O' : strtoupper(trim((string)($data['type'] ?? '')));
    $code = $ePay ? 'OTHER' : eppItemText($data['code'] ?? '');
    $sameParty = $old && $old['TYPE'] === $type && $old['CODE'] === $code;
    if (!eppTsIn($type, eppObSundryTypes()) && !$sameParty) {
        $errors['type'] = "Please select the sundry type.";
    } elseif ($code === '') {
        $errors['code'] = "Please select the sundry name.";
    } elseif (!$sameParty && !eppTsIn($code, eppObParties($ctx['site'], $type))) {
        $errors['code'] = "Please select a party of this sundry type at {$ctx['site']}.";
    }
    $billNo = eppTsText($errors, 'billNo', $data['billNo'] ?? '', 'bill no', 20);
    $billDate = eppObDate($errors, 'billDate', $data['billDate'] ?? '', 'bill date');

    $acct = eppItemText($data['acct'] ?? '');
    $cctr = eppItemText($data['cctr'] ?? '');
    if ($acct === '') {
        $errors['acct'] = "Please select the account.";
    } elseif (!isset($errors['type']) && !eppTsPickable($acct, eppMvHeaderAccounts('AV', $type, [$acct]), $old && $old['ACCT'] === $acct ? [$acct] : [])) {
        $errors['acct'] = "Please select an active account of this sundry type.";
    }
    if ($cctr === '') {
        $errors['cctr'] = "Please select the cost centre.";
    } elseif (!isset($errors['acct']) && !eppTsPickable($cctr, eppObAcctCctrs($acct, [$cctr]), $old && $old['ACCT'] === $acct && $old['CCTR'] === $cctr ? [$cctr] : [])) {
        $errors['cctr'] = "Please select a cost centre of this account.";
    }
    $crTerm = eppItemText($data['crTerm'] ?? '');
    $term = null;
    foreach (eppMvCreditTerms([$crTerm]) as $t) {
        $term = $t['value'] === $crTerm ? $t : $term;
    }
    if ($crTerm === '') {
        $errors['crTerm'] = "Please select the credit term.";
    } elseif (!$term || (!empty($term['inactive']) && !($old && $old['CR_TERM'] === $crTerm))) {
        $errors['crTerm'] = "Please select an active credit term.";
    }
    $remarks = eppTsText($errors, 'remarks', $data['remarks'] ?? '', 'remarks', 60, false);
    eppTsErrors($errors);

    $due = date('Y-m-d', strtotime($billDate . ' +' . (int)$term['days'] . ' days')); // due on the bill date + the term's days
    $b = [
        ':p_date' => $date, ':p_setup' => $setup, ':p_code' => $code, ':p_type' => $type, ':p_acct' => $acct, ':p_cctr' => $cctr,
        ':p_curr' => $ctx['curr'], ':p_bill' => $billNo, ':p_billdt' => $billDate, ':p_term' => $crTerm, ':p_due' => $due,
        ':p_rem' => $remarks === '' ? null : $remarks, ':p_by' => eppAcBy($empCode),
    ];
    if ($old) {
        $b[':p_id'] = $old['ID'];
        $done = eppTaskExec(
            "UPDATE BCS_EXP_TRAN
                SET TRAN_DATE = TO_DATE(:p_date, 'YYYY-MM-DD'), SETUP_ID = TO_NUMBER(:p_setup), SUNDRY_CODE = :p_code, SUNDRY_TYPE = :p_type,
                    ACCT_CODE_AP = :p_acct, CCTR_CODE_AP = :p_cctr, CURR_CODE = :p_curr, BILL_NO = :p_bill,
                    BILL_DATE = TO_DATE(:p_billdt, 'YYYY-MM-DD'), CR_TERM = :p_term, DUE_DATE = TO_DATE(:p_due, 'YYYY-MM-DD'),
                    REMARKS = :p_rem, CHG_ON = SYSDATE, CHG_BY = :p_by
              WHERE ID = TO_NUMBER(:p_id) AND NVL(STATUS, 'N') = 'N'",
            $b
        );
        if ($done !== 1) {
            eppTsRollback();
            apiResponse(false, "Expense voucher {$old['ID']} was just made into a voucher by someone else. Please reload the page.", null, 409);
        }
        $id = $old['ID'];
    } else {
        $b += [':p_site' => $ctx['site'], ':o_id' => ''];
        eppTaskExec(
            "INSERT INTO BCS_EXP_TRAN (SETUP_ID, TRAN_ID, TRAN_DATE, SITE_CODE, SUNDRY_CODE, SUNDRY_TYPE, ACCT_CODE_AP, CCTR_CODE_AP, CURR_CODE,
                                       BILL_NO, BILL_DATE, CR_TERM, DUE_DATE, AMOUNT, TAX_AMT, TOT_AMT, STATUS, REMARKS, CHG_ON, CHG_BY)
             VALUES (TO_NUMBER(:p_setup), NULL, TO_DATE(:p_date, 'YYYY-MM-DD'), :p_site, :p_code, :p_type, :p_acct, :p_cctr, :p_curr,
                     :p_bill, TO_DATE(:p_billdt, 'YYYY-MM-DD'), :p_term, TO_DATE(:p_due, 'YYYY-MM-DD'), 0, 0, 0, 'N', :p_rem, SYSDATE, :p_by)
             RETURNING TO_CHAR(ID) INTO :o_id",
            $b,
            [':o_id']
        );
        $id = (string)$b[':o_id'];
    }
    eppTsCommit();

    apiResponse(true, $old ? EPP_EX_NAME . " {$id} saved." : EPP_EX_NAME . " {$id} created. Now add its account lines and details.",
        eppExPage($ctx, 'edit', $id));
} catch (Throwable $e) {
    eppAcFail($e, "saveExpense", "Unable to save the expense voucher.");
}
