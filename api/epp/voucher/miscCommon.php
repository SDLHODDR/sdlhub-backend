<?php
/*
 * Voucher > Miscellaneous Voucher (old misc_voucher.php, TRAN_TYPE 'MV') and Advance Voucher
 * (old misc_voucher_adv.php, 'AV'): a party's bill at the site (BCS_MISC_VOUCHER) with expense
 * lines (BCS_MISC_VOUCHER_DET), each with an optional tax environment (tax by
 * UTILITY_PROC.GET_TAX 'M-VOUC', kept in BCS_TAX_TRAN per line). A misc. voucher can adjust the
 * party's open advances (BCS_MISC_VOUCHER_ADJ against BCS_MISC_PAYABLES 'M-ADV').
 *
 *   New voucher: number from UTILITY_PROC.GET_TRANID(site, year, 'MV') (both kinds, as before),
 *   CONFIRMED N; the voucher's amount, tax and net are the sums of its lines.
 *   Send for Authorization: raises "misc_voucher_det" / "misc_voucher_adv" for the approver
 *   BCS_AUTH_CONTROL names for the net amount ('M-VOUC' / 'M-ADV', GET_TASK_ACCESS), CONFIRMED T.
 *   Authorizing (payables, adjustments, posting) is done in the old EPP.
 *
 * Changes to the old pages:
 *   - an authorized voucher can't be changed (the old "Unlock Transaction" change request, never
 *     used, stays in the old EPP); a voucher awaiting authorization goes back to New when
 *     changed, and its task is closed;
 *   - the date must be within the EPP year; the due date is worked out here (bill date or
 *     voucher date + the credit term's days), and needs the bill date when due on it;
 *   - advances offered are the party's of its sundry type (the old list matched the code only),
 *     and what other vouchers awaiting authorization adjust is kept back too (not only New ones);
 *   - account custom fields (BCS_ACCOUNTS_UDF) aren't asked: no account has any;
 *   - documents are kept on this server (uploads/epp/misc_voucher); old EPP documents open only
 *     when EPP_OLD_ROOT is set. Employees are shown by name only.
 */

require_once __DIR__ . "/voucherCommon.php";

const EPP_MV_KINDS = [
    'MV' => [
        'proc' => 'misc_voucher.php', 'name' => 'Miscellaneous Voucher', 'task' => 'misc_voucher_det', 'authSer' => 'M-VOUC',
        'envSer' => 'M-VOUC', 'title' => 'MISC VOUCHER', 'notSelf' => true,
    ],
    'AV' => [
        'proc' => 'misc_voucher_adv.php', 'name' => 'Advance Voucher', 'task' => 'misc_voucher_adv', 'authSer' => 'M-ADV',
        'envSer' => 'M-ADV', 'title' => 'ADVANCE VOUCHER', 'notSelf' => false,
    ],
];
const EPP_MV_DOC_SER = 'M-VOUC';
const EPP_MV_DUE_ON = [['value' => 'B', 'label' => 'Bill Date'], ['value' => 'T', 'label' => 'Transaction Date']];

/** The kind asked for ('MV' | 'AV'); stops otherwise. */
function eppMvKind($value): string
{
    $kind = strtoupper(trim((string)$value));
    if (!isset(EPP_MV_KINDS[$kind])) {
        apiResponse(false, "Unknown voucher kind.", null, 400);
    }
    return $kind;
}

/** 'edit' (the screen is in the user's menu) or 'view' (an authorizer of its task); stops otherwise. */
function eppMvAccess(string $empCode, string $kind, bool $needEdit = false): string
{
    $k = EPP_MV_KINDS[$kind];
    return eppItemAccess($empCode, $k['proc'], $k['name'], $k['task'], $needEdit);
}

