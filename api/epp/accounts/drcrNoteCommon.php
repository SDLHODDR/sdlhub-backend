<?php
/*
 * EPP > Accounts > Receipt > Dr/Cr Note List (old drcr_notercp.php + drcr_note_details.php?flag=rcp + drcr_note_sv.php
 * crConfirm / saveTranDate): a customer's sale return credit notes (BCS_DRCR_RCP, TRAN_SER 'CRNRCP', made when a
 * sale return is authorized, see sales/sretCommon.php) and their authorization (task "so_cr_note").
 *
 * As the old page:
 *   List            pick a customer (those with credit notes at the site in the EPP year): its notes of the year, and
 *                   any not yet authorized. View: the note, its items, the return's taxes, round and net amount.
 *   Transaction     while not authorized, the note's date (TRAN_DATE and EFF_DATE) can be changed.
 *   Date
 *   Authorize       from the "so_cr_note" task, with the customer's debit note no. and date: when an approver after
 *                   this one is set up (BCS_AUTH_CONTROL 'CRNRCP' by amount, in sequence, with transfers), the task goes
 *                   on to him; the last one posts: CONFIRMED 'Y', the tax rows of each return line
 *                   (utility_proc.get_tax_inv_ins 'CRNRCP'), bcs_gentran.gentran 'CRNRCP', the receivable (series RR),
 *                   an inter-branch collection when the customer pays at another site (series IR), and the
 *                   "e_crnote" task for B2B / EXPWOP customers.
 *   Print           an authorized note (old reports/pdfReport/cr_dr_note.php?REPT_TYPE=s), printDrcrNote.php.
 * Not carried over: authorizing from the menu (without the task: the old page let anyone with the page authorize, and
 * then picked the "next" approver from a list he wasn't in); rejecting (the old page had no reject); the e-Cr Note print
 * (reports/pdfReport/e_crnote.php isn't in the old code we have).
 */

require_once __DIR__ . "/acctCommon.php";              // eppAcSizes, eppAcFail
require_once __DIR__ . "/tranSetupCommon.php";         // eppTsDate
require_once __DIR__ . "/../voucher/voucherCommon.php"; // eppVchContext, eppVchContextOut, eppVchPrintHead, eppVchPdf
require_once __DIR__ . "/../sales/despPost.php";       // eppSdp* (tax, params, gentran, period, series), eppSo*, eppPo*

const EPP_DCN_PROC = 'drcr_notercp.php';
const EPP_DCN_SCREEN = 'Dr/Cr Note List';
const EPP_DCN_TASK = 'so_cr_note';
const EPP_DCN_SER = 'CRNRCP';

/** Stops with a message (and field errors), rolled back. */
function eppDcnFail(string $message, array $errors = [], int $code = 400): void
{
    global $sql___func___con;
    if (isset($sql___func___con) && $sql___func___con) {
        oci_rollback($sql___func___con);
    }
    apiResponse(false, $message, null, $code, $errors);
}

function eppDcnSizes(): array
{
    $s = eppAcSizes(['BCS_DRCR_RCP'])['BCS_DRCR_RCP'] ?? [];
    return ['drNote' => is_int($s['CUST_DR_NOTE'] ?? null) && $s['CUST_DR_NOTE'] > 0 ? $s['CUST_DR_NOTE'] : 20];
}

