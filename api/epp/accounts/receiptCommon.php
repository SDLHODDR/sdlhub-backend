<?php
/*
 * EPP > Accounts > Receipt > Receipt (old receipt.php / receipt_details.php / receipt_sv.php): a customer's receipt
 * (BCS_RECEIPT) and the bills it settles (BCS_RECEIPT_DETAILS).
 *
 * As the old page:
 *   Save            the receipt: TRAN_ID utility_proc.get_tranId(site, year, 'RV'), TRAN_TYPE 'RCP', the site's
 *                   company currency and rate, the customer's AR account, STATUS / CONFIRMED 'N'.
 *   Bill Details    the customer's (and its report group's) open receivables of the site and its unauthorized
 *                   proformas of the company, not on another unauthorized receipt: debit bills (invoices, IBCA,
 *                   debit notes, proformas) and credit bills (credit notes, advances); ticked ones become the
 *                   receipt's detail rows (credit ones negative, DRCR_FLAG C; a proforma REF_SER 'S-INV',
 *                   LINE_NO_REF 'P'); saving them sets the rounding back to 0.
 *   Unadjusted      Receipt Amount + Rounding + credit bills - debit bills (the advance); can't go below 0.
 *   Send            STATUS 'T' and the "receipt" task (the customer's name), with bills, or with a division and an
 *                   advance left.
 *   Authorize       in the old EPP (chosen with the user, 2026-12-25, as the other vouchers): it posts the receipt
 *                   (GL, receivable adjustments, cash discount credit notes, the advance, the bank log, proformas
 *                   made invoices) and mails the customer. decideEppTask.php refuses the task here.
 *   Print           an authorized receipt (old reports/pdfReport/receipt_voucher.php), printReceipt.php.
 * Not carried over: the old update blanked the AR account and other columns the form doesn't have (they keep their
 * values now); the Unadjusted amount was taken from the page (worked out here now); a bill's date wasn't saved on its
 * row (REF_DATE), so the print's Ref Date was empty; a receipt with bills can't change its customer (its bills belong
 * to the customer).
 */

require_once __DIR__ . "/acctCommon.php";        // eppAcSizes, eppAcFail
require_once __DIR__ . "/tranSetupCommon.php";   // eppTsDate, eppTsCommit, eppTsRollback
require_once __DIR__ . "/opBalCommon.php";       // eppObContext
require_once __DIR__ . "/../voucher/voucherCommon.php"; // eppVchContext, print helpers
require_once __DIR__ . "/../item/itemCommon.php"; // eppItemAccess, eppItemNumSql, eppItemBy

const EPP_RCP_PROC = 'receipt.php';
const EPP_RCP_SCREEN = 'Receipt';
const EPP_RCP_TASK = 'receipt';
const EPP_RCP_REF = 'RV';
const EPP_RCP_CR = ['CRNRCP', 'R-ADV', 'MDRCRC'];
const EPP_RCP_DR = ['S-INV', 'PROFORMA', 'R-IBCA', 'DRNPAY', 'MDRCRD'];
const EPP_RCP_STATUS = ['N' => 'New', 'T' => 'Sent for authorization', 'C' => 'Authorized'];
const EPP_RCP_NUM = "'FM99999999999990.00'";
const EPP_RCP_AMOUNT_RE = '/^\d{1,12}(\.\d{1,2})?$/';

function eppRcpT($v): string
{
    return trim((string)($v ?? ''));
}

function eppRcpFail(string $message, array $errors = [], int $code = 400): void
{
    eppTsRollback();
    apiResponse(false, $message, null, $code, $errors);
}

function eppRcpN(string $bind): string
{
    return eppItemNumSql($bind);
}

function eppRcpMoney(float $v): string
{
    return number_format(round($v, 2), 2, '.', '');
}

/** [{value, label}] (+ extra columns, lower-cased keys) from a V / D query. */
function eppRcpOptions(string $sql, array $binds = [], array $extra = []): array
{
    return array_map(function ($r) use ($extra) {
        $o = ['value' => eppRcpT($r['V']), 'label' => eppRcpT($r['D'])];
        foreach ($extra as $k => $col) {
            $o[$k] = eppRcpT($r[$col] ?? '');
        }
        return $o;
    }, multiRec($sql, $binds) ?: []);
}

/** {remarks, refNo, custBank}: sizes of the text inputs. */
function eppRcpSizes(): array
{
    $s = eppAcSizes(['BCS_RECEIPT'])['BCS_RECEIPT'] ?? [];
    $len = fn($c, $d) => is_int($s[$c] ?? null) && $s[$c] > 0 ? $s[$c] : $d;
    return ['remarks' => $len('REMARKS', 60), 'refNo' => $len('REF_NO', 20), 'custBank' => $len('CUST_BANK_REF', 40)];
}