/** The site's vouchers of the kind in the year for the picker: [{value, label}], newest first. */
function eppMvList(string $kind, array $ctx): array
{
    return array_map(fn($r) => [
        'value' => $r['TRAN_ID'],
        'label' => $r['TRAN_ID'] . ' - ' . $r['DT'] . ($r['BILL_NO'] !== null && trim((string)$r['BILL_NO']) !== '' ? ', ' . trim((string)$r['BILL_NO']) : '')
            . ' (' . trim((string)$r['PARTY']) . ')',
    ], multiRec(
        "SELECT TRIM(M.TRAN_ID) AS TRAN_ID, TO_CHAR(M.TRAN_DATE, 'DD-MM-YYYY') AS DT, M.BILL_NO, " . eppVchPartySql('M') . " AS PARTY
           FROM BCS_MISC_VOUCHER M
           " . eppVchPartyJoins('M') . "
          WHERE M.SITE_CODE = :p_site AND M.TRAN_TYPE = :p_kind
            AND M.TRAN_DATE BETWEEN TO_DATE(:p_from, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD')
          ORDER BY M.TRAN_ID DESC",
        [':p_site' => $ctx['site'], ':p_kind' => $kind, ':p_from' => $ctx['yearStart'], ':p_to' => $ctx['yearEnd']]
    ) ?: []);
}

/** A voucher of the kind at the site (raw columns), or null. */
function eppMvRow(string $kind, string $tranId, string $site): ?array
{
    if ($tranId === '') {
        return null;
    }
    return multiRec(
        "SELECT TRIM(M.TRAN_ID) AS TRAN_ID, TO_CHAR(M.TRAN_DATE, 'YYYY-MM-DD') AS TRAN_DATE, TRIM(M.SUNDRY_TYPE) AS TYPE,
                TRIM(M.SUNDRY_CODE) AS CODE, " . eppVchPartySql('M') . " AS PARTY, M.BILL_NO, TO_CHAR(M.BILL_DATE, 'YYYY-MM-DD') AS BILL_DATE,
                TRIM(M.ACCT_CODE_AP) AS ACCT, TRIM(M.CCTR_CODE_AP) AS CCTR, TRIM(M.CR_TERM) AS CR_TERM, M.CREDIT_DAYS,
                TRIM(M.DUE_DATE_ON) AS DUE_ON, TO_CHAR(M.DUE_DATE, 'YYYY-MM-DD') AS DUE_DATE,
                TO_CHAR(M.BILL_SUBMT_DATE, 'YYYY-MM-DD') AS SUBMT_DATE, TRIM(M.BILL_SUBMT_BY) AS SUBMT_BY, M.REMARKS,
                NVL(TRIM(M.CONFIRMED), 'N') AS CONFIRMED, TO_CHAR(M.CONF_DATE, 'DD-MM-YYYY') AS CONF_DATE,
                " . eppObAmtSql('M.TOT_AMT') . " AS TOT, " . eppObAmtSql('M.TAX_AMT') . " AS TAX, " . eppObAmtSql('M.BILL_AMT') . " AS NET
           FROM BCS_MISC_VOUCHER M
           " . eppVchPartyJoins('M') . "
          WHERE M.TRAN_ID = :p_id AND M.SITE_CODE = :p_site AND M.TRAN_TYPE = :p_kind",
        [':p_id' => $tranId, ':p_site' => $site, ':p_kind' => $kind]
    )[0] ?? null;
}

/** Whether a voucher (eppMvRow) may still be changed: New or awaiting authorization, dated in the EPP year. */
function eppMvEditable(array $mv, array $ctx): bool
{
    return in_array($mv['CONFIRMED'], ['N', 'T'], true) && $mv['TRAN_DATE'] >= $ctx['yearStart'] && $mv['TRAN_DATE'] <= $ctx['yearEnd'];
}

/** Status text of CONFIRMED. */
function eppMvStatusText(string $confirmed): string
{
    return ['N' => 'New', 'T' => 'Awaiting Authorization', 'Y' => 'Authorized'][$confirmed] ?? $confirmed;
}

/** Stops unless the voucher may be changed (409 with the reason). */
function eppMvMustEdit(?array $mv, array $ctx): array
{
    if (!$mv) {
        apiResponse(false, "This voucher isn't there any more. Please reload the page.", null, 404);
    }
    if (!in_array($mv['CONFIRMED'], ['N', 'T'], true)) {
        apiResponse(false, "Voucher {$mv['TRAN_ID']} is " . strtolower(eppMvStatusText($mv['CONFIRMED'])) . " and can't be changed.", null, 409);
    }
    if (!eppMvEditable($mv, $ctx)) {
        apiResponse(false, "Voucher {$mv['TRAN_ID']} is dated in another year. Please choose that year to change it.", null, 409);
    }
    return $mv;
}

/**
 * After a change of a voucher's lines or adjustments: sets its amount / tax / net from the lines
 * and takes it back to New, only while it is New or awaiting authorization (else rolls back, 409).
 * A voucher that was awaiting authorization has its task closed.
 */
function eppMvChanged(string $kind, array $mv, string $empCode): void
{
    $b = [':p_id' => $mv['TRAN_ID'], ':p_by' => eppAcBy($empCode)];
    $done = eppTaskExec(
        "UPDATE BCS_MISC_VOUCHER V
            SET (TOT_AMT, TAX_AMT, BILL_AMT) = (SELECT NVL(SUM(D.AMOUNT), 0), NVL(ROUND(SUM(D.TAX_AMT), 2), 0), NVL(SUM(D.BILL_AMT), 0)
                                                 FROM BCS_MISC_VOUCHER_DET D WHERE D.TRAN_ID = V.TRAN_ID),
                CONFIRMED = 'N', CHG_ON = SYSDATE, CHG_BY = :p_by
          WHERE V.TRAN_ID = :p_id AND NVL(V.CONFIRMED, 'N') IN ('N', 'T')",
        $b
    );
    if ($done !== 1) {
        eppTsRollback();
        apiResponse(false, "Voucher {$mv['TRAN_ID']} was just authorized or changed by someone else. Please reload the page.", null, 409);
    }
    if ($mv['CONFIRMED'] === 'T') {
        eppTaskWithdraw(EPP_MV_KINDS[$kind]['task'], $mv['TRAN_ID'], 'Voucher changed after it was sent', $empCode);
    }
}

/** Header accounts for the party's sundry type (misc.: also 'O' accounts), with $keep: [{value, label}]. */
function eppMvHeaderAccounts(string $kind, string $type, array $keep = []): array
{
    if (!preg_match('/^[A-Z]$/', $type)) {
        return [];
    }
    $types = $kind === 'MV' ? "('{$type}', 'O')" : "('{$type}')";
    return eppTsActiveOrKept(
        "SELECT TRIM(ACCT_CODE) AS V, DESCR AS D, STATUS FROM BCS_ACCOUNTS",
        "STATUS = 'A' AND SUNDRY_TYPE IN {$types}",
        "TRIM(ACCT_CODE)",
        $keep
    );
}

/** Line accounts (misc.: sundry type 'O' only; advance: any), with $keep: [{value, label}]. */
function eppMvLineAccounts(string $kind, array $keep = []): array
{
    return eppTsActiveOrKept(
        "SELECT TRIM(ACCT_CODE) AS V, DESCR AS D, STATUS FROM BCS_ACCOUNTS",
        $kind === 'MV' ? "STATUS = 'A' AND SUNDRY_TYPE = 'O'" : "STATUS = 'A'",
        "TRIM(ACCT_CODE)",
        $keep
    );
}

/** Active credit terms with their days, and $keep: [{value, label, days}]. */
function eppMvCreditTerms(array $keep = []): array
{
    $days = [];
    foreach (multiRec("SELECT TRIM(CR_TERM) AS V, CR_DAYS AS N FROM BCS_CREDIT_TERMS") ?: [] as $r) {
        $days[$r['V']] = (int)$r['N'];
    }
    return array_map(
        fn($o) => $o + ['days' => $days[$o['value']] ?? 0],
        eppTsActiveOrKept("SELECT TRIM(CR_TERM) AS V, SH_DESCR AS D, STATUS FROM BCS_CREDIT_TERMS", "STATUS = 'A'", "TRIM(CR_TERM)", $keep)
    );
}

/** Tax environments for the kind (BCS_TAX_ENV_SEQ REF_SER), with $keep: [{value, label}]. */
function eppMvTaxEnvs(string $kind, array $keep = []): array
{
    $ser = EPP_MV_KINDS[$kind]['envSer'];
    return eppTsActiveOrKept(
        "SELECT TRIM(E.TAX_ENV) AS V, E.DESCR AS D, E.STATUS FROM BCS_TAX_ENVIRONMENTS E",
        "E.STATUS = 'A' AND EXISTS (SELECT 1 FROM BCS_TAX_ENV_SEQ S WHERE S.TAX_ENV = E.TAX_ENV AND S.REF_SER = '{$ser}')",
        "TRIM(E.TAX_ENV)",
        $keep
    );
}

/**
 * What picking a party fills in (old getSundryAcctCctr): {acct, cctr, crTerm, paidTillDate,
 * msme}. paidTillDate: the party's debits of the year at the site (old "Total Payment Till Date").
 */
function eppMvPartyInfo(string $type, string $code, array $ctx): array
{
    $b = [':p_code' => $code];
    switch ($type) {
        case 'S':
            $sql = "SELECT S.ACCT_CODE_AP AS A, S.CCTR_CODE_AP AS C, T.CR_TERM AS T, S.MSME_REGNO AS M FROM BCS_SUPPLIER S
                      JOIN BCS_SITE_SUPPLIER T ON T.SUPP_CODE = S.SUPP_CODE WHERE S.SUPP_CODE = :p_code AND T.SITE_CODE = :p_site";
            $b[':p_site'] = $ctx['site'];
            break;
        case 'E':
            $sql = "SELECT ACCT_CODE_SAL AS A, CCTR_CODE_SAL AS C, NULL AS T, NULL AS M FROM BCS_EMPLOYEE WHERE EMP_CODE = :p_code";
            break;
        case 'T':
            $sql = "SELECT ACCT_CODE_AP AS A, CCTR_CODE_AP AS C, CR_TERM AS T, NULL AS M FROM BCS_TRANSPORTER WHERE TRAN_CODE = :p_code";
            break;
        case 'B':
            $sql = "SELECT ACCT_CODE_BAL AS A, CCTR_CODE_BAL AS C, NULL AS T, NULL AS M FROM BCS_BANK WHERE BANK_CODE = :p_code";
            break;
        case 'X':
            $sql = "SELECT ACCT_CODE_AP AS A, CCTR_CODE_AP AS C, CR_TERM AS T, NULL AS M FROM BCS_TAX_AUTHORITY WHERE TAUTH_CODE = :p_code";
            break;
        case 'C':
            $sql = "SELECT ACCT_CODE_AR AS A, CCTR_CODE_AR AS C, CR_TERM AS T, NULL AS M FROM BCS_CUSTOMER WHERE CUST_CODE = :p_code";
            break;
        case 'P':
            $sql = "SELECT ACCT_CODE_AP AS A, CCTR_CODE_AP AS C, NULL AS T, NULL AS M FROM BCS_SALES_PERS WHERE SALES_PERS = :p_code";
            break;
        default:
            $sql = null;
    }
    $r = $sql ? (multiRec($sql, $b)[0] ?? []) : [];
    $paid = multiRec(
        "SELECT " . eppObAmtSql('SUM(DR_AMT)') . " AS P FROM BCS_SUNDRY_BALANCE
          WHERE SUNDRY_CODE = :p_code AND SUNDRY_TYPE = :p_type AND ACCT_PRD = :p_year AND SITE_CODE = :p_site
            AND PRD_CODE NOT IN ('000000', 'zzzzzz')",
        [':p_code' => $code, ':p_type' => $type, ':p_year' => $ctx['year'], ':p_site' => $ctx['site']]
    )[0]['P'] ?? '0.00';
    return [
        'acct' => trim((string)($r['A'] ?? '')), 'cctr' => trim((string)($r['C'] ?? '')), 'crTerm' => trim((string)($r['T'] ?? '')),
        'paidTillDate' => $paid, 'msme' => trim((string)($r['M'] ?? '')),
    ];
}

/** The voucher's lines as the page shows them. */
function eppMvLines(string $tranId): array
{
    return array_map(fn($r) => [
        'id' => $r['ID'], 'acct' => $r['ACCT'], 'acctName' => trim((string)$r['ACCT_NAME']), 'cctr' => (string)$r['CCTR'],
        'cctrName' => trim((string)$r['CCTR_NAME']), 'anal' => (string)$r['ANAL'], 'analName' => trim((string)$r['ANAL_NAME']),
        'env' => (string)$r['ENV'], 'envName' => trim((string)$r['ENV_NAME']), 'hsn' => trim((string)$r['HSN']),
        'remarks' => trim((string)$r['REMARKS']), 'amount' => $r['AMT'], 'tax' => $r['TAX'], 'net' => $r['NET'],
    ], multiRec(
        "SELECT TO_CHAR(D.ID) AS ID, TRIM(D.ACCT_CODE) AS ACCT, A.DESCR AS ACCT_NAME, TRIM(D.CCTR_CODE) AS CCTR, C.DESCR AS CCTR_NAME,
                TRIM(D.ANAL_CODE) AS ANAL, AN.DESCR AS ANAL_NAME, TRIM(D.TAX_ENV) AS ENV, E.DESCR AS ENV_NAME, D.HSN_NO AS HSN, D.REMARKS,
                " . eppObAmtSql('D.AMOUNT') . " AS AMT, " . eppObAmtSql('D.TAX_AMT') . " AS TAX, " . eppObAmtSql('D.BILL_AMT') . " AS NET
           FROM BCS_MISC_VOUCHER_DET D
           LEFT JOIN BCS_ACCOUNTS A ON A.ACCT_CODE = D.ACCT_CODE
           LEFT JOIN BCS_COSTCTR C ON C.CCTR_CODE = D.CCTR_CODE
           LEFT JOIN BCS_ANALYSIS AN ON AN.ANAL_CODE = D.ANAL_CODE
           LEFT JOIN BCS_TAX_ENVIRONMENTS E ON E.TAX_ENV = D.TAX_ENV
          WHERE D.TRAN_ID = :p_id
          ORDER BY TRIM(D.ACCT_CODE), D.ID", // by account no (as the old page shows them), then as entered
        [':p_id' => $tranId]
    ) ?: []);
}

/**
 * The party's advances a misc. voucher can adjust (BCS_MISC_PAYABLES 'M-ADV' at the site): while
 * it can be changed the open ones and those it adjusts; otherwise only those it adjusts.
 * Each: {payId, advNo, date, billNo, billDate, tot, adjusted (incl. other vouchers not yet
 * authorized), max (left to adjust), amount (this voucher's)}.
 */
function eppMvAdvances(array $mv, array $ctx, bool $editable): array
{
    $rows = multiRec(
        "SELECT TRIM(P.TRAN_ID) AS PAY_ID, TRIM(P.REF_NO) AS ADV_NO, TO_CHAR(P.TRAN_DATE, 'DD-MM-YYYY') AS DT, P.BILL_NO,
                TO_CHAR(P.BILL_DATE, 'DD-MM-YYYY') AS BILL_DT, TRIM(P.REF_SER_ORG) AS SER,
                " . eppObAmtSql('P.TOT_AMT') . " AS TOT,
                " . eppObAmtSql("NVL(P.ADJ_AMT, 0) + NVL((SELECT SUM(A.ADJ_AMT) FROM BCS_MISC_VOUCHER_ADJ A JOIN BCS_MISC_VOUCHER V ON V.TRAN_ID = A.TRAN_ID
                                  WHERE A.TRAN_ID_ADJ = P.REF_NO AND A.TRAN_ID_PAY = P.TRAN_ID AND A.TRAN_ID <> :p_tran
                                    AND NVL(V.CONFIRMED, 'N') IN ('N', 'T')), 0)") . " AS ADJUSTED,
                " . eppObAmtSql("(SELECT SUM(A.ADJ_AMT) FROM BCS_MISC_VOUCHER_ADJ A WHERE A.TRAN_ID = :p_tran AND A.TRAN_ID_ADJ = P.REF_NO
                                    AND NVL(A.TRAN_ID_PAY, P.TRAN_ID) = P.TRAN_ID)") . " AS MINE
           FROM BCS_MISC_PAYABLES P
          WHERE P.SITE_CODE = :p_site AND P.SUNDRY_CODE = :p_code AND NVL(P.SUNDRY_TYPE, :p_type) = :p_type AND P.REF_SER_ORG = 'M-ADV'
            AND (" . ($editable ? "NVL(P.TOT_AMT, 0) <> NVL(P.ADJ_AMT, 0) OR " : '') . "
                 EXISTS (SELECT 1 FROM BCS_MISC_VOUCHER_ADJ A WHERE A.TRAN_ID = :p_tran AND A.TRAN_ID_ADJ = P.REF_NO
                            AND NVL(A.TRAN_ID_PAY, P.TRAN_ID) = P.TRAN_ID))
          ORDER BY P.TRAN_DATE, P.TRAN_ID",
        [':p_tran' => $mv['TRAN_ID'], ':p_site' => $ctx['site'], ':p_code' => $mv['CODE'], ':p_type' => $mv['TYPE']]
    ) ?: [];
    return array_map(function ($r) {
        $max = eppObSub($r['TOT'], $r['ADJUSTED']);
        return [
            'payId' => $r['PAY_ID'], 'advNo' => $r['ADV_NO'], 'date' => $r['DT'], 'billNo' => trim((string)$r['BILL_NO']),
            'billDate' => (string)$r['BILL_DT'], 'ser' => $r['SER'], 'tot' => $r['TOT'], 'adjusted' => $r['ADJUSTED'],
            'max' => str_starts_with($max, '-') ? '0.00' : substr($max, 0, -1), 'amount' => $r['MINE'],
        ];
    }, $rows);
}

/** A voucher as the page shows it; null when it isn't the site's. */
function eppMvView(string $kind, string $tranId, array $ctx, string $access): ?array
{
    $mv = eppMvRow($kind, $tranId, $ctx['site']);
    if (!$mv) {
        return null;
    }
    $lines = eppMvLines($mv['TRAN_ID']);
    $editable = $access === 'edit' && eppMvEditable($mv, $ctx);
    $docs = multiRec(
        "SELECT DOC_NAME, DOC_PATH FROM BCS_TRAN_DOC WHERE TRAN_ID = :p_id AND TRAN_SER = :p_ser
          UNION
         SELECT DC.DOC_NAME, DC.DOC_PATH FROM BCS_TRVL_BILLS B
           JOIN BCS_TRVL_BILLS_DET D ON B.ID = D.BILL_ID
           JOIN BCS_TRVL_BILLS_DOC DC ON DC.TICKET_ID = D.TICKET_ID
          WHERE B.VOUCHER_NO = :p_id",
        [':p_id' => $mv['TRAN_ID'], ':p_ser' => EPP_MV_DOC_SER]
    ) ?: [];
    $doc = $docs[0] ?? null;
    $adv = $kind === 'MV' ? eppMvAdvances($mv, $ctx, $editable) : [];
    $adjTotal = '0.000';
    foreach ($adv as $a) {
        $adjTotal = eppObSub($adjTotal, '-' . $a['amount']);
    }
    return [
        'id' => $mv['TRAN_ID'], 'date' => $mv['TRAN_DATE'], 'type' => $mv['TYPE'], 'code' => $mv['CODE'], 'party' => trim((string)$mv['PARTY']),
        'billNo' => trim((string)$mv['BILL_NO']), 'billDate' => (string)$mv['BILL_DATE'], 'acct' => $mv['ACCT'], 'cctr' => $mv['CCTR'],
        'crTerm' => (string)$mv['CR_TERM'], 'dueOn' => (string)$mv['DUE_ON'], 'dueDate' => (string)$mv['DUE_DATE'],
        'submitDate' => (string)$mv['SUBMT_DATE'], 'submitBy' => (string)$mv['SUBMT_BY'], 'remarks' => trim((string)$mv['REMARKS']),
        'tot' => $mv['TOT'], 'tax' => $mv['TAX'], 'net' => $mv['NET'], 'status' => $mv['CONFIRMED'],
        'statusText' => eppMvStatusText($mv['CONFIRMED']), 'confirmed' => $mv['CONFIRMED'] === 'Y', 'confDate' => (string)$mv['CONF_DATE'],
        'docName' => $doc ? basename((string)$doc['DOC_NAME']) : '', 'hasDoc' => $doc && eppUploadAvailable((string)$doc['DOC_PATH']),
        'docSaved' => (bool)$doc, 'editable' => $editable,
        'canSend' => $editable && $mv['CONFIRMED'] === 'N' && $lines && (float)$mv['NET'] != 0.0,
        'lines' => $lines, 'advances' => $adv, 'adjTotal' => substr($adjTotal, 0, -1),
    ];
}

/** The page's data: {kind, context, access, vouchers, sundryTypes, creditTerms, dueOn, employees, lineAccounts, taxEnvs[, voucher, accounts]}. */
function eppMvPage(string $kind, array $ctx, string $access, string $tranId = ''): array
{
    $view = $tranId !== '' ? eppMvView($kind, $tranId, $ctx, $access) : null;
    $lines = $view['lines'] ?? [];
    $out = [
        'kind' => $kind, 'context' => eppVchContextOut($ctx), 'access' => $access, 'vouchers' => eppMvList($kind, $ctx),
        'sundryTypes' => eppObSundryTypes(), 'creditTerms' => eppMvCreditTerms(array_filter([$view['crTerm'] ?? ''])),
        'dueOn' => EPP_MV_DUE_ON, 'employees' => eppTsEmployees(array_filter([$view['submitBy'] ?? ''])),
        'lineAccounts' => eppMvLineAccounts($kind, array_column($lines, 'acct')),
        'taxEnvs' => eppMvTaxEnvs($kind, array_column($lines, 'env')),
    ];
    if ($tranId !== '') {
        $out['voucher'] = $view;
        if ($view) {
            $out['accounts'] = eppMvHeaderAccounts($kind, $view['type'], [$view['acct']]);
            $out['parties'] = eppMvKeepParty(eppObParties($ctx['site'], $view['type']), $view['code'], $view['party']);
        }
    }
    return $out;
}

/** The party list with the voucher's own party in it (even when no longer listed). */
function eppMvKeepParty(array $parties, string $code, string $name): array
{
    if ($code !== '' && !in_array($code, array_column($parties, 'value'), true)) {
        $parties[] = ['value' => $code, 'label' => $name !== '' ? $name : $code];
    }
    return $parties;
}

/**
 * UTILITY_PROC.GET_TAX for a line ('M-VOUC', the voucher as the item, as the old page): the tax,
 * rounded to 2 decimals ("12.34"). $taxOn: the line's ID (its BCS_TAX_TRAN rows are replaced),
 * or null for a preview. Writes BCS_TAX_TRAN: preview in a savepoint (eppMvPreviewTax).
 */
function eppMvGetTax(string $tranId, string $tranDate, string $env, string $amount, string $empCode, ?string $taxOn): string
{
    $r = eppVchPlsql(
        "DECLARE vtax NUMBER; vamt NUMBER; vedit VARCHAR2(10); vret NUMBER;
         BEGIN
           utility_proc.get_tax(:p_tran, TO_DATE(:p_date, 'YYYY-MM-DD'), :p_tran, 'M-VOUC', NULL, NULL, :p_env, 1,
                                TO_NUMBER(:p_amt, '999999999999999D99', 'NLS_NUMERIC_CHARACTERS=''.,'''),
                                TO_NUMBER(:p_amt, '999999999999999D99', 'NLS_NUMERIC_CHARACTERS=''.,'''), :p_user, :p_on,
                                vtax, vamt, vedit, vret);
           :o_ret := TO_CHAR(vret);
           :o_tax := TO_CHAR(ROUND(NVL(vtax, 0), 2), 'FM99999999999990.00', 'NLS_NUMERIC_CHARACTERS=''.,''');
         END;",
        [':p_tran' => $tranId, ':p_date' => $tranDate, ':p_env' => $env, ':p_amt' => $amount,
         ':p_user' => eppAcBy($empCode), ':p_on' => $taxOn],
        [':o_ret', ':o_tax']
    );
    if ((string)$r[':o_ret'] === '-1') {
        throw new RuntimeException("get_tax failed for {$tranId} / {$env}");
    }
    return (string)$r[':o_tax'] ?: '0.00';
}

/** The tax of an amount on an environment without keeping anything (in a savepoint). */
function eppMvPreviewTax(string $tranId, string $tranDate, string $env, string $amount, string $empCode): string
{
    if ($env === '' || (float)$amount == 0.0) {
        return '0.00';
    }
    $none = [];
    eppTaskExec("SAVEPOINT EPP_MV_TAX", $none);
    try {
        return eppMvGetTax($tranId, $tranDate, $env, $amount, $empCode, null);
    } finally {
        eppTaskExec("ROLLBACK TO SAVEPOINT EPP_MV_TAX", $none);
    }
}

/**
 * The approver BCS_AUTH_CONTROL names for the net amount (old sendAuth): the first by sequence
 * of the company's active rule for the series whose range holds it and whose condition
 * (GET_TASK_ACCESS) the voucher meets, or whom they hand over to (BCS_AUTH_EMP_TRANSFER);
 * misc. vouchers: not the maker. '' when none (the task is then for anyone who may authorize).
 */
function eppMvApprover(string $kind, string $tranId, string $net, string $fin, string $empCode): string
{
    $k = EPP_MV_KINDS[$kind];
    $b = [':p_net' => $net, ':p_fin' => $fin, ':p_ser' => $k['authSer'], ':p_tran' => $tranId];
    if ($k['notSelf']) {
        $b[':p_me'] = $empCode;
    }
    $row = multiRec(
        "SELECT EMPCODE FROM (
            SELECT NVL((SELECT MAX(T.EMP_CODE_TO) FROM BCS_AUTH_EMP_TRANSFER T
                         WHERE T.TRAN_SER = C.TRAN_SER AND T.EMP_CODE_FROM = E.EMP_CODE
                           AND TRUNC(SYSDATE) BETWEEN TRUNC(T.EFFEC_FROM) AND TRUNC(T.EFFEC_TO)), E.EMP_CODE) AS EMPCODE
              FROM BCS_AUTH_CONTROL C JOIN BCS_AUTH_EMP E ON C.ID = E.AUTH_ID
             WHERE " . eppObN(':p_net') . " BETWEEN C.MIN_AMT AND C.MAX_AMT AND C.FIN_ENTITY = :p_fin AND C.TRAN_SER = :p_ser
               AND C.STATUS = 'A' AND E.STATUS = 'A'" . ($k['notSelf'] ? " AND E.EMP_CODE <> :p_me" : '') . "
               AND GET_TASK_ACCESS(C.ID, :p_tran) = 1
             ORDER BY E.AUTH_SEQ)
          WHERE ROWNUM = 1",
        $b
    )[0] ?? null;
    return trim((string)($row['EMPCODE'] ?? ''));
}