/** The customers with credit notes at the site in the EPP year (picker): [{value, label}]. */
function eppDcnCustomers(array $ctx): array
{
    return array_map(fn($r) => ['value' => eppSoT($r['V']), 'label' => eppSoT($r['D'])], multiRec(
        "SELECT DISTINCT TRIM(A.CUST_CODE) AS V, TRIM(A.CUST_CODE) || ' - ' || B.CUST_NAME AS D
           FROM BCS_DRCR_RCP A JOIN BCS_CUSTOMER B ON B.CUST_CODE = A.CUST_CODE
          WHERE A.SITE_CODE = :p_site AND A.TRAN_SER = :p_ser
            AND A.TRAN_DATE BETWEEN TO_DATE(:p_fr, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD')
          ORDER BY 2",
        [':p_site' => $ctx['site'], ':p_ser' => EPP_DCN_SER, ':p_fr' => $ctx['yearStart'], ':p_to' => $ctx['yearEnd']]
    ) ?: []);
}

const EPP_DCN_COLS = "C.TRAN_ID, TO_CHAR(C.TRAN_DATE, 'DD-Mon-YYYY') AS DT, TO_CHAR(C.TRAN_DATE, 'YYYY-MM-DD') AS ISO, C.SRETURN_NO,
                      C.INVOICE_ID, TO_CHAR(I.TRAN_DATE, 'DD-Mon-YYYY') AS INV_DT, TO_CHAR(NVL(C.AMOUNT, 0), 'FM999999999990.00') AS AMT,
                      NVL(TRIM(C.CONFIRMED), 'N') AS CONFIRMED, TRIM(C.CUST_CODE) AS CUST, B.CUST_NAME, TRIM(C.SITE_CODE) AS SITE_CODE";

function eppDcnShape(array $r): array
{
    $t = fn($c) => eppSoT($r[$c] ?? '');
    $ok = $t('CONFIRMED') === 'Y';
    return [
        'id' => $t('TRAN_ID'), 'date' => $t('DT'), 'dateIso' => $t('ISO'), 'returnNo' => $t('SRETURN_NO'), 'invoiceNo' => $t('INVOICE_ID'),
        'invoiceDate' => $t('INV_DT'), 'amount' => $t('AMT'), 'confirmed' => $ok, 'statusText' => $ok ? 'Authorized' : 'Un-Authorized',
        'cust' => $t('CUST'), 'custName' => $t('CUST_NAME'), 'site' => $t('SITE_CODE'),
    ];
}

/** A customer's credit notes at the site: of the EPP year, and any not authorized (as the old list), latest first. */
function eppDcnNotes(string $cust, array $ctx): array
{
    return array_map('eppDcnShape', multiRec(
        "SELECT " . EPP_DCN_COLS . "
           FROM BCS_DRCR_RCP C
           JOIN BCS_SO_INVOICE I ON I.INVOICE_ID = C.INVOICE_ID
           LEFT JOIN BCS_CUSTOMER B ON B.CUST_CODE = C.CUST_CODE
          WHERE C.CUST_CODE = :p_cust AND C.SITE_CODE = :p_site AND C.TRAN_SER = :p_ser
            AND (C.TRAN_DATE BETWEEN TO_DATE(:p_fr, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD') OR NVL(C.CONFIRMED, 'N') <> 'Y')
          ORDER BY C.TRAN_ID DESC",
        [':p_cust' => $cust, ':p_site' => $ctx['site'], ':p_ser' => EPP_DCN_SER, ':p_fr' => $ctx['yearStart'], ':p_to' => $ctx['yearEnd']]
    ) ?: []);
}

/** One credit note (any site when $site is ''), as the list shows it, or null. */
function eppDcnRow(string $id, string $site = ''): ?array
{
    if ($id === '') {
        return null;
    }
    $r = multiRec(
        "SELECT " . EPP_DCN_COLS . "
           FROM BCS_DRCR_RCP C
           LEFT JOIN BCS_SO_INVOICE I ON I.INVOICE_ID = C.INVOICE_ID
           LEFT JOIN BCS_CUSTOMER B ON B.CUST_CODE = C.CUST_CODE
          WHERE C.TRAN_ID = :p_id AND C.TRAN_SER = :p_ser AND (:p_site IS NULL OR C.SITE_CODE = :p_site2)",
        [':p_id' => $id, ':p_ser' => EPP_DCN_SER, ':p_site' => $site === '' ? null : $site, ':p_site2' => $site]
    )[0] ?? null;
    return $r ? eppDcnShape($r) : null;
}

/** View: the note's details, items, the return's taxes and the totals (as the old popup). */
function eppDcnDetail(array $note): array
{
    $h = multiRec(
        "SELECT A.REMARKS, TRIM(A.ITEM_SER) AS ITEM_SER, D.SH_DESCR AS ITEM_SER_TXT, T.SH_DESCR AS CR_TERM_TXT, A.CUST_DR_NOTE,
                TO_CHAR(A.CUST_DR_NOTE_DATE, 'DD-Mon-YYYY') AS DR_DT, TO_CHAR(A.CUST_DR_NOTE_DATE, 'YYYY-MM-DD') AS DR_ISO,
                NVL(GET_EMP_NAME(A.CHG_USER), A.CHG_USER) AS BY_NAME, NVL(GET_EMP_NAME(A.EMP_CODE_APRV), A.EMP_CODE_APRV) AS APRV_NAME
           FROM BCS_DRCR_RCP A
           LEFT JOIN BCS_ITEMSER D ON D.ITEM_SER = A.ITEM_SER
           LEFT JOIN BCS_CREDIT_TERMS T ON T.CR_TERM = A.CR_TERM
          WHERE A.TRAN_ID = :p_id",
        [':p_id' => $note['id']]
    )[0] ?? [];
    $t = fn($c) => eppSoT($h[$c] ?? '');
    $n = fn($c) => 'TO_CHAR(' . $c . ", 'FM999999999990.00')";
    $lines = multiRec(
        "SELECT TRIM(A.ITEM_CODE) || ' - ' || B.SH_DESCR AS ITEM, B.UNIT, TO_CHAR(A.QUANTITY, 'FM999999999990.000') AS QTY,
                {$n('A.RATE')} AS RATE, {$n('NVL(A.QUANTITY, 0) * NVL(A.RATE, 0)')} AS AMT, {$n('ABS(NVL(A.TAX_AMT, 0))')} AS TAX,
                {$n('ROUND(NVL(A.NET_AMT, 0), 2)')} AS NET,
                {$n("NVL((SELECT MAX(S.SCHEME_DISC) FROM BCS_SO_RETURN_DET S WHERE S.TRAN_ID = :p_ret AND S.ITEM_CODE = A.ITEM_CODE
                           AND NVL(S.LOT_NO, '-') = NVL(A.LOT_NO, '-')), 0)")} AS SCH
           FROM BCS_DRCR_RCP_DET A JOIN BCS_ITEM B ON B.ITEM_CODE = A.ITEM_CODE
          WHERE A.TRAN_ID = :p_id
          ORDER BY A.ID",
        [':p_id' => $note['id'], ':p_ret' => $note['returnNo']]
    ) ?: [];
    $taxes = multiRec(
        "SELECT GET_TAX_DESC(TAX_CODE) AS D, {$n('SUM(NVL(TAXABLE_AMT, 0))')} AS ON_AMT, {$n('SUM(NVL(TAX_AMT, 0))')} AS AMT
           FROM BCS_TAX_TRAN WHERE TRAN_ID = :p_ret
          GROUP BY TAX_CODE, TAX_SEQ, GET_TAX_DESC(TAX_CODE)
          ORDER BY TO_NUMBER(TAX_SEQ)",
        [':p_ret' => $note['returnNo']]
    ) ?: [];
    $gross = 0.0;
    $disc = 0.0;
    $rows = [];
    foreach ($lines as $l) {
        $gross += (float)$l['NET'];
        $disc += (float)$l['SCH'];
        $rows[] = [
            'item' => eppSoT($l['ITEM']), 'unit' => eppSoT($l['UNIT']), 'qty' => eppSoT($l['QTY']), 'rate' => eppSoT($l['RATE']),
            'amount' => eppSoT($l['AMT']), 'scheme' => eppSoT($l['SCH']), 'tax' => eppSoT($l['TAX']), 'net' => eppSoT($l['NET']),
        ];
    }
    // As the old popup: rounded to the rupee when the "acct_rnd" setting is on.
    $rnd = eppSdpRounding() ? round(round($gross) - $gross, 2) : 0.0;
    return [
        'remarks' => $t('REMARKS'), 'itemSer' => trim($t('ITEM_SER') . ' - ' . $t('ITEM_SER_TXT'), ' -'), 'crTerm' => $t('CR_TERM_TXT'),
        'createdBy' => $t('BY_NAME'), 'approvedBy' => $note['confirmed'] ? $t('APRV_NAME') : '',
        'drNote' => $t('CUST_DR_NOTE'), 'drDate' => $t('DR_DT'), 'drDateIso' => $t('DR_ISO'),
        'lines' => $rows,
        'taxes' => array_map(fn($x) => ['descr' => eppSoT($x['D']), 'on' => eppSoT($x['ON_AMT']), 'amount' => eppSoT($x['AMT'])], $taxes),
        'scheme' => eppSdpMoney($disc), 'gross' => eppSdpMoney($gross), 'round' => eppSdpMoney($rnd), 'net' => eppSdpMoney($gross + $rnd),
    ];
}

/** Save Transaction Date (old saveTranDate): only while not authorized, within the EPP year. Doesn't commit. */
function eppDcnSaveDate(array $note, $date, array $ctx): void
{
    if ($note['confirmed']) {
        eppDcnFail("Credit note {$note['id']} is authorized; its date can't be changed.", [], 409);
    }
    $iso = eppTsDate($date);
    if (!$iso) {
        eppDcnFail("Please enter a valid date.", ['date' => "Please enter a valid date."]);
    }
    if ($iso < $ctx['yearStart'] || ($ctx['yearEnd'] !== '' && $iso > $ctx['yearEnd'])) {
        eppDcnFail("The date must be within the EPP year {$ctx['year']}.", ['date' => "The date must be within the EPP year {$ctx['year']}."]);
    }
    $b = [':p_date' => $iso, ':p_id' => $note['id']];
    if (eppTaskExec(
        "UPDATE BCS_DRCR_RCP SET TRAN_DATE = TO_DATE(:p_date, 'YYYY-MM-DD'), EFF_DATE = TO_DATE(:p_date, 'YYYY-MM-DD')
          WHERE TRAN_ID = :p_id AND NVL(CONFIRMED, 'N') <> 'Y'",
        $b
    ) !== 1) {
        eppDcnFail("Credit note {$note['id']} was just authorized. Please reload the page.", [], 409);
    }
}

/** The CRNRCP approvers for an amount at the site, in sequence (transfers in their place), each once. */
function eppDcnApprovers(string $site, string $amount): array
{
    $list = [];
    foreach (multiRec(
        "SELECT NVL((SELECT MAX(T.EMP_CODE_TO) FROM BCS_AUTH_EMP_TRANSFER T
                      WHERE T.TRAN_SER = C.TRAN_SER AND T.EMP_CODE_FROM = E.EMP_CODE
                        AND TRUNC(SYSDATE) BETWEEN TRUNC(T.EFFEC_FROM) AND TRUNC(T.EFFEC_TO)), E.EMP_CODE) AS EMP
           FROM BCS_AUTH_CONTROL C JOIN BCS_AUTH_EMP E ON E.AUTH_ID = C.ID
          WHERE " . eppItemNumSql(':p_amt') . " BETWEEN C.MIN_AMT AND C.MAX_AMT AND C.SITE_CODE = :p_site
            AND C.TRAN_SER = 'CRNRCP' AND C.STATUS = 'A' AND E.STATUS = 'A'
          ORDER BY E.AUTH_SEQ",
        [':p_amt' => $amount, ':p_site' => $site]
    ) ?: [] as $r) {
        $e = eppSoT($r['EMP']);
        if ($e !== '' && !in_array($e, $list, true)) {
            $list[] = $e;
        }
    }
    return $list;
}

/**
 * Before deciding a "so_cr_note" task: the note not yet authorized, at the login site; only Authorize; the customer's
 * debit note no. (optional, at most its size) and date (optional, valid). Returns {drNote, drDate (ISO or null)}.
 */
function eppDcnCheckDecide(array $loaded, string $decision, array $extra): array
{
    $note = eppDcnRow($loaded['tranCode']);
    if (!$note) {
        apiResponse(false, "This credit note no longer exists.", null, 404);
    }
    if ($note['confirmed']) {
        apiResponse(false, "Credit note {$note['id']} is already authorized.", null, 409);
    }
    if ($note['site'] !== eppTaskSite()) {
        apiResponse(false, "This credit note belongs to {$note['site']}. Please choose that company to authorize it.", null, 400);
    }
    if ($decision !== 'C') {
        apiResponse(false, "A credit note can only be authorized (as the old page).", null, 400);
    }
    $drNote = eppSoT($extra['drNote'] ?? '');
    $max = eppDcnSizes()['drNote'];
    if (mb_strlen($drNote) > $max) {
        apiResponse(false, "The customer's debit note no. can be at most {$max} characters.", null, 400, ['drNote' => "At most {$max} characters."]);
    }
    $raw = eppSoT($extra['drDate'] ?? '');
    $drDate = $raw === '' ? null : eppTsDate($raw);
    if ($raw !== '' && !$drDate) {
        apiResponse(false, "Please enter a valid debit note date.", null, 400, ['drDate' => "Please enter a valid date."]);
    }
    return ['note' => $note, 'drNote' => $drNote === '' ? null : $drNote, 'drDate' => $drDate ?: null];
}

/**
 * The "so_cr_note" task was authorized (inside decideEppTask's transaction): the next approver's task, or the
 * postings when this was the last one.
 */
function eppDcnDecided(array $loaded, array $checked, string $empCode): void
{
    $note = $checked['note'];
    $b = [':p_dn' => $checked['drNote'], ':p_dd' => $checked['drDate'], ':p_id' => $note['id']];
    eppTaskExec("UPDATE BCS_DRCR_RCP SET CUST_DR_NOTE = :p_dn, CUST_DR_NOTE_DATE = TO_DATE(:p_dd, 'YYYY-MM-DD') WHERE TRAN_ID = :p_id", $b);

    $list = eppDcnApprovers($note['site'], $note['amount']);
    $pos = array_search($empCode, $list, true);
    $next = $list[$pos === false ? 0 : $pos + 1] ?? '';
    if ($next !== '' && $next !== $empCode) {
        $desc = "{$note['cust']} - {$note['custName']} - Rs.{$note['amount']}";
        if (eppTaskRaise(EPP_DCN_TASK, $note['id'], $desc, $empCode, $next, $note['site'], true) === null) {
            eppSdpFail("The credit note task isn't set up (BCS_TASK_MASTER so_cr_note).");
        }
        return;
    }
    eppDcnPost($note, $empCode);
}

/** The last approver's postings (old crConfirm). */
function eppDcnPost(array $note, string $empCode): void
{
    $num = fn($b) => eppItemNumSql($b);
    $id = $note['id'];
    $site = $note['site'];
    [$year] = eppPoYear();
    [, $siteCurr] = eppSoFin($site);
    $by = eppSoBy($empCode);
    $d = multiRec(
        "SELECT TO_CHAR(C.TRAN_DATE, 'YYYY-MM-DD') AS ISO, TRIM(C.CUST_CODE) AS CUST, TRIM(C.ACCT_CODE) AS ACCT, TRIM(C.CCTR_CODE) AS CCTR,
                TRIM(C.FIN_ENTITY) AS FE, " . eppSdpNumSql('C.AMOUNT') . " AS AMT, TRIM(C.CR_TERM) AS CR_TERM, TRIM(C.ITEM_SER) AS ITEM_SER,
                TRIM(C.CONTACT_CODE) AS CONTACT, C.SRETURN_NO, C.INVOICE_ID, I.SALE_ORDER,
                TO_CHAR(S.ORDER_DATE, 'YYYY-MM-DD') AS ORDER_ISO, TRIM(S.ITEM_SER) AS SO_ITEM_SER, TRIM(S.ORDER_TYPE) AS ORDER_TYPE,
                TRIM(S.CURR_CODE) AS CURR, " . eppSdpNumSql('S.EXCH_RATE') . " AS RATE,
                (SELECT MAX(TRIM(R.DIVSN)) FROM BCS_RECEIVABLES R WHERE R.REF_NO = C.INVOICE_ID) AS DIVSN,
                (SELECT MAX(T.CR_DAYS) FROM BCS_CREDIT_TERMS T WHERE T.CR_TERM = C.CR_TERM) AS CR_DAYS,
                TRIM(K.SUPPLY_TYPE) AS SUPPLY_TYPE, K.CUST_NAME
           FROM BCS_DRCR_RCP C
           LEFT JOIN BCS_SO_INVOICE I ON I.INVOICE_ID = C.INVOICE_ID
           LEFT JOIN BCS_SALES_ORDER S ON S.SALE_ORDER = I.SALE_ORDER
           LEFT JOIN BCS_CUSTOMER K ON K.CUST_CODE = C.CUST_CODE
          WHERE C.TRAN_ID = :p_id",
        [':p_id' => $id]
    )[0] ?? null;
    if (!$d) {
        eppSdpFail("Credit note {$id} wasn't found.");
    }
    $t = fn($c) => eppSoT($d[$c] ?? '');
    $date = $t('ISO');
    $amount = eppPoNumText($d['AMT']) ?: '0';
    $fe = $t('FE');

    $b = [':p_by' => $by, ':p_id' => $id];
    if (eppTaskExec(
        "UPDATE BCS_DRCR_RCP SET CONFIRMED = 'Y', CONF_DATE = SYSDATE, EMP_CODE_APRV = :p_by WHERE TRAN_ID = :p_id AND NVL(CONFIRMED, 'N') <> 'Y'",
        $b
    ) !== 1) {
        eppSdpFail("Credit note {$id} was just authorized by someone else.");
    }

    // The tax rows of each return line, on its taxable amount (less the free quantity's value under a scheme).
    $taxable = 0.0;
    $totNet = 0.0;
    foreach (multiRec(
        "SELECT TO_CHAR(R.ID) AS ID, TRIM(R.ITEM_CODE) AS ITEM, TRIM(R.LOT_NO) AS LOT, TRIM(R.TAX_CHAP) AS CHAP, TRIM(R.TAX_CLASS) AS CLS,
                TRIM(R.TAX_ENV) AS ENV, " . eppSdpNumSql('R.QUANTITY') . " AS QTY, " . eppSdpNumSql('R.RATE_STD') . " AS RATE,
                " . eppSdpNumSql('R.NET_AMT') . " AS NET,
                (SELECT MAX(TRIM(O.SCHEME_CODE)) FROM BCS_DESPATCH_DETAILS P JOIN BCS_SO_DETAILS O ON O.ID = P.SODET_ID
                  WHERE P.ID = R.LINE_NO_INVTRACE) AS SCHEME
           FROM BCS_SO_RETURN_DET R WHERE R.TRAN_ID = :p_ret ORDER BY R.ID",
        [':p_ret' => $t('SRETURN_NO')]
    ) ?: [] as $r) {
        $item = eppSoT($r['ITEM']);
        $lot = eppSoT($r['LOT']);
        $qty = (float)eppPoNumText($r['QTY']);
        $rate = (float)eppPoNumText($r['RATE']);
        [$factor, $perF] = eppSdpScheme(eppSoT($r['SCHEME']), $item);
        $amt = round($qty * $rate - eppSdpDisc($qty, $rate, $factor, $perF), 2);
        $det = eppSoT(multiRec(
            "SELECT TO_CHAR(MIN(ID)) AS ID FROM BCS_DRCR_RCP_DET WHERE TRAN_ID = :p_id AND ITEM_CODE = :p_item
                AND NVL(LOT_NO, '-') = NVL(:p_lot, '-') AND LINE_NO_SRET = TO_NUMBER(:p_line)",
            [':p_id' => $id, ':p_item' => $item, ':p_lot' => $lot === '' ? null : $lot, ':p_line' => (string)$r['ID']]
        )[0]['ID'] ?? '');
        if ($det === '') {
            $det = eppSoT(multiRec(
                "SELECT TO_CHAR(MIN(ID)) AS ID FROM BCS_DRCR_RCP_DET WHERE TRAN_ID = :p_id AND ITEM_CODE = :p_item
                    AND NVL(LOT_NO, '-') = NVL(:p_lot, '-') AND ROUND(DRCR_AMT, 2) = " . $num(':p_amt'),
                [':p_id' => $id, ':p_item' => $item, ':p_lot' => $lot === '' ? null : $lot, ':p_amt' => eppSdpN($amt, 2)]
            )[0]['ID'] ?? '');
        }
        if (eppSdpTaxIns($id, $t('ORDER_ISO') ?: $date, $item, $lot, $fe, eppSoT($r['CHAP']), eppSoT($r['CLS']), eppSoT($r['ENV']),
                         $amt, $amt, $det, $by, EPP_DCN_SER) === null) {
            eppSdpFail("The tax of {$item} (lot {$lot}) couldn't be worked out.");
        }
        $taxable += $amt;
        $totNet += (float)eppPoNumText($r['NET']);
    }

    // GL: as the old page, rounded to the rupee (p19 rounded up, p20 down).
    $itemSer = $t('SO_ITEM_SER') ?: $t('ITEM_SER');
    $params = eppSdpParams(EPP_DCN_SER, $id, $site, $itemSer, $t('ORDER_TYPE'));
    $rnd = round(round($totNet) - $totNet, 2);
    $p = [1 => $amount, 2 => eppSdpN($taxable, 2)];
    foreach (range(6, 18) as $i) {
        $p[$i] = $params[$i];
    }
    if ($rnd > 0) {
        $p[19] = eppSdpN($rnd, 2);
    } elseif ($rnd < 0) {
        $p[20] = eppSdpN(abs($rnd), 2);
    }
    eppSdpGentran([
        'ser' => EPP_DCN_SER, 'id' => $id, 'date' => $date, 'site' => $site, 'itemSer' => $itemSer, 'year' => $year,
        'prd' => eppSdpPeriod($date, $year), 'sundry' => $t('CUST'), 'curr' => $siteCurr, 'type' => $t('ORDER_TYPE'),
        'user' => $by, 'p' => $p,
    ]);

    // The receivable.
    $rr = eppSdpNeedId($site, 'RR');
    $rb = [
        ':p_rr' => $rr, ':p_date' => $date, ':p_id' => $id, ':p_cust' => $t('CUST'), ':p_acct' => $t('ACCT') ?: null,
        ':p_cctr' => $t('CCTR') ?: null, ':p_fe' => $fe ?: null, ':p_tot' => $amount, ':p_days' => (string)(int)($d['CR_DAYS'] ?? 0),
        ':p_site' => $site, ':p_cont' => $t('CONTACT') ?: null, ':p_crt' => $t('CR_TERM') ?: null, ':p_iser' => $t('ITEM_SER') ?: null,
        ':p_so' => $t('SALE_ORDER') ?: null, ':p_curr' => $t('CURR') ?: null, ':p_rt' => eppPoNumText($d['RATE']) ?: null,
        ':p_div' => $t('DIVSN') ?: null,
    ];
    eppTaskExec(
        "INSERT INTO BCS_RECEIVABLES (TRAN_ID, TRAN_SER, TRAN_DATE, REF_NO, REF_DATE, CUST_CODE, ACCT_CODE, CCTR_CODE, FIN_ENTITY, TOT_AMT,
                                      ADJ_AMT, STATUS, DUE_DATE, SITE_CODE, STAT_DATE, CONTACT_CODE, REF_SER_ORG, TAX_AMT, CR_TERM, ITEM_SER,
                                      EFF_DATE, SALE_ORDER, EXP_RCP_DATE, CURR_CODE, EXCH_RATE, DIVSN)
         VALUES (:p_rr, 'CRNRCP', TO_DATE(:p_date, 'YYYY-MM-DD'), :p_id, TO_DATE(:p_date, 'YYYY-MM-DD'), :p_cust, :p_acct, :p_cctr, :p_fe,
                 {$num(':p_tot')}, 0, 'N', TO_DATE(:p_date, 'YYYY-MM-DD') + TO_NUMBER(:p_days), :p_site, SYSDATE, :p_cont, 'CRNRCP', 0,
                 :p_crt, :p_iser, TO_DATE(:p_date, 'YYYY-MM-DD'), :p_so, TO_DATE(:p_date, 'YYYY-MM-DD') + TO_NUMBER(:p_days),
                 :p_curr, {$num(':p_rt')}, :p_div)",
        $rb
    );

    // Paid at another site: the inter-branch collection of the credit note.
    $rcpSite = eppSoT(multiRec(
        "SELECT SITE_CODE_RCP FROM BCS_SITE_CUSTOMER WHERE CUST_CODE = :p_c AND SITE_CODE = :p_s",
        [':p_c' => $t('CUST'), ':p_s' => $site]
    )[0]['SITE_CODE_RCP'] ?? '');
    if ($rcpSite !== '' && $rcpSite !== $site) {
        eppDcnIbca($id, $rr, $date, $site, $rcpSite, $fe, $t('CUST'), $amount, eppPoNumText($d['RATE']) ?: null, $by);
    }

    // The e-credit note task for B2B / export customers (when set up).
    if (in_array($t('SUPPLY_TYPE'), ['B2B', 'EXPWOP'], true)) {
        if (eppTaskMaster('e_crnote')) {
            eppSdpRaiseTask('e_crnote', $id, "{$t('CUST')} - {$t('CUST_NAME')} - Rs.{$amount}", $site, $t('DIVSN'), $date, $empCode);
        } else {
            error_log("eppDcnPost: no BCS_TASK_MASTER row for e_crnote (credit note {$id})");
        }
    }
}

