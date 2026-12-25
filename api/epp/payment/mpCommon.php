<?php
/*
 * EPP > Accounts > Payment > Payment Voucher (old misc_payment.php, misc_payment_details.php and
 * misc_payment_sv.php): a payment from one of the site's banks to a party (BCS_MISC_PAYMENT) of
 * its open items (BCS_MISC_PAYMENT_DET): payables (BCS_MISC_PAYABLES) of the party's sundry type,
 * or a customer's credits (BCS_RECEIVABLES).
 *
 *   New payment: number UTILITY_PROC.GET_TRANID(site, year, 'MP'), STATUS N, CONFIRMED N. The
 *   bank's currency and accounts (balance, bank charges, ...) are saved with it, as before.
 *   Details: tick the open items and the amount of each; saving replaces the payment's items.
 *   Net amount = bank charges + (credits - debits) + rounding.
 *   Send for Authorization: raises "misc_pay" for the approver BCS_AUTH_CONTROL names ('M-PAY',
 *   site and bank), STATUS T. Authorizing (and the posting) is done in the old EPP.
 *   An authorized payment's cheque no / remark can be changed (Change Cheque No), and it prints.
 *
 * Changes to the old page:
 *   - an authorized payment can't be changed (the old page still let Save change it); one awaiting
 *     authorization goes back to New when changed, and its task is closed;
 *   - payments made by other pages (Bulk Payment etc., another transaction type) show read-only;
 *   - the date must be within the EPP year; another party clears the items picked;
 *   - an item's amount keeps its sign and can't be more than what is left on it (checked on the
 *     server too); an item already on this payment is still shown when nothing is left on it;
 *   - bank charges need the bank's bank charges account (the old page asked for it, but saved the
 *     bank's own anyway); rounding needs its account;
 *   - the cheque, text file, payment letter and Nepal letter prints stay in the old EPP.
 */

require_once __DIR__ . "/paymentCommon.php";

const EPP_MP_PROC = 'misc_payment.php';
const EPP_MP_TITLE = 'Payment Voucher';
const EPP_MP_TASK = 'misc_pay';
const EPP_MP_TRAN_TYPES = [
    ['value' => 'I', 'label' => 'Intrabank'], ['value' => 'N', 'label' => 'NEFT'], ['value' => 'R', 'label' => 'RTGS'],
    ['value' => 'H', 'label' => 'Cheque'], ['value' => 'D', 'label' => 'Demand Draft'], ['value' => 'C', 'label' => 'Cash'],
];
// Open items by series (REF_SER_ORG), as misc_payment_details.php: a customer's credits, or any other party's payables.
const EPP_MP_SERIES = [
    'C' => ['credit' => ['CRNRCP', 'MDRCRC', 'R-ADV'], 'debit' => []],
    '*' => ['credit' => ['VOUCH', 'P-IBCA', 'CRNPAY', 'M-VOUC', 'P-VOUC', 'MDRCRC', 'R-ADV', 'CRNRCP'], 'debit' => ['DRNPAY', 'P-ADV', 'M-ADV', 'MDRCRD']],
];
// As the old page: payables of the sundry type Others dated before this aren't offered (old ones left open).
const EPP_MP_OTHERS_FROM = '2018-04-01';
const EPP_MP_STATUS = ['N' => 'New', 'T' => 'Awaiting Authorization', 'Y' => 'Authorized', 'X' => 'Cancelled'];

function eppMpAccess(string $empCode, bool $needEdit = false): string
{
    return eppItemAccess($empCode, EPP_MP_PROC, EPP_MP_TITLE, EPP_MP_TASK, $needEdit);
}

function eppMpSeries(string $type): array
{
    return EPP_MP_SERIES[$type === 'C' ? 'C' : '*'];
}

/** "IN" list of fixed series codes (no user input). */
function eppMpIn(array $codes): string
{
    return implode(', ', array_map(fn($s) => "'{$s}'", $codes));
}

