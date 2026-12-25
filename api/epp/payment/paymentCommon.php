<?php
/*
 * EPP > Accounts > Payment: helpers shared by Payment Voucher (mpCommon.php, old misc_payment.php)
 * and Direct Payment (dpCommon.php, old payment_exp.php). Debit / Credit Note Pay (dnCommon.php)
 * only uses the voucher helpers.
 *
 * Both payments are paid from one of the site's banks to a party (sundry type + code), with the
 * party's own bank details and cheque name filled in when it is picked (old ajaxdata.php
 * getTypeSundryCodeBank / getSundryChequeName). Send for Authorization raises the task for the
 * approver BCS_AUTH_CONTROL names for the site, the bank and the net amount (not the maker), as
 * the old pages; authorizing and the posting stay in the old EPP (EPP_TASK_OLD_EPP_ONLY).
 */

require_once __DIR__ . "/../voucher/voucherCommon.php";

/** Payment modes (BCS_PAYMENT_MODE), with $keep: [{value, label}]. */
function eppPayModes(array $keep = []): array
{
    $rows = multiRec("SELECT TRIM(PAYMOD_CODE) AS V, PAYMOD_DESC AS D FROM BCS_PAYMENT_MODE ORDER BY PAYMOD_DESC") ?: [];
    $out = array_map(fn($r) => ['value' => $r['V'], 'label' => trim((string)$r['D']) ?: $r['V']], $rows);
    foreach ($keep as $k) {
        if ($k !== '' && !eppTsIn($k, $out)) {
            $out[] = ['value' => $k, 'label' => $k, 'kept' => true];
        }
    }
    return $out;
}

/** The site's active banks (BCS_BANK_SITES), with $keep: [{value, label}]. */
function eppPayBanks(array $ctx, array $keep = []): array
{
    $site = str_replace("'", "''", $ctx['site']);
    return eppTsActiveOrKept(
        "SELECT TRIM(B.BANK_CODE) AS V, B.BANK_NAME AS D, B.STATUS FROM BCS_BANK B",
        "B.STATUS = 'A' AND EXISTS (SELECT 1 FROM BCS_BANK_SITES S WHERE TRIM(S.BANK_CODE) = TRIM(B.BANK_CODE) AND S.SITE_CODE = '{$site}')",
        "TRIM(B.BANK_CODE)",
        $keep
    );
}

/**
 * A bank's accounts (BCS_BANK): {curr, bal, balCctr, bc, bcCctr, cf, cfCctr, bcName, bcCctrName, balName, balCctrName};
 * null when it isn't there. The payment is paid from its balance account; bank charges go to its
 * bank charges account (as the old save, whatever the page showed).
 */
function eppPayBank(string $bank): ?array
{
    if ($bank === '') {
        return null;
    }
    $r = multiRec(
        "SELECT TRIM(B.CURR_CODE) AS CURR, TRIM(B.ACCT_CODE_BAL) AS BAL, TRIM(B.CCTR_CODE_BAL) AS BALC, TRIM(B.ACCT_CODE_BC) AS BC,
                TRIM(B.CCTR_CODE_BC) AS BCC, TRIM(B.ACCT_CODE_CF) AS CF, TRIM(B.CCTR_CODE_CF) AS CFC, A.DESCR AS BCN, C.DESCR AS BCCN,
                A2.DESCR AS BALN, C2.DESCR AS BALCN
           FROM BCS_BANK B
           LEFT JOIN BCS_ACCOUNTS A ON A.ACCT_CODE = B.ACCT_CODE_BC
           LEFT JOIN BCS_COSTCTR C ON C.CCTR_CODE = B.CCTR_CODE_BC
           LEFT JOIN BCS_ACCOUNTS A2 ON A2.ACCT_CODE = B.ACCT_CODE_BAL
           LEFT JOIN BCS_COSTCTR C2 ON C2.CCTR_CODE = B.CCTR_CODE_BAL
          WHERE TRIM(B.BANK_CODE) = :p_bank",
        [':p_bank' => $bank]
    )[0] ?? null;
    if (!$r) {
        return null;
    }
    $n = fn($c, $d) => $c === '' ? '' : $c . (trim((string)$d) !== '' ? ' - ' . trim((string)$d) : '');
    return [
        'curr' => (string)$r['CURR'], 'bal' => (string)$r['BAL'], 'balCctr' => (string)$r['BALC'], 'bc' => (string)$r['BC'],
        'bcCctr' => (string)$r['BCC'], 'cf' => (string)$r['CF'], 'cfCctr' => (string)$r['CFC'],
        'bcName' => $n((string)$r['BC'], $r['BCN']), 'bcCctrName' => $n((string)$r['BCC'], $r['BCCN']),
        'balName' => $n((string)$r['BAL'], $r['BALN']), 'balCctrName' => $n((string)$r['BALC'], $r['BALCN']),
    ];
}

