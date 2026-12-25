<?php
/*
 * EPP > Accounts > Payment > Direct Payment (old payment_exp.php / payment_exp_sv.php): a payment
 * from one of the site's banks straight to expense lines (BCS_PAYMENT_EXP, TRAN_TYPE 'DP', lines
 * BCS_PAYMENT_EXP_DET), mostly to "Others" (code OTHER). Each line has an expense account (sundry
 * type Others), cost centre, optional analysis and tax environment (tax by UTILITY_PROC.GET_TAX
 * 'E-PAY', kept in BCS_TAX_TRAN per line). The document is kept in BCS_TRAN_DOC ('E-PAY').
 *
 *   New payment: number UTILITY_PROC.GET_TRANID(site, year, 'D' || payment mode), CONFIRMED N;
 *   the payment's amount, tax and net are the sums of its lines.
 *   Send for Authorization: raises "direct_pay" for the approver BCS_AUTH_CONTROL names ('E-PAY',
 *   site and bank), CONFIRMED T. Authorizing (and the posting) is done in the old EPP.
 *   An authorized payment's cheque no / remark can be changed (Change Cheque No), and it prints.
 *
 * Changes to the old page:
 *   - an authorized payment can't be changed (the old page still let Save change it); one awaiting
 *     authorization goes back to New when changed, and its task is closed;
 *   - payments of other kinds (loans etc., another TRAN_TYPE) show read-only; the fields this page
 *     doesn't show are kept (the old Save emptied them);
 *   - the date must be within the EPP year; a line can be changed as well as removed; its tax is
 *     worked out on the server when it is saved (the old page saved the tax the browser showed);
 *   - Send for Authorization needs a net amount above zero;
 *   - the Expense Voucher link isn't asked (never used) and is kept as it is; account custom fields
 *     (BCS_ACCOUNTS_UDF) aren't asked: no account has any;
 *   - documents are kept on this server (uploads/epp/direct_payment); old EPP documents open only
 *     when EPP_OLD_ROOT is set. Employees are shown by name only;
 *   - the cheque print stays in the old EPP.
 */

require_once __DIR__ . "/paymentCommon.php";

const EPP_DP_PROC = 'payment_exp.php';
const EPP_DP_TITLE = 'Direct Payment';
const EPP_DP_TASK = 'direct_pay';
const EPP_DP_SER = 'E-PAY';
const EPP_DP_STATUS = ['N' => 'New', 'T' => 'Awaiting Authorization', 'Y' => 'Authorized'];

function eppDpAccess(string $empCode, bool $needEdit = false): string
{
    return eppItemAccess($empCode, EPP_DP_PROC, EPP_DP_TITLE, EPP_DP_TASK, $needEdit);
}

