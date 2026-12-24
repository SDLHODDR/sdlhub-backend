<?php
/*
 * Voucher > Netting of Journal Voucher (old journal_knowking.php / journal_knowking_details.php /
 * journal_knowking_sv.php): a journal voucher (BCS_JOURNAL, JV_TYPE 'K') that nets a party's
 * open items (bills against advances / debit notes, invoices against credit notes...) or two
 * parties' items against each other (BCS_JOURNAL_ADJ).
 *
 *   Head: date, remarks, document, Sundry From (S C E T X) and Sundry To (G = General Ledger,
 *   S C E T). Side 1 (TAB_FLAG 1) is the From party's items; side 2 (TAB_FLAG 2) the To party's,
 *   or General Ledger lines (account, cost centre, amount, debit / credit). With the same party
 *   both ways there is one side.
 *   Items of a side: the party's open payables (BCS_MISC_PAYABLES) or, for a customer, the open
 *   receivables of the customer and the customers of its report group at the site
 *   (BCS_RECEIVABLES), up to the end of the EPP year, of the series the old page listed. A
 *   payable bill (credit) is debited, an advance / debit note credited; for a customer the other
 *   way round.
 *   Dr / Cr: the lines' sums with the rounding (positive: debit, negative: credit).
 *   Send for Authorization (lines there, Dr = Cr): raises "jv_netting", STATUS T. Authorizing
 *   (STATUS C, CONFIRMED Y), the posting (bcs_gentran) and the items' adjusted amounts are done
 *   in the old EPP.
 *
 * Changes to the old page:
 *   - an authorized voucher can't be changed; one awaiting authorization goes back to New when
 *     changed, and its task is closed;
 *   - the date must be within the EPP year; amounts keep the item's sign and are at most what is
 *     left on it (the old check let a negative item take more); the rounding needs its account;
 *   - a payable item must be of the side's sundry type too (the old list went by code only);
 *   - an item also on another voucher not yet authorized is marked (not hidden: old drafts hold
 *     many items);
 *   - the document is kept on this server (uploads/epp/jv), as the Journal Voucher.
 */

require_once __DIR__ . "/voucherCommon.php";

const EPP_NJ_PROC = 'journal_knowking.php';
const EPP_NJ_NAME = 'Netting of Journal Voucher';
const EPP_NJ_TASK = 'jv_netting';
const EPP_NJ_FROM = ['S', 'C', 'E', 'T', 'X'];
const EPP_NJ_TO = ['S', 'C', 'E', 'T'];
const EPP_NJ_STATUS = ['N' => 'New', '' => 'New', 'T' => 'Awaiting Authorization', 'C' => 'Authorized', 'O' => 'Closed'];
// The series listed per sundry type: credit items (bills...) and debit items (advances, debit notes...), as the old page.
const EPP_NJ_SERIES = [
    'S' => ['CR' => ['VOUCH', 'P-IBCA', 'CRNPAY', 'M-VOUC', 'MDRCRC', 'R-ADV'], 'DR' => ['DRNPAY', 'P-ADV', 'M-ADV', 'MDRCRD']],
    'T' => ['CR' => ['VOUCH', 'P-IBCA', 'CRNPAY', 'M-VOUC', 'MDRCRC'], 'DR' => ['DRNPAY', 'P-ADV', 'M-ADV', 'MDRCRD']],
    'X' => ['CR' => ['VOUCH', 'P-IBCA', 'CRNPAY', 'M-VOUC', 'MDRCRC'], 'DR' => ['DRNPAY', 'P-ADV', 'M-ADV', 'MDRCRD']],
    'E' => ['CR' => ['P-IBCA', 'M-VOUC', 'P-VOUC'], 'DR' => ['M-ADV']],
    'C' => ['CR' => ['S-INV', 'R-IBCA', 'DRNPAY', 'MDRCRD'], 'DR' => ['CRNRCP', 'R-ADV', 'MDRCRC']],
];