/**
 * What picking a party fills in: its bank details and cheque name (old getTypeSundryCodeBank /
 * getSundryChequeName), and for Direct Payment the paid-till-date and MSME no (old getPayAmt /
 * getMSME): {bank, branch, ifsc, acNo, chqName, paidTillDate, msme}.
 */
function eppPayPartyInfo(string $type, string $code, array $ctx): array
{
    $sql = [
        'S' => "SELECT BANK_NAME AS BN, AC_BRANCH_NAME AS BR, AC_IFSC_NO AS IFSC, AC_NO AS ACNO, CHQ_NAME AS CHQ, MSME_REGNO AS MSME
                  FROM BCS_SUPPLIER WHERE TRIM(SUPP_CODE) = :p_code",
        'E' => "SELECT BANK_NAME AS BN, AC_BRANCH_NAME AS BR, AC_IFSC_NO AS IFSC, BANK_ACCT AS ACNO, SHORT_NAME AS CHQ, NULL AS MSME
                  FROM BCS_EMPLOYEE WHERE TRIM(EMP_CODE) = :p_code",
        'T' => "SELECT BANK_NAME AS BN, AC_BRANCH_NAME AS BR, AC_IFSC_NO AS IFSC, AC_NO AS ACNO, CHQ_NAME AS CHQ, NULL AS MSME
                  FROM BCS_TRANSPORTER WHERE TRIM(TRAN_CODE) = :p_code",
        'B' => "SELECT BANK_NAME AS BN, BRANCH_NAME AS BR, NULL AS IFSC, AC_NO AS ACNO, NULL AS CHQ, NULL AS MSME
                  FROM BCS_BANK WHERE TRIM(BANK_CODE) = :p_code",
        'X' => "SELECT NULL AS BN, NULL AS BR, AC_IFSC_NO AS IFSC, AC_NO AS ACNO, CHQ_NAME AS CHQ, NULL AS MSME
                  FROM BCS_TAX_AUTHORITY WHERE TRIM(TAUTH_CODE) = :p_code",
        'C' => "SELECT BANK_NAME AS BN, AC_BRANCH_NAME AS BR, AC_IFSC_NO AS IFSC, AC_NO AS ACNO, CHQ_NAME AS CHQ, NULL AS MSME
                  FROM BCS_CUSTOMER WHERE TRIM(CUST_CODE) = :p_code",
        'P' => "SELECT BANK_NAME AS BN, BRANCH_NAME AS BR, IFSC_NO AS IFSC, AC_NO AS ACNO, CHQ_NAME AS CHQ, NULL AS MSME
                  FROM BCS_SALES_PERS WHERE TRIM(SALES_PERS) = :p_code",
    ][$type] ?? null; // loan parties and others: nothing (the old lookup had none / failed for them)
    $r = $sql && $code !== '' ? (multiRec($sql, [':p_code' => $code])[0] ?? []) : [];
    $paid = multiRec(
        "SELECT " . eppObAmtSql('SUM(DR_AMT)') . " AS P FROM BCS_SUNDRY_BALANCE
          WHERE SUNDRY_CODE = :p_code AND SUNDRY_TYPE = :p_type AND ACCT_PRD = :p_year AND SITE_CODE = :p_site
            AND PRD_CODE NOT IN ('000000', 'zzzzzz')",
        [':p_code' => $code, ':p_type' => $type, ':p_year' => $ctx['year'], ':p_site' => $ctx['site']]
    )[0]['P'] ?? '0.00';
    $t = fn($k) => trim((string)($r[$k] ?? ''));
    return [
        'bank' => $t('BN'), 'branch' => $t('BR'), 'ifsc' => $t('IFSC'), 'acNo' => $t('ACNO'), 'chqName' => $t('CHQ'),
        'paidTillDate' => $paid, 'msme' => $t('MSME'),
    ];
}

