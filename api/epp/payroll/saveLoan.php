<?php
/*
 * Adds or changes a loan (old loans_sv.php?saveData). Sent as multipart/form-data:
 *   loanNo ('' = add), the form fields (EPP_LOAN_FIELDS), document? (file; replaces the current one)
 * New loans get the next number (highest + 1, 10 digits, as before). The loan is un-authorized (N) until sent
 * for authorization; only un-authorized loans can be changed. Balance = Loan Amount - Recover Amount.
 * Response: { loan (as getLoan), loans (the picker list) }. Field errors come back in `errors` (400).
 */

require_once __DIR__ . "/loanCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

$stored = '';
try {
    eppLoanAccess($empCode, true);
    $site = eppLoanSite();
    $input = !empty($_POST) ? $_POST : $data;
    $loanNo = trim((string)($input['loanNo'] ?? ''));
    $current = null;
    if ($loanNo !== '') {
        $current = eppLoanGet($loanNo, $site);
        if (!$current) {
            apiResponse(false, "This loan no longer exists. Please reload.", null, 404);
        }
        if ($current['status'] !== 'N') {
            $msg = $current['status'] === 'T' ? "This loan is awaiting authorization and can't be changed."
                : "An authorized loan can't be changed.";
            apiResponse(false, $msg, null, 409);
        }
    }

    $sizes = eppVndSizes([EPP_LOAN_TABLE])[EPP_LOAN_TABLE] ?? [];
    $errors = [];
    $values = [];
    foreach (EPP_LOAN_FIELDS as $col => [$label, $type, $required]) {
        $values[$col] = eppVndValue($errors, $col, $label, $input[$col] ?? null, $sizes[$col] ?? null, $type, $required);
    }
    $options = eppLoanOptions($site);
    $was = $current['values'] ?? [];
    eppVndInList($errors, 'EMP_CODE', 'Employee', $values['EMP_CODE'], $options['employees'], $was['EMP_CODE'] ?? null);
    eppVndInList($errors, 'SCHEME_NO', 'Scheme No', $values['SCHEME_NO'], $options['schemes'], $was['SCHEME_NO'] ?? null);
    eppVndInList($errors, 'ACCT_CODE_LOAN', 'Loan Account', $values['ACCT_CODE_LOAN'], $options['accounts'], $was['ACCT_CODE_LOAN'] ?? null);
    eppVndInList($errors, 'CCTR_CODE_LOAN', 'Cost Center', $values['CCTR_CODE_LOAN'], eppVndCctrs((string)$values['ACCT_CODE_LOAN']), $was['CCTR_CODE_LOAN'] ?? null);
    eppVndInList($errors, 'BANK_CODE', 'Bank Code', $values['BANK_CODE'], $options['banks'], $was['BANK_CODE'] ?? null);
    eppVndInList($errors, 'PAY_MODE', 'Payment Mode', $values['PAY_MODE'], $options['payModes'], $was['PAY_MODE'] ?? null);
    if ($values['TERM'] !== null && empty($errors['TERM']) && !ctype_digit($values['TERM'])) {
        $errors['TERM'] = "Term must be a whole number of months.";
    }
    foreach (['LOAN_AMT' => 'Loan amount', 'TERM' => 'Term', 'MON_INST' => 'EMI'] as $col => $label) {
        if ($values[$col] !== null && empty($errors[$col]) && (float)$values[$col] <= 0) {
            $errors[$col] = "{$label} must be more than 0.";
        }
    }
    if ($values['ISSUE_DATE'] && $values['START_RECO'] && empty($errors['ISSUE_DATE']) && empty($errors['START_RECO'])
        && $values['START_RECO'] < $values['ISSUE_DATE']) {
        $errors['START_RECO'] = "Recovery can't start before the application date.";
    }
    $loanAmt = (float)($values['LOAN_AMT'] ?? 0);
    $recover = (float)($values['RECOVER_AMT'] ?? 0);
    if (empty($errors['RECOVER_AMT']) && empty($errors['LOAN_AMT']) && $recover > $loanAmt) {
        $errors['RECOVER_AMT'] = "Recover amount can't be more than the loan amount.";
    }
    $doc = eppLoanUploaded();
    eppVndStopOnErrors($errors);

    $values['RECOVER_AMT'] = $values['RECOVER_AMT'] ?? '0';
    $values['BALANCE_AMT'] = number_format($loanAmt - $recover, 2, '.', '');
    $types = ['ISSUE_DATE' => 'date', 'START_RECO' => 'date'];
    foreach (['INTEREST', 'LOAN_AMT', 'TERM', 'MON_INST', 'RECOVER_AMT', 'BALANCE_AMT'] as $n) {
        $types[$n] = 'number';
    }
    $binds = [];
    $sets = eppVndSetList($values, $types, $binds);
    if ($doc) {
        $stored = eppLoanStore($doc);
        $binds[':p_doc'] = $stored;
        $sets['DOC_URL'] = ':p_doc';
    }
    $binds[':p_chg_by'] = mb_substr($empCode, 0, 10);
    $chg = eppLoanChgCol();

    $oldDoc = '';
    if ($loanNo !== '') {
        $oldDoc = $doc ? (string)(multiRec("SELECT DOC_URL FROM " . EPP_LOAN_TABLE . " WHERE TRIM(LOAN_NO) = :p_loan", [':p_loan' => $loanNo])[0]['DOC_URL'] ?? '') : '';
        $binds[':p_loan'] = $loanNo;
        eppTaskExec(
            "UPDATE " . EPP_LOAN_TABLE . " SET " . eppVndAssign($sets) . ", STATUS = 'N', {$chg} = SYSDATE, CHG_BY = :p_chg_by
              WHERE TRIM(LOAN_NO) = :p_loan AND TRIM(STATUS) = 'N'",
            $binds
        );
    } else {
        // The next number, padded to 10 digits (as before).
        $loanNo = (string)(multiRec(
            "SELECT LPAD(NVL(MAX(TO_NUMBER(LOAN_NO)), 0) + 1, 10, '0') AS LOAN_NO FROM " . EPP_LOAN_TABLE
        )[0]['LOAN_NO'] ?? '');
        if ($loanNo === '') {
            throw new RuntimeException("saveLoan: no next loan number");
        }
        $binds[':p_loan'] = $loanNo;
        eppTaskExec(
            "INSERT INTO " . EPP_LOAN_TABLE . " (LOAN_NO, " . implode(', ', array_keys($sets)) . ", STATUS, {$chg}, CHG_BY)
             VALUES (:p_loan, " . implode(', ', $sets) . ", 'N', SYSDATE, :p_chg_by)",
            $binds
        );
    }
    oci_commit($sql___func___con);
    if ($oldDoc !== '') {
        eppLoanDeleteDoc($oldDoc);
    }

    apiResponse(true, $current ? "Updated. Send it for authorization when it's ready." : "Loan {$loanNo} added. Send it for authorization when it's ready.", [
        'loan'  => eppLoanGet($loanNo, $site),
        'loans' => eppLoanList($site),
    ]);
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    if ($stored !== '') {
        eppLoanDeleteDoc($stored);
    }
    error_log("saveLoan: " . $e->getMessage());
    apiResponse(false, "Unable to save the loan. Please try again.", null, 500);
}