/** The site's payments of the year for the picker (old search list): [{value, label}], newest first. */
function eppMpList(array $ctx): array
{
    return array_map(fn($r) => ['value' => $r['TRAN_ID'], 'label' => "{$r['TRAN_ID']} - {$r['DT']} (" . trim((string)$r['PARTY']) . ")"], multiRec(
        "SELECT TRIM(M.TRAN_ID) AS TRAN_ID, TO_CHAR(M.TRAN_DATE, 'DD-MM-YYYY') AS DT, " . eppVchPartySql('M') . " AS PARTY
           FROM BCS_MISC_PAYMENT M
           " . eppVchPartyJoins('M') . "
          WHERE M.SITE_CODE = :p_site AND M.TRAN_DATE BETWEEN TO_DATE(:p_from, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD')
            AND NVL(M.STATUS, 'N') <> 'X' AND M.SUNDRY_CODE IS NOT NULL
          ORDER BY M.TRAN_ID DESC",
        [':p_site' => $ctx['site'], ':p_from' => $ctx['yearStart'], ':p_to' => $ctx['yearEnd']]
    ) ?: []);
}

/** A payment of the site (raw columns, any year), or null. STATE: Y authorized, else NVL(STATUS, 'N'). */
function eppMpRow(string $tranId, string $site): ?array
{
    if ($tranId === '') {
        return null;
    }
    return multiRec(
        "SELECT TRIM(M.TRAN_ID) AS TRAN_ID, TO_CHAR(M.TRAN_DATE, 'YYYY-MM-DD') AS TRAN_DATE, TRIM(M.TRAN_TYPE) AS TRAN_TYPE,
                TRIM(M.SUNDRY_TYPE) AS TYPE, TRIM(M.SUNDRY_CODE) AS CODE, " . eppVchPartySql('M') . " AS PARTY,
                M.SUNDRY_BANK, M.SUNDRY_BRANCH, M.SUNDRY_IFSC, M.SUNDRY_ACNO, TRIM(M.PAY_MODE) AS PAY_MODE, M.CHQ_NAME, M.REF_NO,
                TRIM(M.BANK_CODE) AS BANK, B.BANK_NAME, TRIM(M.ACCT_CODE_BC) AS BC, TRIM(M.CCTR_CODE_BC) AS BCC, TRIM(M.ANAL_CODE) AS ANAL,
                TRIM(M.ACCT_CODE_RND) AS RND_ACCT, M.REMARKS,
                " . eppObAmtSql('M.BANK_CHARGES') . " AS BANK_CHARGES, " . eppObAmtSql('M.RND_AMT') . " AS RND_AMT,
                " . eppObAmtSql('M.NET_AMT') . " AS NET,
                CASE WHEN M.CONFIRMED = 'Y' THEN 'Y' ELSE NVL(TRIM(M.STATUS), 'N') END AS STATE, TO_CHAR(M.CONF_DATE, 'DD-MM-YYYY') AS CONF_DATE
           FROM BCS_MISC_PAYMENT M
           LEFT JOIN BCS_BANK B ON TRIM(B.BANK_CODE) = TRIM(M.BANK_CODE)
           " . eppVchPartyJoins('M') . "
          WHERE M.TRAN_ID = :p_id AND M.SITE_CODE = :p_site",
        [':p_id' => $tranId, ':p_site' => $site]
    )[0] ?? null;
}

/** Whether a payment may still be changed here: New / awaiting authorization, this page's, dated in the EPP year. */
function eppMpEditable(array $mp, array $ctx): bool
{
    return in_array($mp['STATE'], ['N', 'T'], true) && eppTsIn((string)$mp['TRAN_TYPE'], EPP_MP_TRAN_TYPES)
        && $mp['TRAN_DATE'] >= $ctx['yearStart'] && $mp['TRAN_DATE'] <= $ctx['yearEnd'];
}

function eppMpStatusText(string $state): string
{
    return EPP_MP_STATUS[$state] ?? "Status {$state}";
}

/** Stops unless the payment may be changed (404 / 409 with the reason). */
function eppMpMustEdit(?array $mp, array $ctx): array
{
    if (!$mp) {
        apiResponse(false, "This payment isn't there any more. Please reload the page.", null, 404);
    }
    if (!in_array($mp['STATE'], ['N', 'T'], true)) {
        apiResponse(false, "Payment {$mp['TRAN_ID']} is " . strtolower(eppMpStatusText($mp['STATE'])) . " and can't be changed.", null, 409);
    }
    if (!eppTsIn((string)$mp['TRAN_TYPE'], EPP_MP_TRAN_TYPES)) {
        apiResponse(false, "Payment {$mp['TRAN_ID']} was made by another page and can't be changed here.", null, 409);
    }
    if (!eppMpEditable($mp, $ctx)) {
        apiResponse(false, "Payment {$mp['TRAN_ID']} is dated in another year. Please choose that year to change it.", null, 409);
    }
    return $mp;
}

/**
 * After a change: sets the net amount (bank charges + credits - debits + rounding) and takes the
 * payment back to New, only while it is New or awaiting authorization (else rolls back, 409).
 * A payment that was awaiting authorization has its task closed. Doesn't commit.
 */
function eppMpChanged(array $mp, string $empCode): void
{
    $b = [':p_id' => $mp['TRAN_ID']];
    $done = eppTaskExec(
        "UPDATE BCS_MISC_PAYMENT P
            SET NET_AMT = NVL(P.BANK_CHARGES, 0) + NVL(P.RND_AMT, 0)
                          + NVL((SELECT SUM(DECODE(D.DRCR_FLAG, 'D', -D.PAY_AMT, D.PAY_AMT)) FROM BCS_MISC_PAYMENT_DET D WHERE D.TRAN_ID = P.TRAN_ID), 0),
                NET_AMT_BC = NVL(P.BANK_CHARGES, 0) + NVL(P.RND_AMT, 0)
                          + NVL((SELECT SUM(DECODE(D.DRCR_FLAG, 'D', -D.PAY_AMT, D.PAY_AMT)) FROM BCS_MISC_PAYMENT_DET D WHERE D.TRAN_ID = P.TRAN_ID), 0),
                STATUS = 'N', CONFIRMED = 'N'
          WHERE P.TRAN_ID = :p_id AND NVL(P.CONFIRMED, 'N') <> 'Y' AND NVL(P.STATUS, 'N') IN ('N', 'T')",
        $b
    );
    if ($done !== 1) {
        eppTsRollback();
        apiResponse(false, "Payment {$mp['TRAN_ID']} was just authorized or changed by someone else. Please reload the page.", null, 409);
    }
    if ($mp['STATE'] === 'T') {
        eppTaskWithdraw(EPP_MP_TASK, $mp['TRAN_ID'], 'Payment changed after it was sent', $empCode);
    }
}

/** The payment's items as the page shows them: [{id, ser, refNo, refDate, billNo, billDate, tot, acct, acctName, party, credit, debit}]. */
function eppMpLines(array $mp): array
{
    $isC = $mp['TYPE'] === 'C';
    $src = $isC
        ? "SELECT TRAN_ID, REF_NO, REF_DATE, REF_NO AS BILL_NO, REF_DATE AS BILL_DATE, TOT_AMT, ACCT_CODE, 'C' AS SUNDRY_TYPE, CUST_CODE AS SUNDRY_CODE
             FROM BCS_RECEIVABLES"
        : "SELECT TRAN_ID, REF_NO, REF_DATE, BILL_NO, BILL_DATE, TOT_AMT, ACCT_CODE, SUNDRY_TYPE, SUNDRY_CODE FROM BCS_MISC_PAYABLES";
    return array_map(fn($r) => [
        'id' => $r['ID'], 'ser' => (string)$r['SER'], 'vouchNo' => $r['VOUCH_NO'], 'refNo' => trim((string)$r['REF_NO']),
        'refDate' => (string)$r['REF_DT'], 'billNo' => trim((string)$r['BILL_NO']), 'billDate' => (string)$r['BILL_DT'],
        'tot' => $r['TOT'], 'acct' => (string)$r['ACCT'], 'acctName' => trim((string)$r['ACCT_NAME']),
        'party' => $mp['TYPE'] === 'O' ? trim((string)$r['PARTY']) : '',
        'credit' => $r['FLAG'] === 'D' ? '0.00' : $r['AMT'], 'debit' => $r['FLAG'] === 'D' ? $r['AMT'] : '0.00',
    ], multiRec(
        "SELECT TO_CHAR(D.ID) AS ID, TRIM(D.TRAN_SER) AS SER, TRIM(D.VOUCH_NO) AS VOUCH_NO, NVL(TRIM(D.DRCR_FLAG), 'C') AS FLAG,
                X.REF_NO, TO_CHAR(X.REF_DATE, 'DD-MM-YYYY') AS REF_DT, X.BILL_NO, TO_CHAR(X.BILL_DATE, 'DD-MM-YYYY') AS BILL_DT,
                " . eppObAmtSql('X.TOT_AMT') . " AS TOT, TRIM(NVL(X.ACCT_CODE, D.ACCT_CODE_AP)) AS ACCT, A.DESCR AS ACCT_NAME,
                " . eppObAmtSql('D.PAY_AMT') . " AS AMT, " . eppVchPartySql('X') . " AS PARTY
           FROM BCS_MISC_PAYMENT_DET D
           LEFT JOIN ({$src}) X ON X.TRAN_ID = D.VOUCH_NO
           LEFT JOIN BCS_ACCOUNTS A ON A.ACCT_CODE = NVL(X.ACCT_CODE, D.ACCT_CODE_AP)
           " . eppVchPartyJoins('X') . "
          WHERE D.TRAN_ID = :p_id
          ORDER BY D.DRCR_FLAG, D.ID",
        [':p_id' => $mp['TRAN_ID']]
    ) ?: []);
}

/**
 * The party's items the payment can pay (the old details popup): open items of its series at
 * the site (payables: dated up to the payment date) and those already on this payment; not
 * those on another payment not yet authorized. [{id, ser, bill, refNo, date, tot, adjusted,
 * left, amount ("" when not on it), debit}].
 *
 * Indexes used: BCS_MISC_PAYABLES (SITE_CODE, SUNDRY_TYPE, SUNDRY_CODE), BCS_RECEIVABLES
 * (SITE_CODE, CUST_CODE), BCS_MISC_PAYMENT_DET (TRAN_SER, VOUCH_NO) and (TRAN_ID).
 */
function eppMpOpenItems(array $mp, array $ctx): array
{
    $s = eppMpSeries($mp['TYPE']);
    $all = eppMpIn(array_merge($s['credit'], $s['debit']));
    $debits = $s['debit'] ? eppMpIn($s['debit']) : "'-'";
    $b = [':p_site' => $ctx['site'], ':p_code' => $mp['CODE'], ':p_tran' => $mp['TRAN_ID']];
    $mine = "SELECT VOUCH_NO, TRAN_SER, SUM(PAY_AMT) AS AMT FROM BCS_MISC_PAYMENT_DET WHERE TRAN_ID = :p_tran GROUP BY VOUCH_NO, TRAN_SER";
    $held = "NOT EXISTS (SELECT 1 FROM BCS_MISC_PAYMENT_DET H JOIN BCS_MISC_PAYMENT R ON R.TRAN_ID = H.TRAN_ID
                          WHERE H.TRAN_SER = X.REF_SER_ORG AND H.VOUCH_NO = X.TRAN_ID AND R.TRAN_ID <> :p_tran AND R.CONFIRMED <> 'Y')";
    if ($mp['TYPE'] === 'C') {
        $sql = "SELECT X.TRAN_ID, X.REF_SER_ORG, X.REF_NO AS BILL, X.REF_NO, X.REF_DATE AS BILL_DATE, X.TOT_AMT, X.ADJ_AMT, M.AMT
                  FROM BCS_RECEIVABLES X
                  LEFT JOIN ({$mine}) M ON M.VOUCH_NO = X.TRAN_ID AND M.TRAN_SER = X.REF_SER_ORG
                 WHERE X.SITE_CODE = :p_site AND X.CUST_CODE = :p_code AND X.REF_SER_ORG IN ({$all})
                   AND (ABS(X.TOT_AMT - NVL(X.ADJ_AMT, 0)) > 0 OR M.VOUCH_NO IS NOT NULL) AND {$held}";
    } else {
        $b += [':p_type' => $mp['TYPE'], ':p_date' => $mp['TRAN_DATE']];
        $others = $mp['TYPE'] === 'O' ? " AND X.TRAN_DATE >= DATE '" . EPP_MP_OTHERS_FROM . "'" : '';
        $sql = "SELECT X.TRAN_ID, X.REF_SER_ORG, NVL(X.BILL_NO, X.REF_NO) AS BILL, X.REF_NO, NVL(X.BILL_DATE, X.REF_DATE) AS BILL_DATE,
                       X.TOT_AMT, X.ADJ_AMT, M.AMT
                  FROM BCS_MISC_PAYABLES X
                  LEFT JOIN ({$mine}) M ON M.VOUCH_NO = X.TRAN_ID AND M.TRAN_SER = X.REF_SER_ORG
                 WHERE X.SITE_CODE = :p_site AND X.SUNDRY_TYPE = :p_type
                   AND (X.SUNDRY_CODE = :p_code OR (:p_code = 'OTHER' AND X.SUNDRY_CODE IS NULL)) AND X.REF_SER_ORG IN ({$all})
                   AND ((ABS(X.TOT_AMT - NVL(X.ADJ_AMT, 0)) > 0 AND X.TRAN_DATE <= TO_DATE(:p_date, 'YYYY-MM-DD'){$others})
                        OR M.VOUCH_NO IS NOT NULL)
                   AND {$held}";
    }
    $rows = multiRec(
        "SELECT TRIM(Y.TRAN_ID) AS ID, TRIM(Y.REF_SER_ORG) AS SER, TRIM(Y.BILL) AS BILL, TRIM(Y.REF_NO) AS REF_NO,
                TO_CHAR(Y.BILL_DATE, 'DD-MM-YYYY') AS DT,
                " . eppObAmtSql('Y.TOT_AMT') . " AS TOT, " . eppObAmtSql('Y.ADJ_AMT') . " AS ADJ,
                CASE WHEN Y.AMT IS NULL THEN NULL ELSE " . eppObAmtSql('Y.AMT') . " END AS MINE,
                CASE WHEN Y.REF_SER_ORG IN ({$debits}) THEN 1 ELSE 0 END AS DEBIT
           FROM ({$sql}) Y
          ORDER BY DEBIT, Y.REF_SER_ORG, Y.TRAN_ID",
        $b
    ) ?: [];
    return array_map(fn($r) => [
        'id' => $r['ID'], 'ser' => (string)$r['SER'], 'bill' => (string)$r['BILL'], 'refNo' => (string)$r['REF_NO'], 'date' => (string)$r['DT'],
        'tot' => $r['TOT'], 'adjusted' => $r['ADJ'], 'left' => substr(eppObSub($r['TOT'], $r['ADJ']), 0, -1),
        'amount' => $r['MINE'] === null || $r['MINE'] === '' ? '' : (string)$r['MINE'], 'debit' => (string)$r['DEBIT'] === '1',
    ], $rows);
}