/** The dropdowns (as the old page) and the default rounding account (sys param acct_rnd). */
function eppRcpLists(string $site): array
{
    return [
        'modes' => eppRcpOptions("SELECT TRIM(PAYMOD_CODE) AS V, PAYMOD_DESC AS D FROM BCS_PAYMENT_MODE ORDER BY PAYMOD_CODE"),
        'banks' => eppRcpOptions(
            "SELECT TRIM(BANK_CODE) AS V, TRIM(BANK_CODE) || ' - ' || BANK_NAME AS D, TRIM(ACCT_CODE_BAL) AS A, TRIM(CCTR_CODE_BAL) AS C
               FROM BCS_BANK WHERE STATUS = 'A' AND SITE_CODE = :p_site ORDER BY 1",
            [':p_site' => $site],
            ['acct' => 'A', 'cctr' => 'C']
        ),
        'accounts' => eppRcpOptions(
            "SELECT TRIM(ACCT_CODE) AS V, TRIM(ACCT_CODE) || ' - ' || DESCR AS D FROM BCS_ACCOUNTS WHERE STATUS = 'A' ORDER BY 1"
        ),
        'analysis' => eppRcpOptions(
            "SELECT TRIM(ANAL_CODE) AS V, TRIM(ANAL_CODE) || ' - ' || DESCR AS D FROM BCS_ANALYSIS WHERE STATUS = 'A' ORDER BY 1"
        ),
        'divisions' => eppRcpOptions(
            "SELECT DISTINCT TRIM(DIVSN) AS V, TRIM(DIVSN) AS D FROM BCS_RECEIVABLES WHERE DIVSN IS NOT NULL ORDER BY 1"
        ),
        'rndAcct' => eppRcpT(multiRec("SELECT VALUE FROM BCS_SYS_PARAMS WHERE KEY = 'acct_rnd' AND STATUS = 'A'")[0]['VALUE'] ?? ''),
    ];
}

/** An account's cost centres (active): [{value, label}]. */
function eppRcpCctrs(string $acct): array
{
    if ($acct === '') {
        return [];
    }
    return eppRcpOptions(
        "SELECT TRIM(A.CCTR_CODE) AS V, TRIM(A.CCTR_CODE) || ' - ' || A.DESCR AS D
           FROM BCS_COSTCTR A JOIN BCS_ACCT_CCTR B ON TRIM(B.CCTR_CODE) = TRIM(A.CCTR_CODE)
          WHERE TRIM(B.ACCT_CODE) = :p_acct AND A.STATUS = 'A'
          ORDER BY 2",
        [':p_acct' => $acct]
    );
}

/** The site's active customers matching what is typed, at most 50: [{value, label}] ("code - name (city)"). */
function eppRcpCustomerSearch(string $q, string $site): array
{
    $q = mb_strtoupper(trim($q));
    return eppRcpOptions(
        "SELECT * FROM (
            SELECT TRIM(A.CUST_CODE) AS V, TRIM(A.CUST_CODE) || ' - ' || A.CUST_NAME || ' (' || A.CITY || ')' AS D
              FROM BCS_CUSTOMER A JOIN BCS_SITE_CUSTOMER B ON B.CUST_CODE = A.CUST_CODE AND B.SITE_CODE = :p_site
             WHERE A.STATUS = 'A'
               AND (:p_q IS NULL OR UPPER(A.CUST_CODE) LIKE '%' || :p_q2 || '%' OR UPPER(A.CUST_NAME) LIKE '%' || :p_q3 || '%')
             ORDER BY A.CUST_NAME
         ) WHERE ROWNUM <= 50",
        [':p_site' => $site, ':p_q' => $q === '' ? null : $q, ':p_q2' => $q, ':p_q3' => $q]
    );
}

/** The customer's post-dated cheque banks and cheque numbers at the site (+ NEFT), as the old page. */
function eppRcpCustRefs(string $cust, string $site): array
{
    if ($cust === '') {
        return ['custBanks' => [], 'cheques' => []];
    }
    $b = [':p_cust' => $cust, ':p_site' => $site];
    return [
        'custBanks' => eppRcpOptions(
            "SELECT DISTINCT BANK_NAME AS V, BANK_NAME AS D FROM BCS_CUST_PDC
              WHERE STATUS = 'A' AND CUST_CODE = :p_cust AND SITE_CODE = :p_site AND BANK_NAME IS NOT NULL ORDER BY 1",
            $b
        ),
        'cheques' => eppRcpOptions(
            "SELECT REF_NO AS V, REF_NO AS D FROM BCS_CUST_PDC
              WHERE STATUS = 'A' AND CUST_CODE = :p_cust AND SITE_CODE = :p_site AND REF_NO IS NOT NULL
             UNION SELECT 'NEFT' AS V, 'NEFT' AS D FROM DUAL",
            $b
        ),
    ];
}

