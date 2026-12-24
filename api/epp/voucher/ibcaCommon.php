<?php
/*
 * Voucher > IBCA Payable and IBCA Receivable (old ibca_payable.php / ibca_receivable.php, their
 * _sv pages and ibca_payable_details.php): an inter-branch current account voucher that moves a
 * party's open items from this site to another one (Site To).
 *
 *   kind P, IBCA Payable (BCS_PAY_IBCA / _DET): open payables of any party but a customer
 *     (BCS_MISC_PAYABLES). Number GET_TRANID(site, year, 'IP'), series P-IBCA, task "ibca_pay".
 *   kind R, IBCA Receivable (BCS_RCP_IBCA / _DET): open receivables of a customer
 *     (BCS_RECEIVABLES). Number GET_TRANID(site, year, 'IR'), series R-IBCA, task "ibca_rcp".
 *
 *   1. Save the head: date, Site To, remarks. The four accounts / cost centres come from the
 *      IBCA setup of the two sites (BCS_IBCA_PAY_CTRL: A/c From = ACCT_CODE_PAY, A/c To =
 *      ACCT_CODE_RCP), as the old pages; both used the payment setup.
 *   2. Details: pick a party, tick its open items and the amount of each (up to what is left
 *      on it). Saving replaces that party's lines. The voucher's amount is the total:
 *      payable credits - debits, receivable debits - credits (as before).
 *   3. Send for Authorization: raises the task, CONFIRMED T. Authorizing and the posting
 *      (bcs_gentran.manual_ibca_pay_gentran / manual_ibca_rcp_gentran) stay in the old EPP.
 *
 * Changes to the old pages:
 *   - an authorized IBCA can't be changed; one awaiting authorization goes back to New when
 *     changed, and its task is closed (the old pages left the task open);
 *   - the date must be within the EPP year; Site To can't be this site, needs its IBCA setup,
 *     and can only be changed while the voucher has no lines;
 *   - an item's amount can't be more than what is left on it (the old check was against its
 *     total) and keeps its sign; an item already on another IBCA not yet authorized isn't
 *     offered (the receivable page offered it again);
 *   - payable items are matched on the party's sundry type too, not only its code.
 */

require_once __DIR__ . "/voucherCommon.php";

const EPP_IBCA_KINDS = [
    'P' => [
        'title' => 'IBCA Payable', 'proc' => 'ibca_payable.php', 'task' => 'ibca_pay', 'code' => 'IP', 'ser' => 'P-IBCA',
        'table' => 'BCS_PAY_IBCA', 'det' => 'BCS_PAY_IBCA_DET',
        // REF_SER_ORG of the debit items (the rest are credits), as ibca_payable_sv.php.
        'debits' => ['DRNPAY', 'P-ADV', 'M-ADV', 'MDRCRD'], 'plus' => 'C',
    ],
    'R' => [
        'title' => 'IBCA Receivable', 'proc' => 'ibca_receivable.php', 'task' => 'ibca_rcp', 'code' => 'IR', 'ser' => 'R-IBCA',
        'table' => 'BCS_RCP_IBCA', 'det' => 'BCS_RCP_IBCA_DET',
        'debits' => ['S-INV', 'R-IBCA', 'DRNPAY', 'MDRCRD'], 'plus' => 'D',
    ],
];
const EPP_IBCA_STATUS = ['N' => 'New', 'T' => 'Awaiting Authorization', 'Y' => 'Authorized'];

/** 'P' or 'R' (400 otherwise). */
function eppIbcaKind($value): string
{
    $k = strtoupper(trim((string)$value));
    if (!isset(EPP_IBCA_KINDS[$k])) {
        apiResponse(false, "Unknown IBCA type.", null, 400);
    }
    return $k;
}

function eppIbcaCfg(string $kind): array
{
    return EPP_IBCA_KINDS[$kind];
}

/** The user's access to the screen ('view' | 'edit'); stops without it. */
function eppIbcaAccess(string $empCode, string $kind, bool $needEdit = false): string
{
    $k = eppIbcaCfg($kind);
    return eppItemAccess($empCode, $k['proc'], $k['title'], $k['task'], $needEdit);
}

/** "IN" list of the debit series, e.g. 'DRNPAY', 'P-ADV' (fixed values, no user input). */
function eppIbcaDebitsSql(string $kind): string
{
    return implode(', ', array_map(fn($s) => "'{$s}'", eppIbcaCfg($kind)['debits']));
}