/** The site's direct payments of the year for the picker (old search list): [{value, label}], newest first. */
function eppDpList(array $ctx): array
{
    return array_map(fn($r) => ['value' => $r['TRAN_ID'], 'label' => "{$r['TRAN_ID']} - {$r['DT']} (" . trim((string)$r['PARTY']) . ")"], multiRec(
        "SELECT TRIM(M.TRAN_ID) AS TRAN_ID, TO_CHAR(M.TRAN_DATE, 'DD-MM-YYYY') AS DT,
                CASE WHEN M.SUNDRY_TYPE = 'O' THEN TRIM(M.SUNDRY_CODE || ' ' || M.CHQ_NAME) ELSE " . eppVchPartySql('M') . " END AS PARTY
           FROM BCS_PAYMENT_EXP M
           " . eppVchPartyJoins('M') . "
          WHERE M.SITE_CODE = :p_site AND M.TRAN_DATE BETWEEN TO_DATE(:p_from, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD')
          ORDER BY M.TRAN_ID DESC",
        [':p_site' => $ctx['site'], ':p_from' => $ctx['yearStart'], ':p_to' => $ctx['yearEnd']]
    ) ?: []);
}

/** A direct payment of the site (raw columns, any year), or null. STATE: NVL(CONFIRMED, 'N'). */
function eppDpRow(string $tranId, string $site): ?array
{
    if ($tranId === '') {
        return null;
    }
    return multiRec(
        "SELECT TRIM(M.TRAN_ID) AS TRAN_ID, TO_CHAR(M.TRAN_DATE, 'YYYY-MM-DD') AS TRAN_DATE, TRIM(M.TRAN_TYPE) AS TRAN_TYPE,
                TRIM(M.SUNDRY_TYPE) AS TYPE, TRIM(M.SUNDRY_CODE) AS CODE, " . eppVchPartySql('M') . " AS PARTY,
                M.SUNDRY_BANK, M.SUNDRY_BRANCH, M.SUNDRY_IFSC, M.SUNDRY_ACNO, TRIM(M.PAY_MODE) AS PAY_MODE, M.CHQ_NAME, M.REF_NO,
                TO_CHAR(M.REF_DATE, 'YYYY-MM-DD') AS REF_DATE, TRIM(M.BANK_CODE) AS BANK, B.BANK_NAME, TRIM(M.ANAL_CODE) AS ANAL, M.REMARKS,
                TRIM(M.BILL_SUBMT_BY) AS SUBMT_BY, TO_CHAR(M.BILL_SUBMT_DATE, 'YYYY-MM-DD') AS SUBMT_DATE,
                " . eppObAmtSql('M.AMOUNT') . " AS AMT, " . eppObAmtSql('M.TAX_AMT') . " AS TAX, " . eppObAmtSql('M.NET_AMT') . " AS NET,
                NVL(TRIM(M.CONFIRMED), 'N') AS STATE, TO_CHAR(M.CONF_DATE, 'DD-MM-YYYY') AS CONF_DATE
           FROM BCS_PAYMENT_EXP M
           LEFT JOIN BCS_BANK B ON TRIM(B.BANK_CODE) = TRIM(M.BANK_CODE)
           " . eppVchPartyJoins('M') . "
          WHERE M.TRAN_ID = :p_id AND M.SITE_CODE = :p_site",
        [':p_id' => $tranId, ':p_site' => $site]
    )[0] ?? null;
}

function eppDpEditable(array $dp, array $ctx): bool
{
    return in_array($dp['STATE'], ['N', 'T'], true) && $dp['TRAN_TYPE'] === 'DP'
        && $dp['TRAN_DATE'] >= $ctx['yearStart'] && $dp['TRAN_DATE'] <= $ctx['yearEnd'];
}

function eppDpStatusText(string $state): string
{
    return EPP_DP_STATUS[$state] ?? "Status {$state}";
}

/** Stops unless the payment may be changed (404 / 409 with the reason). */
function eppDpMustEdit(?array $dp, array $ctx): array
{
    if (!$dp) {
        apiResponse(false, "This payment isn't there any more. Please reload the page.", null, 404);
    }
    if (!in_array($dp['STATE'], ['N', 'T'], true)) {
        apiResponse(false, "Payment {$dp['TRAN_ID']} is " . strtolower(eppDpStatusText($dp['STATE'])) . " and can't be changed.", null, 409);
    }
    if ($dp['TRAN_TYPE'] !== 'DP') {
        apiResponse(false, "Payment {$dp['TRAN_ID']} was made by another page and can't be changed here.", null, 409);
    }
    if (!eppDpEditable($dp, $ctx)) {
        apiResponse(false, "Payment {$dp['TRAN_ID']} is dated in another year. Please choose that year to change it.", null, 409);
    }
    return $dp;
}

/**
 * After a change of the lines: sets the amount / tax / net from them and takes the payment back
 * to New, only while it is New or awaiting authorization (else rolls back, 409). A payment that
 * was awaiting authorization has its task closed. Doesn't commit.
 */
function eppDpChanged(array $dp, string $empCode): void
{
    $b = [':p_id' => $dp['TRAN_ID'], ':p_by' => eppAcBy($empCode)];
    $done = eppTaskExec(
        "UPDATE BCS_PAYMENT_EXP P
            SET (AMOUNT, TAX_AMT, NET_AMT) = (SELECT NVL(SUM(D.AMOUNT), 0), NVL(SUM(D.TAX_AMT), 0), NVL(SUM(D.AMOUNT + NVL(D.TAX_AMT, 0)), 0)
                                                FROM BCS_PAYMENT_EXP_DET D WHERE D.TRAN_ID = P.TRAN_ID),
                CONFIRMED = 'N', CHG_DATE = SYSDATE, CHG_USER = :p_by
          WHERE P.TRAN_ID = :p_id AND NVL(P.CONFIRMED, 'N') IN ('N', 'T')",
        $b
    );
    if ($done !== 1) {
        eppTsRollback();
        apiResponse(false, "Payment {$dp['TRAN_ID']} was just authorized or changed by someone else. Please reload the page.", null, 409);
    }
    if ($dp['STATE'] === 'T') {
        eppTaskWithdraw(EPP_DP_TASK, $dp['TRAN_ID'], 'Payment changed after it was sent', $empCode);
    }
}

/** Line accounts: active accounts of the sundry type Others (as the old page), with $keep. */
function eppDpLineAccounts(array $keep = []): array
{
    return eppTsActiveOrKept("SELECT TRIM(ACCT_CODE) AS V, DESCR AS D, STATUS FROM BCS_ACCOUNTS", "STATUS = 'A' AND SUNDRY_TYPE = 'O'", "TRIM(ACCT_CODE)", $keep);
}

/** Tax environments of the series 'E-PAY' (BCS_TAX_ENV_SEQ REF_SER), with $keep. */
function eppDpTaxEnvs(array $keep = []): array
{
    return eppTsActiveOrKept(
        "SELECT TRIM(E.TAX_ENV) AS V, E.DESCR AS D, E.STATUS FROM BCS_TAX_ENVIRONMENTS E",
        "E.STATUS = 'A' AND EXISTS (SELECT 1 FROM BCS_TAX_ENV_SEQ S WHERE S.TAX_ENV = E.TAX_ENV AND S.REF_SER = '" . EPP_DP_SER . "')",
        "TRIM(E.TAX_ENV)",
        $keep
    );
}

/** The analyses offered on the header (BCS_ANALYSIS, active), with $keep. */
function eppDpAnalyses(array $keep = []): array
{
    return eppTsActiveOrKept("SELECT TRIM(ANAL_CODE) AS V, DESCR AS D, STATUS FROM BCS_ANALYSIS", "STATUS = 'A'", "TRIM(ANAL_CODE)", $keep);
}

/**
 * UTILITY_PROC.GET_TAX for a line ('E-PAY', the payment as the item, qty 1): the tax, rounded to
 * 2 decimals. $taxOn: the line's ID (its BCS_TAX_TRAN rows are replaced), or null for a preview.
 */
function eppDpGetTax(string $tranId, string $tranDate, string $env, string $amount, string $empCode, ?string $taxOn): string
{
    $r = eppVchPlsql(
        "DECLARE vtax NUMBER; vamt NUMBER; vedit VARCHAR2(10); vret NUMBER;
         BEGIN
           utility_proc.get_tax(:p_tran, TO_DATE(:p_date, 'YYYY-MM-DD'), :p_tran, '" . EPP_DP_SER . "', NULL, NULL, :p_env, 1,
                                TO_NUMBER(:p_amt, '999999999999999D99', 'NLS_NUMERIC_CHARACTERS=''.,'''),
                                TO_NUMBER(:p_amt, '999999999999999D99', 'NLS_NUMERIC_CHARACTERS=''.,'''), :p_user, :p_on,
                                vtax, vamt, vedit, vret);
           :o_ret := TO_CHAR(vret);
           :o_tax := TO_CHAR(ROUND(NVL(vtax, 0), 2), 'FM99999999999990.00', 'NLS_NUMERIC_CHARACTERS=''.,''');
         END;",
        [':p_tran' => $tranId, ':p_date' => $tranDate, ':p_env' => $env, ':p_amt' => $amount, ':p_user' => eppAcBy($empCode), ':p_on' => $taxOn],
        [':o_ret', ':o_tax']
    );
    if ((string)$r[':o_ret'] === '-1') {
        throw new RuntimeException("get_tax failed for {$tranId} / {$env}");
    }
    return (string)$r[':o_tax'] ?: '0.00';
}

/** The tax of an amount on an environment without keeping anything (in a savepoint). */
function eppDpPreviewTax(string $tranId, string $tranDate, string $env, string $amount, string $empCode): string
{
    if ($env === '' || (float)$amount == 0.0) {
        return '0.00';
    }
    $none = [];
    eppTaskExec("SAVEPOINT EPP_DP_TAX", $none);
    try {
        return eppDpGetTax($tranId, $tranDate, $env, $amount, $empCode, null);
    } finally {
        eppTaskExec("ROLLBACK TO SAVEPOINT EPP_DP_TAX", $none);
    }
}

/** The payment's lines as the page shows them. */
function eppDpLines(string $tranId): array
{
    return array_map(fn($r) => [
        'id' => $r['ID'], 'acct' => $r['ACCT'], 'acctName' => trim((string)$r['ACCT_NAME']), 'cctr' => (string)$r['CCTR'],
        'cctrName' => trim((string)$r['CCTR_NAME']), 'anal' => (string)$r['ANAL'], 'analName' => trim((string)$r['ANAL_NAME']),
        'env' => (string)$r['ENV'], 'envName' => trim((string)$r['ENV_NAME']), 'hsn' => trim((string)$r['HSN']),
        'remarks' => trim((string)$r['REMARKS']), 'amount' => $r['AMT'], 'tax' => $r['TAX'], 'net' => $r['NET'],
    ], multiRec(
        "SELECT TO_CHAR(D.ID) AS ID, TRIM(D.ACCT_CODE) AS ACCT, A.DESCR AS ACCT_NAME, TRIM(D.CCTR_CODE) AS CCTR, C.DESCR AS CCTR_NAME,
                TRIM(D.ANAL_CODE) AS ANAL, AN.DESCR AS ANAL_NAME, TRIM(D.TAX_ENV) AS ENV, E.DESCR AS ENV_NAME, D.HSN_NO AS HSN, D.REMARKS,
                " . eppObAmtSql('D.AMOUNT') . " AS AMT, " . eppObAmtSql('D.TAX_AMT') . " AS TAX, " . eppObAmtSql('D.AMOUNT + NVL(D.TAX_AMT, 0)') . " AS NET
           FROM BCS_PAYMENT_EXP_DET D
           LEFT JOIN BCS_ACCOUNTS A ON A.ACCT_CODE = D.ACCT_CODE
           LEFT JOIN BCS_COSTCTR C ON C.CCTR_CODE = D.CCTR_CODE
           LEFT JOIN BCS_ANALYSIS AN ON AN.ANAL_CODE = D.ANAL_CODE
           LEFT JOIN BCS_TAX_ENVIRONMENTS E ON E.TAX_ENV = D.TAX_ENV
          WHERE D.TRAN_ID = :p_id
          ORDER BY D.ID",
        [':p_id' => $tranId]
    ) ?: []);
}

/** The payment's document (BCS_TRAN_DOC 'E-PAY'), or null. */
function eppDpDoc(string $tranId): ?array
{
    return multiRec(
        "SELECT DOC_NAME, DOC_PATH FROM BCS_TRAN_DOC WHERE TRAN_ID = :p_id AND TRAN_SER = :p_ser",
        [':p_id' => $tranId, ':p_ser' => EPP_DP_SER]
    )[0] ?? null;
}

/** A direct payment as the page shows it; null when it isn't the site's. */
function eppDpView(string $tranId, array $ctx, string $access): ?array
{
    $dp = eppDpRow($tranId, $ctx['site']);
    if (!$dp) {
        return null;
    }
    $lines = eppDpLines($dp['TRAN_ID']);
    $editable = $access === 'edit' && eppDpEditable($dp, $ctx);
    $doc = eppDpDoc($dp['TRAN_ID']);
    $t = fn($k) => trim((string)($dp[$k] ?? ''));
    return [
        'id' => $dp['TRAN_ID'], 'date' => $dp['TRAN_DATE'], 'tranType' => (string)$dp['TRAN_TYPE'], 'type' => $dp['TYPE'], 'code' => $dp['CODE'],
        'party' => trim((string)$dp['PARTY']), 'sundryBank' => $t('SUNDRY_BANK'), 'sundryBranch' => $t('SUNDRY_BRANCH'),
        'sundryIfsc' => $t('SUNDRY_IFSC'), 'sundryAcno' => $t('SUNDRY_ACNO'), 'payMode' => (string)$dp['PAY_MODE'], 'chqName' => $t('CHQ_NAME'),
        'refNo' => $t('REF_NO'), 'refDate' => (string)$dp['REF_DATE'], 'bank' => (string)$dp['BANK'], 'bankName' => $t('BANK_NAME'),
        'anal' => (string)$dp['ANAL'], 'remarks' => $t('REMARKS'), 'submitBy' => (string)$dp['SUBMT_BY'], 'submitDate' => (string)$dp['SUBMT_DATE'],
        'amount' => $dp['AMT'], 'tax' => $dp['TAX'], 'net' => $dp['NET'],
        'status' => $dp['STATE'], 'statusText' => eppDpStatusText($dp['STATE']), 'confirmed' => $dp['STATE'] === 'Y',
        'confDate' => (string)$dp['CONF_DATE'], 'otherPage' => $dp['TRAN_TYPE'] !== 'DP',
        'docName' => $doc ? basename((string)$doc['DOC_NAME']) : '', 'hasDoc' => $doc && eppUploadAvailable((string)$doc['DOC_PATH']),
        'docSaved' => (bool)$doc, 'editable' => $editable,
        'canSend' => $editable && $dp['STATE'] === 'N' && $lines && (float)$dp['NET'] > 0,
        'canChangeRef' => $access === 'edit' && $dp['STATE'] === 'Y' && in_array($dp['PAY_MODE'], ['E', 'Q'], true),
        'lines' => $lines,
    ];
}

/** The page's data: {context, access, payments, sundryTypes, payModes, banks, analyses, employees, lineAccounts, taxEnvs[, payment, parties]}. */
function eppDpPage(array $ctx, string $access, string $tranId = ''): array
{
    $view = $tranId !== '' ? eppDpView($tranId, $ctx, $access) : null;
    $lines = $view['lines'] ?? [];
    $out = [
        'context' => eppVchContextOut($ctx), 'access' => $access, 'payments' => eppDpList($ctx), 'sundryTypes' => eppObSundryTypes(),
        'payModes' => eppPayModes(array_filter([$view['payMode'] ?? ''])), 'banks' => eppPayBanks($ctx, array_filter([$view['bank'] ?? ''])),
        'analyses' => eppDpAnalyses(array_filter([$view['anal'] ?? ''])), 'employees' => eppTsEmployees(array_filter([$view['submitBy'] ?? ''])),
        'lineAccounts' => eppDpLineAccounts(array_column($lines, 'acct')), 'taxEnvs' => eppDpTaxEnvs(array_column($lines, 'env')),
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