/** The site's receipts of the EPP year (picker, table view), latest first. */
function eppRcpList(array $ctx): array
{
    $n = EPP_RCP_NUM;
    return array_map(fn($r) => [
        'id' => eppRcpT($r['TRAN_ID']), 'cust' => eppRcpT($r['CUST']), 'date' => eppRcpT($r['DT']),
        'amount' => eppRcpT($r['AMT']), 'status' => eppRcpStatus($r['STATUS'], $r['CONFIRMED']),
        'statusText' => EPP_RCP_STATUS[eppRcpStatus($r['STATUS'], $r['CONFIRMED'])] ?? eppRcpT($r['STATUS']),
        'changedOn' => eppRcpT($r['CHG_TXT']), 'changedBy' => eppRcpT($r['BY_NAME']), 'changedKey' => eppRcpT($r['CHG_KEY']),
    ], multiRec(
        "SELECT A.TRAN_ID, TRIM(A.CUST_CODE) || ' - ' || B.CUST_NAME AS CUST, TO_CHAR(A.TRAN_DATE, 'DD-Mon-YYYY') AS DT,
                TO_CHAR(A.NET_AMT, {$n}) AS AMT, TRIM(A.STATUS) AS STATUS, TRIM(A.CONFIRMED) AS CONFIRMED,
                TO_CHAR(A.CHG_DATE, 'DD-Mon-YYYY HH:MI AM') AS CHG_TXT, TO_CHAR(A.CHG_DATE, 'YYYYMMDDHH24MISS') AS CHG_KEY,
                NVL(GET_EMP_NAME(A.CHG_USER), A.CHG_USER) AS BY_NAME
           FROM BCS_RECEIPT A JOIN BCS_CUSTOMER B ON B.CUST_CODE = A.CUST_CODE
          WHERE A.SITE_CODE = :p_site
            AND A.TRAN_DATE BETWEEN TO_DATE(:p_fr, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD')
          ORDER BY A.TRAN_ID DESC",
        [':p_site' => $ctx['site'], ':p_fr' => $ctx['yearStart'], ':p_to' => $ctx['yearEnd']]
    ) ?: []);
}

/** N new, T sent, C authorized (CONFIRMED Y counts as authorized). */
function eppRcpStatus($status, $confirmed): string
{
    if (eppRcpT($confirmed) === 'Y') {
        return 'C';
    }
    $s = eppRcpT($status);
    return $s === '' ? 'N' : $s;
}

/** One receipt of the site, as the form shows it, or null. */
function eppRcpRow(string $tranId, string $site): ?array
{
    if ($tranId === '') {
        return null;
    }
    $n = EPP_RCP_NUM;
    $r = multiRec(
        "SELECT A.TRAN_ID, TO_CHAR(A.TRAN_DATE, 'YYYY-MM-DD') AS TRAN_DATE, TRIM(A.RCP_MODE) AS RCP_MODE, TRIM(A.CUST_CODE) AS CUST_CODE,
                TRIM(A.CUST_CODE) || ' - ' || B.CUST_NAME || ' (' || B.CITY || ')' AS CUST_TEXT, B.CUST_NAME, A.CUST_BANK_REF,
                TRIM(A.BANK_CODE) AS BANK_CODE, TRIM(A.ACCT_CODE_BAL) AS ACCT_CODE_BAL, TRIM(A.CCTR_CODE_BAL) AS CCTR_CODE_BAL,
                TO_CHAR(A.NET_AMT, {$n}) AS NET_AMT, TRIM(A.ACCT_CODE_RND) AS ACCT_CODE_RND, TO_CHAR(NVL(A.RND_AMT, 0), {$n}) AS RND_AMT,
                A.REF_NO, TO_CHAR(A.REF_DATE, 'YYYY-MM-DD') AS REF_DATE, TRIM(A.CONFIRMED) AS CONFIRMED, TRIM(A.STATUS) AS STATUS,
                A.REMARKS, TRIM(A.DIVSN) AS DIVSN, TRIM(A.ANAL_CODE) AS ANAL_CODE, TRIM(A.SITE_CODE) AS SITE_CODE,
                (SELECT MAX(D.TRAN_ID) FROM BCS_RECEIPT_DISHNR D WHERE D.RECEIPT_NO = A.TRAN_ID) AS DISH_ID,
                (SELECT MAX(TRIM(D.CONFIRMED)) FROM BCS_RECEIPT_DISHNR D WHERE D.RECEIPT_NO = A.TRAN_ID) AS DISH_CONF
           FROM BCS_RECEIPT A LEFT JOIN BCS_CUSTOMER B ON B.CUST_CODE = A.CUST_CODE
          WHERE A.TRAN_ID = :p_id AND A.SITE_CODE = :p_site",
        [':p_id' => $tranId, ':p_site' => $site]
    );
    if (empty($r)) {
        return null;
    }
    $t = fn($c) => eppRcpT($r[0][$c] ?? '');
    $status = eppRcpStatus($t('STATUS'), $t('CONFIRMED'));
    return [
        'id' => $t('TRAN_ID'), 'date' => $t('TRAN_DATE'), 'mode' => $t('RCP_MODE'), 'cust' => $t('CUST_CODE'),
        'custText' => $t('CUST_TEXT'), 'custName' => $t('CUST_NAME'), 'custBank' => $t('CUST_BANK_REF'), 'bank' => $t('BANK_CODE'),
        'acct' => $t('ACCT_CODE_BAL'), 'cctr' => $t('CCTR_CODE_BAL'), 'amount' => $t('NET_AMT'), 'rndAcct' => $t('ACCT_CODE_RND'),
        'rnd' => $t('RND_AMT'), 'refNo' => $t('REF_NO'), 'refDate' => $t('REF_DATE'), 'remarks' => $t('REMARKS'),
        'divsn' => $t('DIVSN'), 'anal' => $t('ANAL_CODE'), 'site' => $t('SITE_CODE'), 'status' => $status,
        'statusText' => EPP_RCP_STATUS[$status] ?? $status, 'confirmed' => $t('CONFIRMED'),
        'dishonour' => $t('DISH_ID') === '' ? null : ['id' => $t('DISH_ID'), 'confirmed' => $t('DISH_CONF')],
    ];
}

/**
 * The receipt's bills, as the old page's table: {rows: [{series, seriesText, refNo, refDate, divsn, billAmt, acct, dr, cr}],
 * dr, cr, advance (the authorized receipt's remaining-amount row)}.
 */
function eppRcpLines(string $tranId): array
{
    $n = EPP_RCP_NUM;
    $rows = multiRec(
        "SELECT * FROM (
            SELECT R.REF_SER_ORG AS SER, R.REF_NO, TO_CHAR(R.TRAN_DATE, 'DD-Mon-YYYY') AS DT, R.DIVSN, TO_CHAR(ABS(R.TOT_AMT), {$n}) AS BILL,
                   TRIM(R.ACCT_CODE) AS ACCT, A.DESCR AS ACCT_DESC, TO_CHAR(ABS(D.RCP_AMT), {$n}) AS AMT, TRIM(D.DRCR_FLAG) AS FL, R.TRAN_ID AS K
              FROM BCS_RECEIVABLES R
              JOIN BCS_RECEIPT_DETAILS D ON D.REF_NO = R.TRAN_ID
              LEFT JOIN BCS_ACCOUNTS A ON TRIM(A.ACCT_CODE) = TRIM(R.ACCT_CODE)
             WHERE D.TRAN_ID = :p_id
            UNION
            SELECT 'S-INV' AS SER, P.DESP_ID AS REF_NO, TO_CHAR(P.DESP_DATE, 'DD-Mon-YYYY') AS DT, SO.DIVSN,
                   TO_CHAR(ABS(ROUND(P.TOT_VALUE)), {$n}) AS BILL, TRIM(D.ACCT_CODE_AR) AS ACCT, A.DESCR AS ACCT_DESC,
                   TO_CHAR(ABS(D.RCP_AMT), {$n}) AS AMT, TRIM(D.DRCR_FLAG) AS FL, P.DESP_ID AS K
              FROM BCS_SO_DESPATCH P
              JOIN BCS_SALES_ORDER SO ON SO.SALE_ORDER = P.SORD_NO
              JOIN BCS_RECEIPT_DETAILS D ON D.REF_NO = P.DESP_ID
              LEFT JOIN BCS_ACCOUNTS A ON TRIM(A.ACCT_CODE) = TRIM(D.ACCT_CODE_AR)
             WHERE D.TRAN_ID = :p_id2
         ) ORDER BY SER, K",
        [':p_id' => $tranId, ':p_id2' => $tranId]
    ) ?: [];
    $dr = 0.0;
    $cr = 0.0;
    $out = [];
    foreach ($rows as $r) {
        $amt = (float)$r['AMT'];
        $isCr = eppRcpT($r['FL']) === 'C';
        $isCr ? $cr += $amt : $dr += $amt;
        $out[] = [
            'series' => eppRcpT($r['SER']), 'refNo' => eppRcpT($r['REF_NO']), 'refDate' => eppRcpT($r['DT']),
            'divsn' => eppRcpT($r['DIVSN']), 'billAmt' => eppRcpT($r['BILL']),
            'acct' => eppRcpT($r['ACCT']) . (eppRcpT($r['ACCT_DESC']) !== '' ? ' - ' . eppRcpT($r['ACCT_DESC']) : ''),
            'dr' => $isCr ? '' : eppRcpMoney($amt), 'cr' => $isCr ? eppRcpMoney($amt) : '',
        ];
    }
    $adv = eppRcpT(multiRec(
        "SELECT TO_CHAR(RCP_AMT, {$n}) AS A FROM BCS_RECEIPT_DETAILS WHERE TRAN_ID = REF_NO AND TRAN_ID = :p_id",
        [':p_id' => $tranId]
    )[0]['A'] ?? '');
    return ['rows' => $out, 'dr' => eppRcpMoney($dr), 'cr' => eppRcpMoney($cr), 'advance' => $adv];
}