/** The party picked on a payment, checked: [$type, $code]; field errors in $errors. $old: the saved [type, code]. */
function eppPayParty(array &$errors, array $in, array $ctx, ?array $old = null): array
{
    $type = strtoupper(trim((string)($in['type'] ?? '')));
    $code = eppItemText($in['code'] ?? '');
    $same = $old && $old[0] === $type && $old[1] === $code;
    if (!eppTsIn($type, eppObSundryTypes()) && !$same) {
        $errors['type'] = "Please select the sundry type.";
    } elseif ($code === '') {
        $errors['code'] = "Please select the sundry name.";
    } elseif (!$same && !eppTsIn($code, eppObParties($ctx['site'], $type))) {
        $errors['code'] = "Please select a party of this sundry type at {$ctx['site']}.";
    }
    return [$type, $code];
}

/** The party's bank details typed on the page: {bank, branch, ifsc, acNo} (sizes as the table's). */
function eppPayPartyBank(array &$errors, array $in, int $acNoMax): array
{
    return [
        'bank' => eppTsText($errors, 'sundryBank', $in['sundryBank'] ?? '', 'bank name', 100, false, false),
        'branch' => eppTsText($errors, 'sundryBranch', $in['sundryBranch'] ?? '', 'branch name', 100, false, false),
        'ifsc' => eppTsText($errors, 'sundryIfsc', $in['sundryIfsc'] ?? '', 'IFSC code', 15, false),
        'acNo' => eppTsText($errors, 'sundryAcno', $in['sundryAcno'] ?? '', 'a/c no', $acNoMax, false),
    ];
}

/**
 * The approver of a payment (old sendAuth): the first by sequence of the active rule of the
 * series ('M-PAY' / 'E-PAY') for the site and bank whose amount range holds the net amount, not
 * the maker, or whom they hand over to (BCS_AUTH_EMP_TRANSFER). '' when none (the task is then
 * for anyone who may authorize it).
 */
function eppPayApprover(string $ser, string $site, string $bank, string $net, string $empCode): string
{
    $row = multiRec(
        "SELECT EMPCODE FROM (
            SELECT NVL((SELECT MAX(T.EMP_CODE_TO) FROM BCS_AUTH_EMP_TRANSFER T
                         WHERE T.TRAN_SER = C.TRAN_SER AND T.EMP_CODE_FROM = E.EMP_CODE
                           AND TRUNC(SYSDATE) BETWEEN TRUNC(T.EFFEC_FROM) AND TRUNC(T.EFFEC_TO)), E.EMP_CODE) AS EMPCODE
              FROM BCS_AUTH_CONTROL C JOIN BCS_AUTH_EMP E ON C.ID = E.AUTH_ID
             WHERE " . eppObN(':p_net') . " BETWEEN C.MIN_AMT AND C.MAX_AMT AND C.SITE_CODE = :p_site AND C.BANK_CODE = :p_bank
               AND C.TRAN_SER = :p_ser AND C.STATUS = 'A' AND E.STATUS = 'A' AND E.EMP_CODE <> :p_me
             ORDER BY E.AUTH_SEQ)
          WHERE ROWNUM = 1",
        [':p_net' => $net, ':p_site' => $site, ':p_bank' => $bank, ':p_ser' => $ser, ':p_me' => $empCode]
    )[0] ?? null;
    return trim((string)($row['EMPCODE'] ?? ''));
}

/** The party's name for a task or a print (no code; employees by name). */
function eppPayPartyName(string $type, string $code, string $party): string
{
    if ($type === 'O') {
        return 'Other';
    }
    return trim((string)preg_replace('/^' . preg_quote($code, '/') . ' - /', '', trim($party)));
}

/**
 * Change Cheque No of an authorized payment (old saveRefNo): {refNo, remarks}, checked.
 * The new reference no is required; the remark replaces the old one.
 */
function eppPayRefInput(array $in): array
{
    $errors = [];
    $refNo = eppTsText($errors, 'refNo', $in['refNo'] ?? '', 'new reference no', 20);
    $remarks = eppTsText($errors, 'remarks', $in['remarks'] ?? '', 'new remark', 60, false);
    eppTsErrors($errors);
    return ['refNo' => $refNo, 'remarks' => $remarks];
}