/** 'edit' (the screen is in the user's menu) or 'view' (an authorizer of its task); stops otherwise. */
function eppNjAccess(string $empCode, bool $needEdit = false): string
{
    return eppItemAccess($empCode, EPP_NJ_PROC, EPP_NJ_NAME, EPP_NJ_TASK, $needEdit);
}

/** An amount with up to 3 decimals ("" = 0): "1234.500"; negative only when $negative. */
function eppNjAmt(array &$errors, string $field, $value, string $label, bool $negative = false): string
{
    $text = str_replace(',', '', trim((string)$value));
    if ($text === '') {
        $text = '0';
    }
    if (!preg_match('/^(-?)(\d*)(?:\.(\d*))?$/', $text, $m) || ($m[2] === '' && ($m[3] ?? '') === '')) {
        $errors[$field] = "Please enter the {$label} as a number.";
        return '0.000';
    }
    if ($m[1] === '-' && !$negative) {
        $errors[$field] = ucfirst($label) . " can't be negative.";
    } elseif (strlen($m[3] ?? '') > 3) {
        $errors[$field] = ucfirst($label) . " can have at most 3 decimals.";
    } elseif (strlen(ltrim($m[2], '0')) > 14) {
        $errors[$field] = ucfirst($label) . " is too large.";
    }
    $out = (ltrim($m[2], '0') ?: '0') . '.' . str_pad(substr($m[3] ?? '', 0, 3), 3, '0');
    return ($m[1] === '-' && $out !== '0.000' ? '-' : '') . $out;
}

/** SQL of a 3-decimal amount column as text ("-364.500"). */
function eppNjAmtSql(string $col): string
{
    return "TO_CHAR(NVL({$col}, 0), 'FM99999999999999999990.000', 'NLS_NUMERIC_CHARACTERS=''.,''')";
}

/** The sundry types offered: [{value, label}] of $codes ('G' = General Ledger). */
function eppNjTypes(array $codes): array
{
    $all = array_column(eppObSundryTypes(), 'label', 'value');
    $out = in_array('G', $codes, true) ? [['value' => 'G', 'label' => 'General Ledger']] : [];
    foreach ($codes as $c) {
        if ($c !== 'G') {
            $out[] = ['value' => $c, 'label' => $all[$c] ?? $c];
        }
    }
    return $out;
}