/** Receipt Amount + Rounding + credit bills - debit bills. */
function eppRcpUnadjusted(string $amount, string $rnd, array $lines): string
{
    return eppRcpMoney((float)$amount + (float)$rnd + (float)$lines['cr'] - (float)$lines['dr']);
}

/**
 * The bills the receipt can settle (Bill Details), as the old page: {dr: [...], cr: [...]} of
 * {key, series, seriesText, divsn, refNo, refDate, site, total, adjusted, max, amount, ticked, proforma}.
 */
function eppRcpBills(array $rcp, array $ctx): array
{
    $n = EPP_RCP_NUM;
    $mine = [];
    foreach (multiRec("SELECT REF_NO, TO_CHAR(ABS(RCP_AMT), {$n}) AS A FROM BCS_RECEIPT_DETAILS WHERE TRAN_ID = :p_id", [':p_id' => $rcp['id']]) ?: [] as $d) {
        $mine[eppRcpT($d['REF_NO'])] = eppRcpT($d['A']);
    }
    $rows = multiRec(
        "SELECT * FROM (
            SELECT R.TRAN_ID, R.REF_SER_ORG AS SER, R.REF_NO, TO_CHAR(R.REF_DATE, 'DD-Mon-YYYY') AS DT, TO_CHAR(R.TOT_AMT, {$n}) AS TOT,
                   TO_CHAR(NVL(R.ADJ_AMT, 0), {$n}) AS ADJ, TRIM(R.DIVSN) AS DIVSN, TRIM(R.SITE_CODE) AS SITE_CODE, 'I' AS FL
              FROM BCS_RECEIVABLES R
             WHERE R.SITE_CODE = :p_site
               AND R.CUST_CODE IN (SELECT CUST_CODE FROM BCS_SITE_CUSTOMER WHERE CUST_CODE = :p_cust
                                   UNION
                                   SELECT CUST_CODE FROM BCS_SITE_CUSTOMER
                                    WHERE REPT_GRP IN (SELECT REPT_GRP FROM BCS_SITE_CUSTOMER WHERE CUST_CODE = :p_cust2)
                                      AND SITE_CODE = :p_site2)
               AND ROUND(R.TOT_AMT, 2) - NVL(ROUND(R.ADJ_AMT, 2), 0) > 0
            UNION
            SELECT P.DESP_ID AS TRAN_ID, 'PROFORMA' AS SER, P.DESP_ID AS REF_NO, TO_CHAR(P.DESP_DATE, 'DD-Mon-YYYY') AS DT,
                   TO_CHAR(ROUND(NVL(P.TOT_VALUE, 0)), {$n}) AS TOT, TO_CHAR(0, {$n}) AS ADJ, NULL AS DIVSN,
                   TRIM(P.SITE_CODE) AS SITE_CODE, 'P' AS FL
              FROM BCS_SO_DESPATCH P
             WHERE P.PROFORMA_FLAG = 'Y' AND P.CUST_CODE = :p_cust3 AND P.CONFIRMED = 'N'
               AND P.SITE_CODE IN (SELECT SITE_CODE FROM BCS_SITE WHERE FIN_ENTITY = :p_fin)
         ) B
         WHERE NOT EXISTS (SELECT 1 FROM BCS_RECEIPT X JOIN BCS_RECEIPT_DETAILS Y ON Y.TRAN_ID = X.TRAN_ID
                            WHERE Y.REF_NO = B.TRAN_ID AND NVL(X.CONFIRMED, 'N') <> 'Y' AND X.TRAN_ID <> :p_id)
         ORDER BY FL DESC, SER, DIVSN, TRAN_ID",
        [
            ':p_site' => $ctx['site'], ':p_cust' => $rcp['cust'], ':p_cust2' => $rcp['cust'], ':p_site2' => $ctx['site'],
            ':p_cust3' => $rcp['cust'], ':p_fin' => $ctx['fin'], ':p_id' => $rcp['id'],
        ]
    ) ?: [];
    $sers = array_unique(array_map(fn($r) => eppRcpT($r['SER']), $rows));
    $names = [];
    if ($sers) {
        $b = [];
        foreach (array_values($sers) as $i => $s) {
            $b[":p_s{$i}"] = $s;
        }
        foreach (multiRec("SELECT TRIM(TRAN_REF) AS R, UPPER(DESCR) AS D FROM BCS_TRAN_REF WHERE TRAN_REF IN (" . implode(', ', array_keys($b)) . ")", $b) ?: [] as $x) {
            $names[eppRcpT($x['R'])] = eppRcpT($x['D']);
        }
    }
    $out = ['dr' => [], 'cr' => []];
    foreach ($rows as $r) {
        $ser = eppRcpT($r['SER']);
        $side = in_array($ser, EPP_RCP_CR, true) ? 'cr' : (in_array($ser, EPP_RCP_DR, true) ? 'dr' : null);
        if ($side === null) {
            continue;
        }
        $key = eppRcpT($r['TRAN_ID']);
        $max = eppRcpMoney((float)$r['TOT'] - (float)$r['ADJ']);
        $ticked = array_key_exists($key, $mine);
        $out[$side][] = [
            'key' => $key, 'series' => $ser, 'seriesText' => $ser === 'PROFORMA' ? 'PROFORMA INVOICE' : ($names[$ser] ?? $ser),
            'divsn' => eppRcpT($r['DIVSN']), 'refNo' => eppRcpT($r['REF_NO']), 'refDate' => eppRcpT($r['DT']),
            'site' => eppRcpT($r['SITE_CODE']), 'total' => eppRcpT($r['TOT']), 'adjusted' => eppRcpT($r['ADJ']), 'max' => $max,
            'amount' => $ticked && (float)$mine[$key] != 0.0 ? $mine[$key] : $max, 'ticked' => $ticked, 'proforma' => eppRcpT($r['FL']) === 'P',
        ];
    }
    return $out;
}