/** The site's IBCAs of the year for the picker: [{value, label}], newest first. */
function eppIbcaList(string $kind, array $ctx): array
{
    $k = eppIbcaCfg($kind);
    return array_map(fn($r) => [
        'value' => $r['TRAN_ID'],
        'label' => "{$r['TRAN_ID']} - {$r['DT']}, to {$r['ST']}" . (trim((string)$r['REM']) !== '' ? ', ' . trim((string)$r['REM']) : ''),
    ], multiRec(
        "SELECT TRIM(TRAN_ID) AS TRAN_ID, TO_CHAR(TRAN_DATE, 'DD-MM-YYYY') AS DT, TRIM(SITE_CODE_TO) AS ST, REMARKS AS REM
           FROM {$k['table']}
          WHERE SITE_CODE_FROM = :p_site AND TRAN_DATE BETWEEN TO_DATE(:p_from, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD')
          ORDER BY TRAN_ID DESC",
        [':p_site' => $ctx['site'], ':p_from' => $ctx['yearStart'], ':p_to' => $ctx['yearEnd']]
    ) ?: []);
}

/** An IBCA of the site (any year), or null. */
function eppIbcaRow(string $kind, string $tranId, string $site): ?array
{
    if ($tranId === '') {
        return null;
    }
    $k = eppIbcaCfg($kind);
    $r = multiRec(
        "SELECT TRIM(I.TRAN_ID) AS TRAN_ID, TO_CHAR(I.TRAN_DATE, 'YYYY-MM-DD') AS TRAN_DATE, TRIM(I.SITE_CODE_FROM) AS SITE_FROM,
                TRIM(I.SITE_CODE_TO) AS SITE_TO, TRIM(I.ACCT_CODE_IFR) AS ACCT_FROM, TRIM(I.CCTR_CODE_IFR) AS CCTR_FROM,
                TRIM(I.ACCT_CODE_ITO) AS ACCT_TO, TRIM(I.CCTR_CODE_ITO) AS CCTR_TO, " . eppObAmtSql('I.AMOUNT') . " AS AMOUNT,
                I.REMARKS, NVL(TRIM(I.CONFIRMED), 'N') AS STATUS,
                (SELECT COUNT(*) FROM {$k['det']} D WHERE D.TRAN_ID = I.TRAN_ID) AS LINES
           FROM {$k['table']} I
          WHERE I.TRAN_ID = :p_id AND I.SITE_CODE_FROM = :p_site",
        [':p_id' => $tranId, ':p_site' => $site]
    )[0] ?? null;
    return $r ?: null;
}

/** Whether an IBCA can be changed: New / awaiting authorization, dated in the EPP year. */
function eppIbcaEditable(array $ib, array $ctx): bool
{
    return in_array($ib['STATUS'], ['N', 'T'], true) && $ib['TRAN_DATE'] >= $ctx['yearStart'] && $ib['TRAN_DATE'] <= $ctx['yearEnd'];
}

/** Stops unless the IBCA may be changed (404 / 409 with the reason). */
function eppIbcaMustEdit(?array $ib, array $ctx): array
{
    if (!$ib) {
        apiResponse(false, "This IBCA isn't there any more. Please reload the page.", null, 404);
    }
    if (!in_array($ib['STATUS'], ['N', 'T'], true)) {
        $s = strtolower(EPP_IBCA_STATUS[$ib['STATUS']] ?? $ib['STATUS']);
        apiResponse(false, "IBCA {$ib['TRAN_ID']} is {$s} and can't be changed.", null, 409);
    }
    if (!eppIbcaEditable($ib, $ctx)) {
        apiResponse(false, "IBCA {$ib['TRAN_ID']} is dated in another year. Please choose that year to change it.", null, 409);
    }
    return $ib;
}

/**
 * A change was saved to an IBCA awaiting authorization: it goes back to New and its task is
 * closed (send it again afterwards). Doesn't commit.
 */
function eppIbcaChanged(string $kind, array $ib, string $empCode): void
{
    if ($ib['STATUS'] !== 'T') {
        return;
    }
    $k = eppIbcaCfg($kind);
    $b = [':p_id' => $ib['TRAN_ID']];
    eppTaskExec("UPDATE {$k['table']} SET CONFIRMED = 'N' WHERE TRAN_ID = :p_id AND CONFIRMED = 'T'", $b);
    eppTaskWithdraw($k['task'], $ib['TRAN_ID'], 'IBCA changed after it was sent', $empCode);
}

/** Site To: the other sites of the financial entity [{value, label}] ($keep: the IBCA's own). */
function eppIbcaSites(array $ctx, string $keep = ''): array
{
    $rows = multiRec(
        "SELECT TRIM(SITE_CODE) AS V, DESCR AS D FROM BCS_SITE
          WHERE (FIN_ENTITY = :p_fin AND SITE_CODE <> :p_site) OR TRIM(SITE_CODE) = :p_keep
          ORDER BY 1",
        [':p_fin' => $ctx['fin'], ':p_site' => $ctx['site'], ':p_keep' => $keep]
    ) ?: [];
    return array_map(fn($r) => ['value' => $r['V'], 'label' => $r['V'] . (trim((string)$r['D']) !== '' ? ' - ' . trim((string)$r['D']) : '')], $rows);
}

/**
 * The IBCA setup of this site to $siteTo (BCS_IBCA_PAY_CTRL, as both old pages):
 * {acctFrom, cctrFrom, acctTo, cctrTo} with names ("CODE - NAME"); null when there's none or
 * it lacks an account / cost centre.
 */
function eppIbcaCtrl(array $ctx, string $siteTo): ?array
{
    if ($siteTo === '') {
        return null;
    }
    $r = multiRec(
        "SELECT TRIM(C.ACCT_CODE_PAY) AS AF, AF.DESCR AS AFN, TRIM(C.CCTR_CODE_PAY) AS CF, CF.DESCR AS CFN,
                TRIM(C.ACCT_CODE_RCP) AS AT, AT.DESCR AS ATN, TRIM(C.CCTR_CODE_RCP) AS CT, CT.DESCR AS CTN
           FROM BCS_IBCA_PAY_CTRL C
           LEFT JOIN BCS_ACCOUNTS AF ON AF.ACCT_CODE = C.ACCT_CODE_PAY
           LEFT JOIN BCS_COSTCTR CF ON CF.CCTR_CODE = C.CCTR_CODE_PAY
           LEFT JOIN BCS_ACCOUNTS AT ON AT.ACCT_CODE = C.ACCT_CODE_RCP
           LEFT JOIN BCS_COSTCTR CT ON CT.CCTR_CODE = C.CCTR_CODE_RCP
          WHERE C.SITE_CODE_FROM = :p_from AND C.SITE_CODE_TO = :p_to AND ROWNUM = 1",
        [':p_from' => $ctx['site'], ':p_to' => $siteTo]
    )[0] ?? null;
    if (!$r || $r['AF'] === '' || $r['CF'] === '' || $r['AT'] === '' || $r['CT'] === '') {
        return null;
    }
    $n = fn($c, $d) => $c . (trim((string)$d) !== '' ? ' - ' . trim((string)$d) : '');
    return [
        'acctFrom' => $r['AF'], 'cctrFrom' => $r['CF'], 'acctTo' => $r['AT'], 'cctrTo' => $r['CT'],
        'acctFromName' => $n($r['AF'], $r['AFN']), 'cctrFromName' => $n($r['CF'], $r['CFN']),
        'acctToName' => $n($r['AT'], $r['ATN']), 'cctrToName' => $n($r['CT'], $r['CTN']),
    ];
}

/** "CODE - NAME" of an account / cost centre saved on an IBCA. */
function eppIbcaCodeName(string $table, string $col, string $code): string
{
    if ($code === '') {
        return '';
    }
    $d = trim((string)(multiRec("SELECT DESCR AS D FROM {$table} WHERE {$col} = :p_c", [':p_c' => $code])[0]['D'] ?? ''));
    return $code . ($d !== '' ? " - {$d}" : '');
}

/** Sundry types offered: Payable any but customer, Receivable customers only. */
function eppIbcaSundryTypes(string $kind): array
{
    $all = eppObSundryTypes();
    return array_values(array_filter($all, fn($o) => $kind === 'R' ? $o['value'] === 'C' : $o['value'] !== 'C'));
}

/**
 * The party's items the IBCA can carry (the details popup): open items of the site (something
 * left on them), and those already on this IBCA; not those on another IBCA not yet authorized.
 * [{id, refNo, ser, date, tot, adjusted, left, amount (on this IBCA, "" when not), debit}]
 *
 * Indexes used: BCS_MISC_PAYABLES (SITE_CODE, SUNDRY_TYPE, SUNDRY_CODE) / BCS_RECEIVABLES
 * (SITE_CODE, CUST_CODE); the detail tables only by TRAN_ID (their key starts with it), so the
 * items held by other pending IBCAs are read once, from those IBCAs.
 */
function eppIbcaOpenItems(string $kind, string $tranId, string $type, string $code, array $ctx): array
{
    $k = eppIbcaCfg($kind);
    $b = [':p_site' => $ctx['site'], ':p_code' => $code, ':p_tran' => $tranId];
    $mine = "SELECT REF_NO, REF_SER, SUM(TOT_AMT) AS AMT FROM {$k['det']} WHERE TRAN_ID = :p_tran"
        . ($kind === 'R' ? " AND CUST_CODE = :p_code" : '') . " GROUP BY REF_NO, REF_SER";
    if ($kind === 'P') {
        $b[':p_type'] = $type;
        $sql = "SELECT TO_CHAR(P.ID) AS ID, P.REF_NO AS REF_RAW, TRIM(P.REF_NO) AS REF_NO, TRIM(P.TRAN_SER) AS SER, TO_CHAR(P.REF_DATE, 'DD-MM-YYYY') AS DT,
                       " . eppObAmtSql('P.TOT_AMT') . " AS TOT, " . eppObAmtSql('NVL(P.ADJ_AMT, 0)') . " AS ADJ,
                       CASE WHEN M.REF_NO IS NULL THEN NULL ELSE " . eppObAmtSql('M.AMT') . " END AS MINE,
                       CASE WHEN P.REF_SER_ORG IN (" . eppIbcaDebitsSql($kind) . ") THEN 1 ELSE 0 END AS DEBIT
                  FROM BCS_MISC_PAYABLES P
                  LEFT JOIN ({$mine}) M ON M.REF_NO = P.REF_NO AND M.REF_SER = P.TRAN_SER
                 WHERE P.SITE_CODE = :p_site AND P.SUNDRY_CODE = :p_code AND NVL(P.SUNDRY_TYPE, :p_type) = :p_type
                   AND ((ROUND(ABS(P.TOT_AMT), 2) > ROUND(ABS(NVL(P.ADJ_AMT, 0)), 2) AND P.TOT_AMT <> 0) OR M.REF_NO IS NOT NULL)
                 ORDER BY P.REF_DATE, P.ID";
    } else {
        $sql = "SELECT TO_CHAR(R.ID) AS ID, R.REF_NO AS REF_RAW, TRIM(R.REF_NO) AS REF_NO, TRIM(R.TRAN_SER) AS SER, TO_CHAR(R.REF_DATE, 'DD-MM-YYYY') AS DT,
                       " . eppObAmtSql('R.TOT_AMT') . " AS TOT, " . eppObAmtSql('NVL(R.ADJ_AMT, 0)') . " AS ADJ,
                       CASE WHEN M.REF_NO IS NULL THEN NULL ELSE " . eppObAmtSql('M.AMT') . " END AS MINE,
                       CASE WHEN R.REF_SER_ORG IN (" . eppIbcaDebitsSql($kind) . ") THEN 1 ELSE 0 END AS DEBIT
                  FROM BCS_RECEIVABLES R
                  LEFT JOIN ({$mine}) M ON M.REF_NO = R.REF_NO AND M.REF_SER = R.TRAN_SER
                 WHERE R.SITE_CODE = :p_site AND R.CUST_CODE = :p_code AND NVL(R.TRAN_SER, ' ') <> 'R-IBCA'
                   AND ((ROUND(ABS(R.TOT_AMT), 2) > ROUND(ABS(NVL(R.ADJ_AMT, 0)), 2) AND R.TOT_AMT <> 0) OR M.REF_NO IS NOT NULL)
                 ORDER BY R.REF_DATE, R.ID";
    }
    $rows = multiRec($sql, $b) ?: [];
    if (!$rows) {
        return [];
    }

    // Items held by the site's other IBCAs not yet authorized (as the old page's per-item check).
    $held = [];
    $hb = [':p_site' => $ctx['site'], ':p_tran' => $tranId] + ($kind === 'R' ? [':p_code' => $code] : []);
    foreach (multiRec(
        "SELECT TRIM(D.REF_NO) AS REF_NO, TRIM(D.REF_SER) AS SER
           FROM {$k['table']} I JOIN {$k['det']} D ON D.TRAN_ID = I.TRAN_ID
          WHERE I.SITE_CODE_FROM = :p_site AND NVL(I.CONFIRMED, 'N') <> 'Y' AND I.TRAN_ID <> :p_tran"
            . ($kind === 'R' ? " AND D.CUST_CODE = :p_code" : ''),
        $hb
    ) ?: [] as $h) {
        $held["{$h['REF_NO']}|{$h['SER']}"] = true;
    }

    $out = [];
    foreach ($rows as $r) {
        $isMine = $r['MINE'] !== null && $r['MINE'] !== '';
        if (!$isMine && isset($held["{$r['REF_NO']}|{$r['SER']}"])) {
            continue;
        }
        $out[] = [
            'id' => $r['ID'], 'refNo' => $r['REF_NO'], 'refRaw' => (string)$r['REF_RAW'], 'ser' => $r['SER'], 'date' => (string)$r['DT'], 'tot' => $r['TOT'],
            'adjusted' => $r['ADJ'], 'left' => eppObSub($r['TOT'], $r['ADJ']), 'amount' => $isMine ? (string)$r['MINE'] : '',
            'debit' => (string)$r['DEBIT'] === '1',
        ];
    }
    return $out;
}

/**
 * The IBCA's lines, by party: [{id, type, code, party, refNo, ser, date, tot, adjusted, credit,
 * debit}] with the party's net (credits - debits for payables, debits - credits for receivables).
 */
function eppIbcaLines(string $kind, string $tranId): array
{
    if ($kind === 'P') {
        $rows = multiRec(
            "SELECT TO_CHAR(D.ID) AS ID, TRIM(D.SUNDRY_TYPE) AS SUNDRY_TYPE, TRIM(D.SUNDRY_CODE) AS SUNDRY_CODE, " . eppVchPartySql('D') . " AS PARTY,
                    TRIM(D.REF_NO) AS REF_NO, TRIM(D.REF_SER) AS SER, TO_CHAR(NVL(P.REF_DATE, D.REF_DATE), 'DD-MM-YYYY') AS DT,
                    " . eppObAmtSql('P.TOT_AMT') . " AS TOT, " . eppObAmtSql('P.ADJ_AMT') . " AS ADJ, " . eppObAmtSql('D.TOT_AMT') . " AS AMT,
                    NVL(TRIM(D.REF_TYPE), 'C') AS RT
               FROM BCS_PAY_IBCA_DET D
               LEFT JOIN BCS_MISC_PAYABLES P ON P.REF_NO = D.REF_NO AND P.TRAN_SER = D.REF_SER AND TO_CHAR(P.ID) = D.ENTRY_BATCH_NO
               " . eppVchPartyJoins('D') . "
              WHERE D.TRAN_ID = :p_id
              ORDER BY D.SUNDRY_TYPE, D.SUNDRY_CODE, D.REF_DATE, D.ID",
            [':p_id' => $tranId]
        ) ?: [];
    } else {
        $rows = multiRec(
            "SELECT TO_CHAR(X.ID) AS ID, X.SUNDRY_TYPE, X.SUNDRY_CODE, " . eppVchPartySql('X') . " AS PARTY, X.REF_NO, X.SER, X.DT,
                    X.TOT, X.ADJ, X.AMT, X.RT
               FROM (SELECT D.ID, 'C' AS SUNDRY_TYPE, TRIM(D.CUST_CODE) AS SUNDRY_CODE, TRIM(D.REF_NO) AS REF_NO, TRIM(D.REF_SER) AS SER,
                            TO_CHAR(NVL(R.REF_DATE, D.REF_DATE), 'DD-MM-YYYY') AS DT, D.REF_DATE AS RD,
                            " . eppObAmtSql('R.TOT_AMT') . " AS TOT, " . eppObAmtSql('R.ADJ_AMT') . " AS ADJ, " . eppObAmtSql('D.TOT_AMT') . " AS AMT,
                            NVL(TRIM(D.REF_TYPE), 'C') AS RT
                       FROM BCS_RCP_IBCA_DET D
                       JOIN BCS_RCP_IBCA I ON I.TRAN_ID = D.TRAN_ID
                       LEFT JOIN BCS_RECEIVABLES R ON R.REF_NO = D.REF_NO AND R.TRAN_SER = D.REF_SER AND R.SITE_CODE = I.SITE_CODE_FROM
                                                  AND R.CUST_CODE = D.CUST_CODE
                      WHERE D.TRAN_ID = :p_id) X
               " . eppVchPartyJoins('X') . "
              ORDER BY X.SUNDRY_CODE, X.RD, X.ID",
            [':p_id' => $tranId]
        ) ?: [];
    }
    $plus = eppIbcaCfg($kind)['plus'];
    $net = [];
    foreach ($rows as $r) {
        $key = "{$r['SUNDRY_TYPE']}|{$r['SUNDRY_CODE']}";
        $net[$key] = eppObSub($net[$key] ?? '0.000', ($r['RT'] === $plus ? '-' : '') . $r['AMT']);
    }
    return array_map(function ($r) use ($net) {
        $key = "{$r['SUNDRY_TYPE']}|{$r['SUNDRY_CODE']}";
        return [
            'id' => $r['ID'], 'type' => $r['SUNDRY_TYPE'], 'code' => $r['SUNDRY_CODE'], 'party' => trim((string)$r['PARTY']),
            'partyKey' => $key, 'partyNet' => $net[$key], 'refNo' => $r['REF_NO'], 'ser' => $r['SER'], 'date' => (string)$r['DT'],
            'tot' => (string)($r['TOT'] ?? ''), 'adjusted' => (string)($r['ADJ'] ?? ''),
            'credit' => $r['RT'] === 'C' ? $r['AMT'] : '0.000', 'debit' => $r['RT'] === 'C' ? '0.000' : $r['AMT'],
        ];
    }, $rows);
}

/** Sets the IBCA's amount to the total of its lines (payable C - D, receivable D - C). Doesn't commit. */
function eppIbcaRetotal(string $kind, string $tranId): void
{
    $k = eppIbcaCfg($kind);
    $minus = $k['plus'] === 'C' ? 'D' : 'C';
    $b = [':p_id' => $tranId];
    eppTaskExec(
        "UPDATE {$k['table']}
            SET AMOUNT = (SELECT NVL(SUM(CASE WHEN NVL(D.REF_TYPE, 'C') = '{$minus}' THEN -D.TOT_AMT ELSE D.TOT_AMT END), 0)
                            FROM {$k['det']} D WHERE D.TRAN_ID = :p_id)
          WHERE TRAN_ID = :p_id",
        $b
    );
}

/** An IBCA as the page shows it; null when it isn't the site's. */
function eppIbcaView(string $kind, string $tranId, array $ctx, string $access): ?array
{
    $ib = eppIbcaRow($kind, $tranId, $ctx['site']);
    if (!$ib) {
        return null;
    }
    $editable = $access === 'edit' && eppIbcaEditable($ib, $ctx);
    $lines = eppIbcaLines($kind, $ib['TRAN_ID']);
    return [
        'id' => $ib['TRAN_ID'], 'date' => $ib['TRAN_DATE'], 'siteFrom' => $ib['SITE_FROM'], 'siteTo' => $ib['SITE_TO'],
        'acctFrom' => $ib['ACCT_FROM'], 'cctrFrom' => $ib['CCTR_FROM'], 'acctTo' => $ib['ACCT_TO'], 'cctrTo' => $ib['CCTR_TO'],
        'acctFromName' => eppIbcaCodeName('BCS_ACCOUNTS', 'ACCT_CODE', $ib['ACCT_FROM']),
        'cctrFromName' => eppIbcaCodeName('BCS_COSTCTR', 'CCTR_CODE', $ib['CCTR_FROM']),
        'acctToName' => eppIbcaCodeName('BCS_ACCOUNTS', 'ACCT_CODE', $ib['ACCT_TO']),
        'cctrToName' => eppIbcaCodeName('BCS_COSTCTR', 'CCTR_CODE', $ib['CCTR_TO']),
        'amount' => $ib['AMOUNT'], 'remarks' => trim((string)$ib['REMARKS']), 'status' => $ib['STATUS'],
        'statusText' => EPP_IBCA_STATUS[$ib['STATUS']] ?? $ib['STATUS'], 'confirmed' => $ib['STATUS'] === 'Y', 'editable' => $editable,
        'canSend' => $editable && $ib['STATUS'] === 'N' && $lines, 'lines' => $lines,
    ];
}

/** The page's data: {context, access, ibcas, sites, sundryTypes[, ibca]}. */
function eppIbcaPage(string $kind, array $ctx, string $access, string $tranId = ''): array
{
    $view = $tranId !== '' ? eppIbcaView($kind, $tranId, $ctx, $access) : null;
    $out = [
        'context' => eppVchContextOut($ctx), 'access' => $access, 'ibcas' => eppIbcaList($kind, $ctx),
        'sites' => eppIbcaSites($ctx, $view['siteTo'] ?? ''), 'sundryTypes' => eppIbcaSundryTypes($kind),
    ];
    if ($tranId !== '') {
        $out['ibca'] = $view;
    }
    return $out;
}