/** A payment as the page shows it; null when it isn't the site's. */
function eppMpView(string $tranId, array $ctx, string $access): ?array
{
    $mp = eppMpRow($tranId, $ctx['site']);
    if (!$mp) {
        return null;
    }
    $lines = eppMpLines($mp);
    $cr = '0.000';
    $dr = '0.000';
    foreach ($lines as $l) {
        $cr = eppObSub($cr, '-' . $l['credit']);
        $dr = eppObSub($dr, '-' . $l['debit']);
    }
    $editable = $access === 'edit' && eppMpEditable($mp, $ctx);
    $bank = eppPayBank((string)$mp['BANK']);
    $t = fn($k) => trim((string)($mp[$k] ?? ''));
    return [
        'id' => $mp['TRAN_ID'], 'date' => $mp['TRAN_DATE'], 'tranType' => (string)$mp['TRAN_TYPE'], 'type' => $mp['TYPE'], 'code' => $mp['CODE'],
        'party' => trim((string)$mp['PARTY']), 'sundryBank' => $t('SUNDRY_BANK'), 'sundryBranch' => $t('SUNDRY_BRANCH'),
        'sundryIfsc' => $t('SUNDRY_IFSC'), 'sundryAcno' => $t('SUNDRY_ACNO'), 'payMode' => (string)$mp['PAY_MODE'], 'chqName' => $t('CHQ_NAME'),
        'refNo' => $t('REF_NO'), 'bank' => (string)$mp['BANK'], 'bankName' => $t('BANK_NAME'), 'anal' => (string)$mp['ANAL'],
        'bankCharges' => $mp['BANK_CHARGES'], 'rndAcct' => (string)$mp['RND_ACCT'], 'rndAmt' => $mp['RND_AMT'], 'remarks' => $t('REMARKS'),
        'bcAcct' => (string)$mp['BC'], 'bcCctr' => (string)$mp['BCC'], 'bankBc' => $bank ? $bank['bcName'] : '', 'bankBcCctr' => $bank ? $bank['bcCctrName'] : '',
        'net' => $mp['NET'], 'credit' => substr($cr, 0, -1), 'debit' => substr($dr, 0, -1),
        'status' => $mp['STATE'], 'statusText' => eppMpStatusText($mp['STATE']), 'confirmed' => $mp['STATE'] === 'Y',
        'confDate' => (string)$mp['CONF_DATE'], 'otherPage' => !eppTsIn((string)$mp['TRAN_TYPE'], EPP_MP_TRAN_TYPES),
        'editable' => $editable, 'canSend' => $editable && $mp['STATE'] === 'N' && $lines && (float)$mp['NET'] > 0,
        'canChangeRef' => $access === 'edit' && $mp['STATE'] === 'Y' && in_array($mp['PAY_MODE'], ['E', 'Q'], true),
        'lines' => $lines,
    ];
}