/** The credit note's inter-branch collection at the customer's collecting site (old crConfirm, R-IBCA). */
function eppDcnIbca(string $id, string $rr, string $date, string $site, string $rcpSite, string $fe, string $cust, string $amount, ?string $rate, string $by): void
{
    $num = fn($b) => eppItemNumSql($b);
    $acc = multiRec(
        "SELECT ACCT_CODE_PAY, ACCT_CODE_RCP, CCTR_CODE_PAY, CCTR_CODE_RCP FROM BCS_IBCA_RCP_CTRL WHERE SITE_CODE_FROM = :p_s AND SITE_CODE_TO = :p_r",
        [':p_s' => $site, ':p_r' => $rcpSite]
    )[0] ?? [];
    $curr = eppSoT(multiRec(
        "SELECT CURR_CODE FROM BCS_ACCOUNTS WHERE ACCT_CODE = :p_a",
        [':p_a' => eppSoT($acc['ACCT_CODE_PAY'] ?? '')]
    )[0]['CURR_CODE'] ?? '');
    $ir = eppSdpNeedId($site, 'IR');
    $b = [
        ':p_ir' => $ir, ':p_date' => $date, ':p_site' => $site, ':p_rcp' => $rcpSite, ':p_fe' => $fe ?: null, ':p_amt' => $amount,
        ':p_curr' => $curr ?: null, ':p_rt' => $rate, ':p_ap' => eppSoT($acc['ACCT_CODE_PAY'] ?? '') ?: null,
        ':p_cp' => eppSoT($acc['CCTR_CODE_PAY'] ?? '') ?: null, ':p_ar' => eppSoT($acc['ACCT_CODE_RCP'] ?? '') ?: null,
        ':p_cr' => eppSoT($acc['CCTR_CODE_RCP'] ?? '') ?: null, ':p_rem' => "Auto IBCA of Credit Note {$id}", ':p_by' => $by,
    ];
    eppTaskExec(
        "INSERT INTO BCS_RCP_IBCA (TRAN_ID, TRAN_SER, TRAN_DATE, EFF_DATE, SITE_CODE_FROM, SITE_CODE_TO, FIN_ENTITY_FROM, FIN_ENTITY_TO, AMOUNT,
                                   CURR_CODE, EXCH_RATE, CONFIRMED, CONF_DATE, ACCT_CODE_IFR, CCTR_CODE_IFR, ACCT_CODE_ITO, CCTR_CODE_ITO,
                                   AMOUNT_BC, TRAN_TYPE, LINK_TYPE, REMARKS, CHG_ON, CHG_BY)
         VALUES (:p_ir, 'R-IBCA', TO_DATE(:p_date, 'YYYY-MM-DD'), TO_DATE(:p_date, 'YYYY-MM-DD'), :p_site, :p_rcp, :p_fe, :p_fe,
                 {$num(':p_amt')}, :p_curr, {$num(':p_rt')}, 'Y', SYSDATE, :p_ap, :p_cp, :p_ar, :p_cr, {$num(':p_amt')}, 'AUT', 'A', :p_rem,
                 SYSDATE, :p_by)",
        $b
    );
    $db = [':p_ir' => $ir, ':p_rr' => $rr];
    eppTaskExec(
        "INSERT INTO BCS_RCP_IBCA_DET (TRAN_ID, REF_SER, REF_NO, REF_DATE, CURR_CODE, EXCH_RATE, CUST_CODE, ACCT_CODE, CCTR_CODE, DUE_DATE,
                                       TOT_AMT, DISCOUNT, TAX_AMT, AUTO_RCP, BANK_CODE, RECD, REF_TYPE, CR_TERM, SALES_PERS, ITEM_SER,
                                       SALES_PERS_1, SALES_PERS_2, REF_SER_ORG, LINE_NO_REF)
         SELECT :p_ir, 'CRNRCP', R.REF_NO, R.REF_DATE, R.CURR_CODE, R.EXCH_RATE, R.CUST_CODE, R.ACCT_CODE, R.CCTR_CODE, R.DUE_DATE,
                R.TOT_AMT, 0, 0, R.AUTO_RCP, R.BANK_CODE, R.RECD, R.REF_TYPE, R.CR_TERM, R.SALES_PERS, R.ITEM_SER, R.SALES_PERS_1,
                R.SALES_PERS_2, 'CRNRCP', '0'
           FROM BCS_RECEIVABLES R WHERE R.TRAN_ID = :p_rr",
        $db
    );
    $g = eppPurPlsql(
        "DECLARE vret NUMBER;
         BEGIN
           bcs_gentran.manual_ibca_rcp_gentran(:p_fe, :p_site, :p_rcp, :p_ir, TO_DATE(:p_date, 'YYYY-MM-DD'), :p_cust, :p_id,
                                               {$num(':p_amt')}, 'R-IBCA', 'CRNRCP', :p_user, vret);
           :o_ret := TO_CHAR(vret);
         END;",
        [':p_fe' => $fe, ':p_site' => $site, ':p_rcp' => $rcpSite, ':p_ir' => $ir, ':p_date' => $date, ':p_cust' => $cust, ':p_id' => $id,
         ':p_amt' => $amount, ':p_user' => $by],
        [':o_ret']
    );
    if ((string)$g[':o_ret'] === '-1') {
        eppSdpFail("The inter-branch collection of credit note {$id} at {$rcpSite} failed.");
    }
}

/** The page's data for a customer (and, opened from a note or a task, that note's view). */
function eppDcnLoad(array $ctx, string $cust, ?array $note): array
{
    if ($note && $cust === '') {
        $cust = $note['cust'];
    }
    return [
        'context'   => eppVchContextOut($ctx),
        'customers' => eppDcnCustomers($ctx),
        'cust'      => $cust,
        'custName'  => $cust === '' ? '' : eppSoT(multiRec("SELECT CUST_NAME FROM BCS_CUSTOMER WHERE CUST_CODE = :p_c", [':p_c' => $cust])[0]['CUST_NAME'] ?? ''),
        'notes'     => $cust === '' ? [] : eppDcnNotes($cust, $ctx),
        'note'      => $note ? $note + eppDcnDetail($note) : null,
        'sizes'     => eppDcnSizes(),
    ];
}