/** Whether the user may change the receipt here: a New receipt (not authorized, not sent). */
function eppRcpEditable(?array $rcp, bool $canEdit): bool
{
    return $canEdit && (!$rcp || $rcp['status'] === 'N');
}

/** The page's data. */
function eppRcpLoad(array $ctx, ?array $rcp, bool $canEdit, bool $withList = true): array
{
    $lines = $rcp ? eppRcpLines($rcp['id']) : ['rows' => [], 'dr' => '0.00', 'cr' => '0.00', 'advance' => ''];
    $editable = eppRcpEditable($rcp, $canEdit);
    return [
        'context'    => eppVchContextOut($ctx),
        'list'       => $withList ? eppRcpList($ctx) : [],
        'receipt'    => $rcp,
        'lines'      => $lines,
        'unadjusted' => $rcp ? eppRcpUnadjusted($rcp['amount'], $rcp['rnd'], $lines) : '0.00',
        'cctrs'      => $rcp ? eppRcpCctrs($rcp['acct']) : [],
        'sizes'      => eppRcpSizes(),
        'canEdit'    => $editable,
        'canAdd'     => $canEdit,
        'canSend'    => $editable && $rcp !== null,
        'canPrint'   => $rcp !== null && $rcp['confirmed'] === 'Y',
    ] + ($rcp ? eppRcpCustRefs($rcp['cust'], $ctx['site']) : ['custBanks' => [], 'cheques' => []]) + eppRcpLists($ctx['site']);
}

/** A new receipt number (series RV of the site and year), or stops when the series isn't set up. */
function eppRcpNewId(array $ctx): string
{
    $no = eppRcpT(multiRec(
        "SELECT utility_proc.get_tranId(:p_site, :p_yr, :p_ref) AS T FROM DUAL",
        [':p_site' => $ctx['site'], ':p_yr' => $ctx['year'], ':p_ref' => EPP_RCP_REF]
    )[0]['T'] ?? '');
    if ($no === '') {
        error_log("eppRcpNewId: utility_proc.get_tranId('{$ctx['site']}', '{$ctx['year']}', 'RV') returned no number");
        eppRcpFail("The number series RV isn't set up for {$ctx['site']} in year {$ctx['year']} (BCS_TRAN_SEQ). Please ask IT to add it.", [], 500);
    }
    return $no;
}

/**
 * Saves a new receipt ($rcp null) or the open New one; returns its TRAN_ID. Doesn't commit.
 * Field errors: date, cust, mode, custBank, bank, acct, cctr, refNo, refDate, amount, anal, divsn, remarks, rndAcct, rnd.
 */