/** The page's data: {context, access, payments, sundryTypes, payModes, banks, tranTypes, analyses, rndAccounts, rndDefault[, payment, parties]}. */
function eppMpPage(array $ctx, string $access, string $tranId = ''): array
{
    $view = $tranId !== '' ? eppMpView($tranId, $ctx, $access) : null;
    $rndDefault = trim((string)(multiRec("SELECT VALUE AS V FROM BCS_SYS_PARAMS WHERE KEY = 'acct_rnd' AND STATUS = 'A'")[0]['V'] ?? ''));
    $out = [
        'context' => eppVchContextOut($ctx), 'access' => $access, 'payments' => eppMpList($ctx), 'sundryTypes' => eppObSundryTypes(),
        'payModes' => eppPayModes(array_filter([$view['payMode'] ?? ''])), 'banks' => eppPayBanks($ctx, array_filter([$view['bank'] ?? ''])),
        'tranTypes' => EPP_MP_TRAN_TYPES,
        'analyses' => eppTsActiveOrKept("SELECT TRIM(ANAL_CODE) AS V, DESCR AS D, STATUS FROM BCS_ANALYSIS", "STATUS = 'A'", "TRIM(ANAL_CODE)",
            array_filter([$view['anal'] ?? ''])),
        'rndAccounts' => eppTsAccounts(array_filter([$view['rndAcct'] ?? '', $rndDefault])), 'rndDefault' => $rndDefault,
    ];
    if ($tranId !== '') {
        $out['payment'] = $view;
        if ($view) {
            $parties = eppObParties($ctx['site'], $view['type']);
            if ($view['code'] !== '' && !eppTsIn($view['code'], $parties)) {
                $parties[] = ['value' => $view['code'], 'label' => $view['party'] ?: $view['code']];
            }
            $out['parties'] = $parties;
        }
    }
    return $out;
}

/** The party's last 5 payments before this one (old Payment History): [{id, date, net}]. Uses the key (TRAN_ID) only. */
function eppMpHistory(array $mp): array
{
    return array_map(fn($r) => ['id' => $r['ID'], 'date' => $r['DT'], 'net' => $r['NET']], multiRec(
        "SELECT * FROM (
            SELECT TRIM(TRAN_ID) AS ID, TO_CHAR(TRAN_DATE, 'DD-MM-YYYY') AS DT, " . eppObAmtSql('NET_AMT') . " AS NET
              FROM BCS_MISC_PAYMENT
             WHERE SUNDRY_CODE = :p_code AND SUNDRY_TYPE = :p_type AND TRAN_ID < :p_id AND NVL(STATUS, 'N') <> 'X'
             ORDER BY TRAN_ID DESC)
          WHERE ROWNUM <= 5",
        [':p_code' => $mp['CODE'], ':p_type' => $mp['TYPE'], ':p_id' => $mp['TRAN_ID']]
    ) ?: []);
}