/** The site's netting vouchers of the year for the picker: [{value, label}], newest first. */
function eppNjList(array $ctx): array
{
    return array_map(fn($r) => [
        'value' => $r['TRAN_ID'],
        'label' => $r['TRAN_ID'] . ' - ' . $r['DT'] . (trim((string)$r['REMARKS']) !== '' ? ', ' . trim((string)$r['REMARKS']) : ''),
    ], multiRec(
        "SELECT TRIM(TRAN_ID) AS TRAN_ID, TO_CHAR(TRAN_DATE, 'DD-MM-YYYY') AS DT, REMARKS FROM BCS_JOURNAL
          WHERE SITE_CODE = :p_site AND JV_TYPE = 'K'
            AND TRAN_DATE BETWEEN TO_DATE(:p_from, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD')
          ORDER BY TRAN_ID DESC",
        [':p_site' => $ctx['site'], ':p_from' => $ctx['yearStart'], ':p_to' => $ctx['yearEnd']]
    ) ?: []);
}

/** A netting voucher of the site (raw columns), or null. */
function eppNjRow(string $tranId, string $site): ?array
{
    if ($tranId === '') {
        return null;
    }
    return multiRec(
        "SELECT TRIM(TRAN_ID) AS TRAN_ID, TO_CHAR(TRAN_DATE, 'YYYY-MM-DD') AS TRAN_DATE, REMARKS, TRIM(STATUS) AS STATUS,
                TRIM(CONFIRMED) AS CONFIRMED, TRAN_DOC_URL, TRIM(SUNDRY_TYPE_FROM) AS TF, TRIM(SUNDRY_CODE_FROM) AS CF,
                TRIM(SUNDRY_TYPE_TO) AS TT, TRIM(SUNDRY_CODE_TO) AS CT, TRIM(ACCT_CODE_RND) AS RND_ACCT,
                " . eppNjAmtSql('RND_AMT') . " AS RND, " . eppNjAmtSql('DR_AMT') . " AS DR, " . eppNjAmtSql('CR_AMT') . " AS CR
           FROM BCS_JOURNAL
          WHERE TRAN_ID = :p_id AND SITE_CODE = :p_site AND JV_TYPE = 'K'",
        [':p_id' => $tranId, ':p_site' => $site]
    )[0] ?? null;
}

/** Whether a voucher (eppNjRow) may still be changed: New, or awaiting authorization; not confirmed. */
function eppNjEditable(array $jv): bool
{
    return in_array((string)$jv['STATUS'], ['', 'N', 'T'], true) && (string)$jv['CONFIRMED'] !== 'Y';
}

/** Whether the voucher is dated in the EPP year chosen (others open read-only). */
function eppNjInYear(array $jv, array $ctx): bool
{
    return $jv['TRAN_DATE'] >= $ctx['yearStart'] && $jv['TRAN_DATE'] <= $ctx['yearEnd'];
}

/** The voucher's sides: [{tab, type, code}]; side 2 is left out with the same party both ways. */
function eppNjSides(array $jv): array
{
    $sides = [['tab' => '1', 'type' => $jv['TF'], 'code' => $jv['CF']]];
    if (!($jv['TF'] === $jv['TT'] && $jv['CF'] === $jv['CT'])) {
        $sides[] = ['tab' => '2', 'type' => $jv['TT'], 'code' => $jv['TT'] === 'G' ? '' : $jv['CT']];
    }
    return $sides;
}

/** The side of the voucher for a tab ('1' | '2'), or null. */
function eppNjSide(array $jv, string $tab): ?array
{
    foreach (eppNjSides($jv) as $s) {
        if ($s['tab'] === $tab) {
            return $s;
        }
    }
    return null;
}

/** Quoted series for SQL IN (constants only). */
function eppNjSerSql(array $series): string
{
    return implode(', ', array_map(fn($s) => "'" . $s . "'", $series));
}

/**
 * A side's open items for the details popup: [{id, ser, refNo, date, tot, adjusted, left, side
 * (CR | DR), drcr (D | C: as saved), amount (on this voucher's side, "" when not), held (other
 * vouchers not authorized it is on)}].
 */
function eppNjOpenItems(array $jv, array $side, array $ctx): array
{
    $type = $side['type'];
    $s = EPP_NJ_SERIES[$type] ?? null;
    if (!$s || $side['code'] === '') {
        return [];
    }
    $b = [':p_site' => $ctx['site'], ':p_code' => $side['code'], ':p_to' => $ctx['yearEnd'], ':p_tran' => $jv['TRAN_ID'], ':p_tab' => $side['tab']];
    $all = eppNjSerSql(array_merge($s['CR'], $s['DR']));
    $mine = "SELECT VOUCH_NO, SUM(PAY_AMT) AS AMT FROM BCS_JOURNAL_ADJ WHERE TRAN_ID = :p_tran AND TAB_FLAG = :p_tab GROUP BY VOUCH_NO";
    if ($type === 'C') {
        // The customer and the customers of its report group at the site (as the old page).
        $sql = "SELECT TRIM(R.TRAN_ID) AS ID, TRIM(R.TRAN_SER) AS SER, TRIM(R.REF_SER_ORG) AS ORG, TRIM(R.REF_NO) AS BILL,
                       TO_CHAR(R.TRAN_DATE, 'DD-MM-YYYY') AS DT, " . eppNjAmtSql('R.TOT_AMT') . " AS TOT,
                       " . eppNjAmtSql('R.ADJ_AMT') . " AS ADJ, CASE WHEN M.VOUCH_NO IS NULL THEN NULL ELSE " . eppNjAmtSql('M.AMT') . " END AS MINE,
                       TRIM(R.CUST_CODE) AS PARTY
                  FROM BCS_RECEIVABLES R
                  LEFT JOIN ({$mine}) M ON M.VOUCH_NO = R.TRAN_ID
                 WHERE R.SITE_CODE = :p_site AND R.TRAN_DATE < TO_DATE(:p_to, 'YYYY-MM-DD') + 1
                   AND R.CUST_CODE IN (SELECT CUST_CODE FROM BCS_SITE_CUSTOMER WHERE SITE_CODE = :p_site AND CUST_CODE = :p_code
                                       UNION
                                       SELECT G.CUST_CODE FROM BCS_SITE_CUSTOMER G
                                        WHERE G.SITE_CODE = :p_site AND G.REPT_GRP IN (SELECT REPT_GRP FROM BCS_SITE_CUSTOMER
                                                                                        WHERE SITE_CODE = :p_site AND CUST_CODE = :p_code))
                   AND R.REF_SER_ORG IN ({$all}) AND TRUNC(R.TOT_AMT, 3) <> NVL(TRUNC(R.ADJ_AMT, 3), 0)
                 ORDER BY R.TRAN_SER, R.TRAN_DATE, R.TRAN_ID";
    } else {
        $b[':p_type'] = $type;
        $bill = $type === 'X' ? "NVL(TRIM(P.BILL_NO), TRIM(P.REF_NO))" : "TRIM(P.BILL_NO)";
        $date = $type === 'X' ? "NVL(P.BILL_DATE, P.REF_DATE)" : "P.BILL_DATE";
        $sql = "SELECT TRIM(P.TRAN_ID) AS ID, TRIM(P.TRAN_SER) AS SER, TRIM(P.REF_SER_ORG) AS ORG, {$bill} AS BILL,
                       TO_CHAR(NVL({$date}, P.TRAN_DATE), 'DD-MM-YYYY') AS DT, " . eppNjAmtSql('P.TOT_AMT') . " AS TOT,
                       " . eppNjAmtSql('P.ADJ_AMT') . " AS ADJ, CASE WHEN M.VOUCH_NO IS NULL THEN NULL ELSE " . eppNjAmtSql('M.AMT') . " END AS MINE,
                       TRIM(P.SUNDRY_CODE) AS PARTY
                  FROM BCS_MISC_PAYABLES P
                  LEFT JOIN ({$mine}) M ON M.VOUCH_NO = P.TRAN_ID
                 WHERE P.SITE_CODE = :p_site AND P.SUNDRY_TYPE = :p_type AND P.SUNDRY_CODE = :p_code
                   AND P.TRAN_DATE < TO_DATE(:p_to, 'YYYY-MM-DD') + 1
                   AND P.REF_SER_ORG IN ({$all}) AND TRUNC(P.TOT_AMT, 3) <> NVL(TRUNC(P.ADJ_AMT, 3), 0)
                 ORDER BY P.TRAN_SER, P.TRAN_ID";
    }
    $rows = multiRec($sql, $b) ?: [];
    if (!$rows) {
        return [];
    }

    // Items also on the site's other netting vouchers not authorized yet.
    $held = [];
    foreach (multiRec(
        "SELECT TRIM(A.VOUCH_NO) AS V, TRIM(J.TRAN_ID) AS J FROM BCS_JOURNAL_ADJ A JOIN BCS_JOURNAL J ON J.TRAN_ID = A.TRAN_ID
          WHERE J.JV_TYPE = 'K' AND J.SITE_CODE = :p_site AND NVL(J.CONFIRMED, 'N') <> 'Y' AND NVL(J.STATUS, 'N') IN ('N', 'T')
            AND J.TRAN_ID <> :p_tran AND A.SUNDRY_TYPE <> 'G'",
        [':p_site' => $ctx['site'], ':p_tran' => $jv['TRAN_ID']]
    ) ?: [] as $h) {
        $held[$h['V']][$h['J']] = true;
    }

    $credit = $s['CR'];
    return array_map(function ($r) use ($type, $credit, $held) {
        $side = in_array($r['ORG'], $credit, true) ? 'CR' : 'DR';
        // Payables: a bill is debited to net it off; receivables: an invoice is credited.
        $drcr = $type === 'C' ? ($side === 'CR' ? 'C' : 'D') : ($side === 'CR' ? 'D' : 'C');
        $isMine = $r['MINE'] !== null && $r['MINE'] !== '';
        return [
            'id' => $r['ID'], 'ser' => $r['SER'], 'refNo' => (string)$r['BILL'], 'date' => (string)$r['DT'], 'party' => (string)$r['PARTY'],
            'tot' => $r['TOT'], 'adjusted' => $r['ADJ'], 'left' => eppObSub($r['TOT'], $r['ADJ']), 'side' => $side, 'drcr' => $drcr,
            'amount' => $isMine ? (string)$r['MINE'] : '', 'held' => array_keys($held[$r['ID']] ?? []),
        ];
    }, $rows);
}

/** The voucher's lines as the page shows them. */
function eppNjLines(string $tranId): array
{
    return array_map(fn($r) => [
        'id' => $r['ID'], 'tab' => (string)$r['TAB'], 'type' => $r['TYPE'], 'code' => (string)$r['CODE'],
        'party' => $r['TYPE'] === 'G' ? 'General Ledger' : trim((string)$r['PARTY']), 'itemParty' => trim((string)$r['ITEM_PARTY']),
        'acct' => (string)$r['ACCT'], 'acctName' => trim((string)$r['ACCT_NAME']), 'cctr' => (string)$r['CCTR'],
        'cctrName' => trim((string)$r['CCTR_NAME']), 'vouchNo' => $r['VOUCH_NO'], 'ser' => $r['SER'],
        'refNo' => (string)$r['REF_NO'], 'billNo' => (string)$r['BILL_NO'], 'drcr' => $r['DRCR'], 'amount' => $r['AMT'],
    ], multiRec(
        "SELECT TO_CHAR(D.ID) AS ID, TRIM(D.TAB_FLAG) AS TAB, TRIM(D.SUNDRY_TYPE) AS TYPE, TRIM(D.SUNDRY_CODE) AS CODE,
                " . eppVchPartySql('D') . " AS PARTY, TRIM(NVL(P.SUNDRY_CODE, R.CUST_CODE)) AS ITEM_PARTY,
                TRIM(D.ACCT_CODE_AP) AS ACCT, A.DESCR AS ACCT_NAME, TRIM(D.CCTR_CODE_AP) AS CCTR, C.DESCR AS CCTR_NAME,
                TRIM(D.VOUCH_NO) AS VOUCH_NO, TRIM(D.TRAN_SER) AS SER, TRIM(NVL(P.REF_NO, R.REF_NO)) AS REF_NO,
                TRIM(NVL(P.BILL_NO, R.REF_NO)) AS BILL_NO, TRIM(D.DRCR_FLAG) AS DRCR, " . eppNjAmtSql('D.PAY_AMT') . " AS AMT
           FROM BCS_JOURNAL_ADJ D
           LEFT JOIN BCS_MISC_PAYABLES P ON D.SUNDRY_TYPE NOT IN ('C', 'G') AND P.TRAN_ID = D.VOUCH_NO
           LEFT JOIN BCS_RECEIVABLES R ON D.SUNDRY_TYPE = 'C' AND R.TRAN_ID = D.VOUCH_NO
           LEFT JOIN BCS_ACCOUNTS A ON TRIM(A.ACCT_CODE) = TRIM(D.ACCT_CODE_AP)
           LEFT JOIN BCS_COSTCTR C ON TRIM(C.CCTR_CODE) = TRIM(D.CCTR_CODE_AP)
           " . eppVchPartyJoins('D') . "
          WHERE D.TRAN_ID = :p_id
          ORDER BY D.TAB_FLAG, D.DRCR_FLAG DESC, D.ID",
        [':p_id' => $tranId]
    ) ?: []);
}

/** Sets the voucher's Dr / Cr: the lines' sums with the rounding (old update_jv). Doesn't commit. */
function eppNjRetotal(string $tranId, string $by): void
{
    $b = [':p_id' => $tranId, ':p_by' => $by];
    eppTaskExec(
        "UPDATE BCS_JOURNAL J
            SET DR_AMT = NVL((SELECT SUM(NVL(PAY_AMT, 0)) FROM BCS_JOURNAL_ADJ A WHERE A.TRAN_ID = J.TRAN_ID AND A.DRCR_FLAG = 'D'), 0)
                         + GREATEST(NVL(J.RND_AMT, 0), 0),
                CR_AMT = NVL((SELECT SUM(NVL(PAY_AMT, 0)) FROM BCS_JOURNAL_ADJ A WHERE A.TRAN_ID = J.TRAN_ID AND A.DRCR_FLAG = 'C'), 0)
                         + ABS(LEAST(NVL(J.RND_AMT, 0), 0)),
                CHG_DATE = SYSDATE, CHG_USER = :p_by
          WHERE J.TRAN_ID = :p_id",
        $b
    );
}

/**
 * Locks a voucher for a change and checks it may still be changed: the voucher (eppNjRow).
 * One awaiting authorization goes back to New and its task is closed ($reopen), or is refused.
 */
function eppNjLockForChange(string $tranId, array $ctx, string $empCode, bool $reopen = true): array
{
    $jv = eppNjRow($tranId, $ctx['site']);
    if (!$jv) {
        apiResponse(false, "This voucher isn't there any more. Please reload the page.", null, 404);
    }
    $b = [':p_id' => $jv['TRAN_ID'], ':p_site' => $ctx['site']];
    $locked = eppTaskExec(
        "UPDATE BCS_JOURNAL SET STATUS = STATUS
          WHERE TRAN_ID = :p_id AND SITE_CODE = :p_site AND JV_TYPE = 'K' AND NVL(STATUS, 'N') IN ('N', 'T') AND NVL(CONFIRMED, 'N') <> 'Y'",
        $b
    );
    $jv = eppNjRow($tranId, $ctx['site']);
    if ($locked !== 1 || !$jv || !eppNjEditable($jv)) {
        eppTsRollback();
        apiResponse(false, "Voucher {$tranId} is " . strtolower(EPP_NJ_STATUS[(string)($jv['STATUS'] ?? '')] ?? 'closed') . " and can't be changed.", null, 409);
    }
    if (!eppNjInYear($jv, $ctx)) {
        eppTsRollback();
        apiResponse(false, "Voucher {$tranId} is dated in another year. Please choose that year to change it.", null, 409);
    }
    if ($jv['STATUS'] === 'T' && !$reopen) {
        eppTsRollback();
        apiResponse(false, "Voucher {$jv['TRAN_ID']} was already sent for authorization.", null, 409);
    }
    if ($jv['STATUS'] === 'T') {
        eppTaskWithdraw(EPP_NJ_TASK, $jv['TRAN_ID'], 'Voucher changed after it was sent', $empCode);
        $sb = [':p_id' => $jv['TRAN_ID']];
        eppTaskExec("UPDATE BCS_JOURNAL SET STATUS = 'N' WHERE TRAN_ID = :p_id", $sb);
        $jv['STATUS'] = 'N';
    }
    return $jv;
}

/** "CODE - NAME" of a party (the code when unknown). */
function eppNjPartyName(string $type, string $code): string
{
    if ($type === 'G') {
        return 'General Ledger';
    }
    if ($code === '') {
        return '';
    }
    $r = multiRec(
        "SELECT " . eppVchPartySql('X') . " AS N FROM (SELECT :p_type AS SUNDRY_TYPE, :p_code AS SUNDRY_CODE FROM DUAL) X " . eppVchPartyJoins('X'),
        [':p_type' => $type, ':p_code' => $code]
    )[0]['N'] ?? '';
    return trim((string)$r) ?: $code;
}

/** A voucher as the page shows it, with its sides and lines; null when it isn't the site's. */
function eppNjView(string $tranId, array $ctx, string $access): ?array
{
    $jv = eppNjRow($tranId, $ctx['site']);
    if (!$jv) {
        return null;
    }
    $lines = eppNjLines($jv['TRAN_ID']);
    $editable = $access === 'edit' && eppNjEditable($jv) && eppNjInYear($jv, $ctx);
    $status = (string)$jv['STATUS'];
    // The lines' sums with the rounding (the saved Dr / Cr can be 0 on vouchers made elsewhere).
    $dr = '0.000';
    $cr = '0.000';
    foreach ($lines as $l) {
        if ($l['drcr'] === 'D') {
            $dr = eppObSub($dr, '-' . $l['amount']);
        } else {
            $cr = eppObSub($cr, '-' . $l['amount']);
        }
    }
    if (str_starts_with($jv['RND'], '-')) {
        $cr = eppObSub($cr, $jv['RND']);
    } else {
        $dr = eppObSub($dr, '-' . $jv['RND']);
    }
    $balanced = eppObSub($dr, $cr) === '0.000';
    return [
        'id' => $jv['TRAN_ID'], 'date' => $jv['TRAN_DATE'], 'remarks' => trim((string)$jv['REMARKS']),
        'typeFrom' => $jv['TF'], 'codeFrom' => (string)$jv['CF'], 'typeTo' => $jv['TT'], 'codeTo' => (string)$jv['CT'],
        'nameFrom' => eppNjPartyName((string)$jv['TF'], (string)$jv['CF']), 'nameTo' => eppNjPartyName((string)$jv['TT'], (string)$jv['CT']),
        'sides' => array_map(fn($s) => $s + ['name' => eppNjPartyName($s['type'], $s['code'])], eppNjSides($jv)),
        'rndAcct' => (string)$jv['RND_ACCT'], 'rndAmt' => $jv['RND'], 'dr' => $dr, 'cr' => $cr,
        'status' => $status ?: 'N', 'statusText' => EPP_NJ_STATUS[$status] ?? $status, 'confirmed' => $jv['CONFIRMED'] === 'Y',
        'hasDoc' => eppUploadAvailable((string)$jv['TRAN_DOC_URL']), 'docSaved' => trim((string)$jv['TRAN_DOC_URL']) !== '',
        'editable' => $editable,
        'canSend' => $editable && $status !== 'T' && $lines && $balanced && $dr !== '0.000',
        'lines' => $lines,
    ];
}

/** The page's data: {context, access, vouchers, typesFrom, typesTo, accounts, cctrs[, voucher]}. */
function eppNjPage(array $ctx, string $access, string $tranId = ''): array
{
    $view = $tranId !== '' ? eppNjView($tranId, $ctx, $access) : null;
    $keepAcct = $view ? array_merge([$view['rndAcct']], array_column($view['lines'], 'acct')) : [];
    $out = [
        'context' => eppVchContextOut($ctx), 'access' => $access, 'vouchers' => eppNjList($ctx),
        'typesFrom' => eppNjTypes(EPP_NJ_FROM), 'typesTo' => eppNjTypes(array_merge(['G'], EPP_NJ_TO)),
        'accounts' => eppTsAccounts(array_values(array_filter($keepAcct))),
        'cctrs' => eppTsCctrs($view ? array_values(array_filter(array_column($view['lines'], 'cctr'))) : []),
    ];
    if ($tranId !== '') {
        $out['voucher'] = $view;
    }
    return $out;
}