function eppRcpSave(?array $rcp, array $in, array $ctx, string $empCode): string
{
    if ($rcp && $rcp['status'] !== 'N') {
        eppRcpFail("Receipt {$rcp['id']} was sent for authorization; it can't be changed now.", [], 409);
    }
    $v = fn($k) => eppRcpT($in[$k] ?? '');
    $sizes = eppRcpSizes();
    $lists = eppRcpLists($ctx['site']);
    $in_ = fn($val, $list) => in_array($val, array_column($lists[$list], 'value'), true);
    $errors = [];

    $date = eppTsDate($v('date'));
    if (!$date) {
        $errors['date'] = $date === false ? "Please enter a valid date." : "Please enter the date.";
    } elseif ($date < $ctx['yearStart'] || ($ctx['yearEnd'] !== '' && $date > $ctx['yearEnd'])) {
        $errors['date'] = "The date must be within the EPP year {$ctx['year']}.";
    }
    $cust = null;
    if ($v('cust') === '') {
        $errors['cust'] = "Please select the customer.";
    } else {
        $cust = multiRec(
            "SELECT TRIM(A.ACCT_CODE_AR) AS AR, TRIM(A.CCTR_CODE_AR) AS CC
               FROM BCS_CUSTOMER A JOIN BCS_SITE_CUSTOMER B ON B.CUST_CODE = A.CUST_CODE AND B.SITE_CODE = :p_site
              WHERE A.CUST_CODE = :p_cust AND (A.STATUS = 'A' OR A.CUST_CODE = :p_keep)",
            [':p_site' => $ctx['site'], ':p_cust' => $v('cust'), ':p_keep' => $rcp['cust'] ?? '']
        )[0] ?? null;
        if (!$cust) {
            $errors['cust'] = "Please select a customer of your site from the list.";
        } elseif ($rcp && $v('cust') !== $rcp['cust'] && eppRcpLines($rcp['id'])['rows']) {
            $errors['cust'] = "This receipt has bill details of its customer: untick them in Bill Details before changing the customer.";
        }
    }
    foreach (['mode' => ['modes', 'receipt mode'], 'bank' => ['banks', 'bank / cash'], 'acct' => ['accounts', 'account'],
              'anal' => ['analysis', 'account analysis'], 'divsn' => ['divisions', 'division']] as $k => [$list, $what]) {
        if ($v($k) === '') {
            $errors[$k] = "Please select the {$what}.";
        } elseif (!$in_($v($k), $list) && $v($k) !== ($rcp[$k] ?? null)) {
            $errors[$k] = "Please select the {$what} from the list.";
        }
    }
    if ($v('cctr') === '') {
        $errors['cctr'] = "Please select the cost center.";
    } elseif ($v('acct') !== '' && !in_array($v('cctr'), array_column(eppRcpCctrs($v('acct')), 'value'), true)) {
        $errors['cctr'] = "Please select a cost center of the account.";
    }
    $refDate = eppTsDate($v('refDate'));
    if ($refDate === false) {
        $errors['refDate'] = "Please enter a valid reference / cheque date.";
    }
    if ($v('amount') === '' || !preg_match(EPP_RCP_AMOUNT_RE, $v('amount')) || (float)$v('amount') <= 0) {
        $errors['amount'] = "Please enter the receipt amount (more than 0, 2 decimals).";
    }
    foreach (['remarks' => 'remarks', 'refNo' => 'reference / cheque no', 'custBank' => 'customer bank'] as $k => $what) {
        if (mb_strlen($v($k)) > $sizes[$k]) {
            $errors[$k] = "The {$what} can be at most {$sizes[$k]} characters.";
        }
    }
    if ($v('remarks') === '') {
        $errors['remarks'] = "Please enter the remarks.";
    }
    // Rounding: only with bills (as the old page showed it); an amount needs its account.
    $rnd = '0';
    $rndAcct = '';
    if ($rcp && eppRcpLines($rcp['id'])['rows']) {
        $rnd = $v('rnd') === '' ? '0' : $v('rnd');
        $rndAcct = $v('rndAcct');
        if (!preg_match('/^-?\d{1,12}(\.\d{1,2})?$/', $rnd)) {
            $errors['rnd'] = "Please enter the rounding as an amount (2 decimals).";
        } elseif ((float)$rnd != 0.0 && $rndAcct === '') {
            $errors['rndAcct'] = "Please select the rounding account.";
        }
        if ($rndAcct !== '' && !$in_($rndAcct, 'accounts') && $rndAcct !== $rcp['rndAcct']) {
            $errors['rndAcct'] = "Please select the rounding account from the list.";
        }
    }
    if ($errors) {
        eppRcpFail(reset($errors), $errors);
    }

    $nul = fn($x) => $x === '' ? null : $x;
    $b = [
        ':p_date' => $date, ':p_mode' => $v('mode'), ':p_bank' => $v('bank'), ':p_cust' => $v('cust'), ':p_ref' => $nul($v('refNo')),
        ':p_rdate' => $refDate ?: null, ':p_curr' => $ctx['curr'], ':p_rate' => $ctx['rate'], ':p_acct' => $v('acct'),
        ':p_cctr' => $v('cctr'), ':p_amt' => $v('amount'), ':p_site' => $ctx['site'], ':p_fin' => $ctx['fin'],
        ':p_ar' => $nul($cust['AR']), ':p_arcc' => $nul($cust['CC']), ':p_racct' => $nul($rndAcct), ':p_rnd' => $rnd,
        ':p_cbank' => $nul($v('custBank')), ':p_div' => $v('divsn'), ':p_anal' => $v('anal'), ':p_rem' => $v('remarks'),
        ':p_by' => eppItemBy($empCode, 'BCS_RECEIPT', 'CHG_USER'),
    ];
    $set = [
        'TRAN_DATE' => "TO_DATE(:p_date, 'YYYY-MM-DD')", 'TRAN_TYPE' => "'RCP'", 'RCP_MODE' => ':p_mode', 'BANK_CODE' => ':p_bank',
        'CUST_CODE' => ':p_cust', 'REF_NO' => ':p_ref', 'REF_DATE' => "TO_DATE(:p_rdate, 'YYYY-MM-DD')", 'CURR_CODE' => ':p_curr',
        'EXCH_RATE' => eppRcpN(':p_rate'), 'ACCT_CODE_BAL' => ':p_acct', 'CCTR_CODE_BAL' => ':p_cctr', 'NET_AMT' => eppRcpN(':p_amt'),
        'SITE_CODE' => ':p_site', 'FIN_ENTITY' => ':p_fin', 'ACCT_CODE_AR' => ':p_ar', 'CCTR_CODE_AR' => ':p_arcc',
        'ACCT_CODE_RND' => ':p_racct', 'RND_AMT' => eppRcpN(':p_rnd'), 'CUST_BANK_REF' => ':p_cbank', 'DIVSN' => ':p_div',
        'ANAL_CODE' => ':p_anal', 'REMARKS' => ':p_rem', 'STATUS' => "'N'", 'CONFIRMED' => "'N'",
        'CHG_DATE' => 'SYSDATE', 'CHG_USER' => ':p_by',
    ];
    if ($rcp) {
        // As the old update: NET_AMT_BC follows the amount.
        $set['NET_AMT_BC'] = eppRcpN(':p_amt');
        $b[':p_id'] = $rcp['id'];
        $count = eppTaskExec(
            "UPDATE BCS_RECEIPT SET " . implode(', ', array_map(fn($c, $x) => "{$c} = {$x}", array_keys($set), $set)) . "
              WHERE TRAN_ID = :p_id AND NVL(TRIM(STATUS), 'N') = 'N' AND NVL(TRIM(CONFIRMED), 'N') <> 'Y'",
            $b
        );
        if ($count !== 1) {
            eppRcpFail("Receipt {$rcp['id']} was just sent or changed by someone else. Please reload the page.", [], 409);
        }
        return $rcp['id'];
    }
    $id = eppRcpNewId($ctx);
    $b[':p_id'] = $id;
    $set = ['TRAN_ID' => ':p_id'] + $set;
    eppTaskExec("INSERT INTO BCS_RECEIPT (" . implode(', ', array_keys($set)) . ") VALUES (" . implode(', ', $set) . ")", $b);
    return $id;
}

/**
 * Bill Details: the ticked bills ({key: amount}) become the receipt's detail rows (old saveDet); the rounding goes
 * back to 0. A bill's amount: more than 0, at most what is still open; what is left can't go below 0.
 */
function eppRcpSaveBills(array $rcp, array $ticks, array $ctx): void
{
    if ($rcp['status'] !== 'N') {
        eppRcpFail("Receipt {$rcp['id']} was sent for authorization; its bills can't be changed now.", [], 409);
    }
    $bills = eppRcpBills($rcp, $ctx);
    $byKey = [];
    foreach (['dr', 'cr'] as $side) {
        foreach ($bills[$side] as $bl) {
            $byKey[$bl['key']] = $bl + ['side' => $side];
        }
    }
    $errors = [];
    $dr = 0.0;
    $cr = 0.0;
    $picked = [];
    foreach ($ticks as $key => $amount) {
        $key = eppRcpT($key);
        $amount = eppRcpT($amount);
        $bl = $byKey[$key] ?? null;
        if (!$bl) {
            $errors["bill.{$key}"] = "Bill {$key} can no longer be adjusted here (settled, or on another receipt). Please reload.";
            continue;
        }
        if (!preg_match(EPP_RCP_AMOUNT_RE, $amount) || (float)$amount <= 0) {
            $errors["bill.{$key}"] = "Please enter the amount for bill {$bl['refNo']} (more than 0, 2 decimals).";
            continue;
        }
        if ((float)$amount > (float)$bl['max'] + 0.001) {
            $errors["bill.{$key}"] = "Bill {$bl['refNo']}: at most {$bl['max']} can be adjusted.";
            continue;
        }
        $bl['side'] === 'cr' ? $cr += (float)$amount : $dr += (float)$amount;
        $picked[] = [$bl, $amount];
    }
    if (!$errors && round((float)$rcp['amount'] + $cr - $dr, 2) < 0) {
        $errors['bills'] = "The bills ticked are more than the receipt amount plus the credits: what is left can't be below 0.";
    }
    if ($errors) {
        eppRcpFail(reset($errors), $errors);
    }

    $b = [':p_id' => $rcp['id']];
    eppTaskExec("DELETE FROM BCS_RECEIPT_DETAILS WHERE TRAN_ID = :p_id", $b);
    foreach ($picked as [$bl, $amount]) {
        $sign = $bl['side'] === 'cr' ? -1 : 1;
        if ($bl['proforma']) {
            $src = multiRec(
                "SELECT D.DESP_ID AS K, 'S-INV' AS SER, TO_CHAR(D.DESP_DATE, 'YYYY-MM-DD') AS RDT, TO_CHAR(D.DESP_DATE, 'YYYY-MM-DD') AS DUE,
                        TRIM(D.CUST_CODE) AS CUST, TRIM(C.ACCT_CODE_AR) AS ACCT, TRIM(C.CCTR_CODE_AR) AS CCTR, NULL AS TAX,
                        TRIM(D.CURR_CODE) AS CURR, TO_CHAR(D.EXCH_RATE, 'FM9999999990.999999', 'NLS_NUMERIC_CHARACTERS=''.,''') AS RATE,
                        TO_CHAR(NVL(D.TOT_VALUE, 0), 'FM99999999999990.00', 'NLS_NUMERIC_CHARACTERS=''.,''') AS TOT
                   FROM BCS_SO_DESPATCH D JOIN BCS_CUSTOMER C ON C.CUST_CODE = D.CUST_CODE
                  WHERE D.DESP_ID = :p_k",
                [':p_k' => $bl['key']]
            )[0] ?? null;
        } else {
            $src = multiRec(
                "SELECT TRAN_ID AS K, REF_SER_ORG AS SER, TO_CHAR(REF_DATE, 'YYYY-MM-DD') AS RDT, TO_CHAR(DUE_DATE, 'YYYY-MM-DD') AS DUE,
                        TRIM(CUST_CODE) AS CUST, TRIM(ACCT_CODE) AS ACCT, TRIM(CCTR_CODE) AS CCTR,
                        TO_CHAR(TAX_AMT, 'FM99999999999990.00', 'NLS_NUMERIC_CHARACTERS=''.,''') AS TAX, TRIM(CURR_CODE) AS CURR,
                        TO_CHAR(EXCH_RATE, 'FM9999999990.999999', 'NLS_NUMERIC_CHARACTERS=''.,''') AS RATE,
                        TO_CHAR(TOT_AMT, 'FM99999999999990.00', 'NLS_NUMERIC_CHARACTERS=''.,''') AS TOT
                   FROM BCS_RECEIVABLES WHERE TRAN_ID = :p_k",
                [':p_k' => $bl['key']]
            )[0] ?? null;
        }
        if (!$src) {
            eppRcpFail("Bill {$bl['refNo']} wasn't found. Please reload.", [], 409);
        }
        $t = fn($c) => eppRcpT($src[$c] ?? '');
        $d = [
            ':p_id' => $rcp['id'], ':p_ser' => $t('SER'), ':p_ref' => $bl['key'], ':p_rdt' => $t('RDT') ?: null,
            ':p_curr' => $t('CURR') ?: null, ':p_rate' => $t('RATE') ?: null, ':p_tax' => $t('TAX') ?: null,
            ':p_net' => eppRcpMoney((float)$t('TOT') * $sign), ':p_amt' => eppRcpMoney((float)$amount * $sign),
            ':p_cust' => $t('CUST') ?: null, ':p_due' => $t('DUE') ?: null, ':p_acct' => $t('ACCT') ?: null,
            ':p_cctr' => $t('CCTR') ?: null, ':p_fl' => $bl['side'] === 'cr' ? 'C' : 'D', ':p_line' => $bl['proforma'] ? 'P' : null,
        ];
        eppTaskExec(
            "INSERT INTO BCS_RECEIPT_DETAILS (TRAN_ID, REF_SER, REF_NO, REF_DATE, CURR_CODE, EXCH_RATE_RCV, TAX_AMT, EXCH_RATE,
                    NET_AMT, RCP_AMT, CUST_CODE, DUE_DATE, ACCT_CODE_AR, CCTR_CODE_AR, DRCR_FLAG, LINE_NO_REF)
             VALUES (:p_id, :p_ser, :p_ref, TO_DATE(:p_rdt, 'YYYY-MM-DD'), :p_curr, " . eppRcpN(':p_rate') . ", " . eppRcpN(':p_tax') . ",
                    " . eppRcpN(':p_rate') . ", " . eppRcpN(':p_net') . ", " . eppRcpN(':p_amt') . ", :p_cust, TO_DATE(:p_due, 'YYYY-MM-DD'),
                    :p_acct, :p_cctr, :p_fl, :p_line)",
            $d
        );
    }
    $z = [':p_id' => $rcp['id']];
    eppTaskExec("UPDATE BCS_RECEIPT SET RND_AMT = 0 WHERE TRAN_ID = :p_id", $z);
}

/** Send For Authorization (old sendAuth): STATUS 'T' and the "receipt" task. Doesn't commit. */
function eppRcpSend(array $rcp, string $empCode): void
{
    if ($rcp['status'] !== 'N') {
        eppRcpFail("Receipt {$rcp['id']} was already sent for authorization.", [], 409);
    }
    $lines = eppRcpLines($rcp['id']);
    $left = (float)eppRcpUnadjusted($rcp['amount'], $rcp['rnd'], $lines);
    if (!$lines['rows'] && !($rcp['divsn'] !== '' && $left > 0)) {
        eppRcpFail("Please add the bill details first (or a division, for an advance).");
    }
    if ($left < 0) {
        eppRcpFail("The bills are more than the receipt amount: the unadjusted amount can't be below 0. Please change the bill details.");
    }
    $b = [':p_id' => $rcp['id']];
    if (eppTaskExec("UPDATE BCS_RECEIPT SET STATUS = 'T' WHERE TRAN_ID = :p_id AND NVL(TRIM(STATUS), 'N') = 'N' AND NVL(TRIM(CONFIRMED), 'N') <> 'Y'", $b) !== 1) {
        eppRcpFail("Receipt {$rcp['id']} was just sent or changed by someone else. Please reload the page.", [], 409);
    }
    $taskId = eppTaskRaise(EPP_RCP_TASK, $rcp['id'], $rcp['custName'] !== '' ? $rcp['custName'] : $rcp['cust'], $empCode, null, $rcp['site']);
    if ($taskId === null) {
        eppRcpFail("The receipt authorization task isn't set up. Please contact IT.", [], 500);
    }
}
