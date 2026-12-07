<?php
/*
 * EPP > System > Data Process > Despatch (old despatch_correction.php / despatch_correction_sv.php).
 *
 * Corrects the rates of a confirmed despatch (sales invoice, series S-INV) of the EPP site and
 * year that still has an open receivable, as the old page:
 * - tick a line to change its Rate and Clg Rate; its scheme discount and tax are worked out
 *   again (utility_proc.get_tax_inv_ins, as before) and shown at once - nothing is saved yet;
 * - Save, in one transaction: the lines, the invoice lines and totals, the despatch value, the
 *   GL posting (reversed with bcs_gentran.gentran_reverse and made again with getInv_Param_Val /
 *   gentran) and the receivable / inter-branch collection (R-IBCA) amounts.
 *
 * Differences from the old page:
 * - the preview of a line's tax is rolled back (the old page saved the tax rows at once);
 * - each invoice line gets its own net amount (the old page saved a running total);
 * - the tax chapter / class / environment come from the line's own sale-order line (SODET_ID);
 * - everything is saved together or not at all (the GL posting must succeed).
 *
 * Access: users whose EPP profiles have the screen (despatch_correction.php).
 */

require_once __DIR__ . "/../item/itemCommon.php";

const EPP_DSP_SER = 'S-INV';

eppItemAccess($empCode, 'despatch_correction.php', 'Despatch correction');

/** The EPP site and year: [site, frDate, toDate, year]; stops when not chosen. */
function eppDspContext(): array
{
    $ctx = $_SESSION['epp_context'] ?? [];
    $site = (string)($ctx['site'] ?? '');
    if ($site === '' || empty($ctx['frDate']) || empty($ctx['toDate']) || empty($ctx['year'])) {
        apiResponse(false, "Please choose your EPP year and site first.", null, 400);
    }
    return [$site, (string)$ctx['frDate'], (string)$ctx['toDate'], (string)$ctx['year']];
}

/** Conditions of a despatch that can be corrected, as the old list (binds :p_site, :p_fr, :p_to). */
const EPP_DSP_OPEN = "D.SITE_CODE = :p_site AND D.CONFIRMED = 'Y'
    AND D.DESP_DATE BETWEEN TO_DATE(:p_fr, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD')
    AND EXISTS (SELECT 1 FROM BCS_RECEIVABLES R WHERE R.REF_NO = D.DESP_ID AND NVL(R.TOT_AMT - R.ADJ_AMT, 0) <> 0)";

/** Despatches that can be corrected, latest first: [{value, label}]. */
function eppDspList(): array
{
    [$site, $fr, $to] = eppDspContext();
    return array_map(fn($r) => [
        'value' => trim((string)$r['DESP_ID']),
        'label' => trim((string)$r['DESP_ID']) . ' - ' . trim((string)$r['CUST_CODE']) . ' - ' . trim((string)($r['CUST_NAME'] ?? '')),
    ], multiRec(
        "SELECT D.DESP_ID, D.CUST_CODE, C.CUST_NAME
           FROM BCS_SO_DESPATCH D JOIN BCS_CUSTOMER C ON C.CUST_CODE = D.CUST_CODE
          WHERE " . EPP_DSP_OPEN . "
          ORDER BY D.DESP_ID DESC",
        [':p_site' => $site, ':p_fr' => $fr, ':p_to' => $to]
    ) ?: []);
}

/** Number as text without trailing zeros ("" for null). */
function eppDspNum($v): string
{
    if ($v === null || $v === '') {
        return '';
    }
    $s = (string)$v;
    if (str_starts_with($s, '.')) {
        $s = '0' . $s;
    } elseif (str_starts_with($s, '-.')) {
        $s = '-0' . substr($s, 1);
    }
    return str_contains($s, '.') ? rtrim(rtrim($s, '0'), '.') : $s;
}

/** Whether rounding of the net amount is on (BCS_SYS_PARAMS acct_rnd has a value), as before. */
function eppDspRounding(): bool
{
    $r = multiRec("SELECT VALUE FROM BCS_SYS_PARAMS WHERE KEY = 'acct_rnd'");
    return trim((string)($r[0]['VALUE'] ?? '')) !== '';
}

/**
 * The despatch's lines with what the correction needs:
 * [{id, itemCode, itemDescr, lotNo, qty, rate, rateClg, schemeDisc, taxAmt, total,
 *   factor, qtyPerF, taxChap, taxClass, taxEnv}].
 * factor = the scheme's charged + free quantity per unit (0 = no scheme), as the old page.
 */
function eppDspLines(string $despId, string $sordNo): array
{
    return array_map(fn($d) => [
        'id'         => (string)$d['ID'],
        'itemCode'   => trim((string)$d['ITEM_CODE']),
        'itemDescr'  => trim((string)($d['DESCR'] ?? '')),
        'lotNo'      => trim((string)($d['LOT_NO'] ?? '')),
        'qty'        => eppDspNum($d['QUANTITY']),
        'rate'       => eppDspNum($d['RATE_STDUOM']),
        'rateClg'    => eppDspNum($d['RATE_CLG']),
        'schemeDisc' => eppDspNum($d['SCHEME_DISC']),
        'taxAmt'     => eppDspNum($d['TAX_AMT']),
        'total'      => eppDspNum(round((float)$d['QUANTITY'] * (float)$d['RATE_STDUOM'] - (float)$d['SCHEME_DISC'] + (float)$d['TAX_AMT'], 2)),
        'factor'     => (float)($d['QTY_C'] ?? 0) + (float)($d['QTY_F'] ?? 0),
        'qtyPerF'    => (float)($d['QTY_F'] ?? 0),
        'taxChap'    => trim((string)($d['TAX_CHAP'] ?? '')),
        'taxClass'   => trim((string)($d['TAX_CLASS'] ?? '')),
        'taxEnv'     => trim((string)($d['TAX_ENV'] ?? '')),
    ], multiRec(
        "SELECT X.*,
                (SELECT MAX(B.QTY_PER) FROM BCS_SCHEME_DETAILS B WHERE B.BOM_CODE = X.SCHEME_CODE AND B.ITEM_CODE = X.ITEM_CODE AND B.NATURE = 'C') AS QTY_C,
                (SELECT MAX(B.QTY_PER) FROM BCS_SCHEME_DETAILS B WHERE B.BOM_CODE = X.SCHEME_CODE AND B.ITEM_CODE = X.ITEM_CODE AND B.NATURE = 'F') AS QTY_F
           FROM (
             SELECT DD.ID, DD.ITEM_CODE, I.DESCR, DD.LOT_NO, DD.QUANTITY, NVL(DD.RATE_STDUOM, 0) AS RATE_STDUOM,
                    NVL(DD.RATE_CLG, 0) AS RATE_CLG, NVL(DD.SCHEME_DISC, 0) AS SCHEME_DISC, NVL(DD.TAX_AMT, 0) AS TAX_AMT,
                    -- The line's own sale-order line; without one, the order's first line of the item (old page).
                    NVL(S.TAX_CHAP, (SELECT S2.TAX_CHAP FROM BCS_SO_DETAILS S2 WHERE S2.ID = (SELECT MIN(S3.ID) FROM BCS_SO_DETAILS S3 WHERE S3.SALE_ORDER = :p_so AND S3.ITEM_CODE = DD.ITEM_CODE))) AS TAX_CHAP,
                    NVL(S.TAX_CLASS, (SELECT S2.TAX_CLASS FROM BCS_SO_DETAILS S2 WHERE S2.ID = (SELECT MIN(S3.ID) FROM BCS_SO_DETAILS S3 WHERE S3.SALE_ORDER = :p_so AND S3.ITEM_CODE = DD.ITEM_CODE))) AS TAX_CLASS,
                    NVL(S.TAX_ENV, (SELECT S2.TAX_ENV FROM BCS_SO_DETAILS S2 WHERE S2.ID = (SELECT MIN(S3.ID) FROM BCS_SO_DETAILS S3 WHERE S3.SALE_ORDER = :p_so AND S3.ITEM_CODE = DD.ITEM_CODE))) AS TAX_ENV,
                    (SELECT MAX(SI.SCHEME_CODE) FROM BCS_SO_ITEMS SI
                      WHERE SI.SALE_ORDER = :p_so AND SI.ITEM_CODE = DD.ITEM_CODE
                        AND SI.ITEM_REF = TO_CHAR(DD.SODET_ID) AND SI.NATURE = 'F') AS SCHEME_CODE
               FROM BCS_DESPATCH_DETAILS DD
               LEFT JOIN BCS_ITEM I ON I.ITEM_CODE = DD.ITEM_CODE
               LEFT JOIN BCS_SO_DETAILS S ON S.ID = DD.SODET_ID
              WHERE DD.DESP_ID = :p_id
           ) X
          ORDER BY X.ID",
        [':p_id' => $despId, ':p_so' => $sordNo]
    ) ?: []);
}

/**
 * One despatch that can be corrected, or null:
 * {despId, date, dateIso, sordNo, custCode, custName, amount, adjusted, glAmount, needsProcess,
 *  rounding, lines, taxes: [{descr, amount, inTotal}], creditNotes: [{refNo, invoice, amount}],
 *  totals: {scheme, tax, gross, round, net}}.
 * Lines carry only what the page shows (scheme / tax set-up stays on the server).
 */
function eppDspGet(string $despId, bool $withPrivate = false): ?array
{
    [$site, $fr, $to] = eppDspContext();
    $rows = multiRec(
        "SELECT D.DESP_ID, TO_CHAR(D.DESP_DATE, 'DD-Mon-YYYY') AS DESP_TXT, TO_CHAR(D.DESP_DATE, 'YYYY-MM-DD') AS DESP_ISO,
                D.SORD_NO, D.CUST_CODE, C.CUST_NAME,
                TO_CHAR(O.ORDER_DATE, 'YYYY-MM-DD') AS ORDER_ISO,
                (SELECT MAX(R.TOT_AMT) FROM BCS_RECEIVABLES R WHERE R.REF_NO = D.DESP_ID AND R.TRAN_SER = 'S-INV') AS TOT_AMT,
                (SELECT MAX(R.ADJ_AMT) FROM BCS_RECEIVABLES R WHERE R.REF_NO = D.DESP_ID AND R.TRAN_SER = 'S-INV') AS ADJ_AMT,
                (SELECT SUM(G.CR_AMT) FROM BCS_GL_TRACE G WHERE G.REF_ID = D.DESP_ID AND G.REF_SER = 'S-INV') AS GL_AMT
           FROM BCS_SO_DESPATCH D
           JOIN BCS_CUSTOMER C ON C.CUST_CODE = D.CUST_CODE
           LEFT JOIN BCS_SALES_ORDER O ON O.SALE_ORDER = D.SORD_NO
          WHERE D.DESP_ID = :p_id AND " . EPP_DSP_OPEN,
        [':p_id' => $despId, ':p_site' => $site, ':p_fr' => $fr, ':p_to' => $to]
    );
    if (empty($rows)) {
        return null;
    }
    $r = $rows[0];
    $sordNo = trim((string)$r['SORD_NO']);
    $lines = eppDspLines($despId, $sordNo);

    // Tax breakup, as the old page (orders before the data move date have their tax rows moved).
    $moveDate = trim((string)(multiRec("SELECT VALUE FROM BCS_SYS_PARAMS WHERE KEY = 'data_move_date'")[0]['VALUE'] ?? ''));
    $orderIso = (string)($r['ORDER_ISO'] ?? '');
    $moved = $moveDate !== '' && $orderIso !== '' && strtotime($orderIso) < strtotime($moveDate);
    $taxTable = $moved ? 'BCS_TAX_TRAN_MOVED' : 'BCS_TAX_TRAN';
    $taxes = array_map(fn($t) => [
        'descr'   => trim((string)$t['DESCR']),
        'amount'  => eppDspNum($t['TAX_AMT']),
        'inTotal' => trim((string)$t['TAX_FORM']) !== 'N',
    ], multiRec(
        "SELECT * FROM (
            SELECT DECODE(D.TAX_TYPE, 'P', B.DESCR || ' @ ' || A.TAX_PERC || '% on ' || TRIM(TO_CHAR(SUM(A.TAXABLE_AMT), '99999990.00')), 'F', B.DESCR) AS DESCR,
                   A.TAX_FORM, A.TAX_CODE, A.TAX_SEQ, A.TAX_PERC, SUM(A.TAX_AMT) AS TAX_AMT, D.TAX_TYPE
              FROM {$taxTable} A, BCS_TAX_CODES B, BCS_TAX_SET C, BCS_TAX_SET_RATE D
             WHERE A.TRAN_ID = :p_id AND A.TAX_CODE = B.TAX_CODE AND C.TAX_CODE = A.TAX_CODE AND C.TAX_SET = D.TAX_SET
               AND NVL(TO_DATE(:p_od, 'YYYY-MM-DD'), TRUNC(SYSDATE)) BETWEEN D.EFF_FROM AND NVL(D.EFF_TO, DATE '3000-03-31')
             GROUP BY B.DESCR, A.TAX_CODE, A.TAX_SEQ, A.TAX_PERC, D.TAX_TYPE, A.TAX_FORM
         ) Z WHERE Z.TAX_AMT <> 0 ORDER BY TO_NUMBER(Z.TAX_SEQ)",
        [':p_id' => $despId, ':p_od' => $orderIso]
    ) ?: []);

    $gross = round(array_sum(array_map(fn($l) => (float)$l['total'], $lines)), 2);

    // Credit notes of the customer against this invoice (same division), as the old page.
    $divs = multiRec(
        "SELECT ITM.PHY_ATTRIB_4 AS DIV FROM BCS_DESPATCH_DETAILS D JOIN BCS_ITEM ITM ON D.ITEM_CODE = ITM.ITEM_CODE
          WHERE D.DESP_ID = :p_id GROUP BY ITM.PHY_ATTRIB_4",
        [':p_id' => $despId]
    ) ?: [];
    $divsn = count($divs) === 1 ? (string)$divs[0]['DIV'] : 'SDL';
    $creditNotes = [];
    $left = $gross;
    foreach (multiRec(
        "SELECT DISTINCT R.REF_NO, ADJ.ADJ_AMT AS TOTAMT, R.SALE_ORDER
           FROM BCS_RECEIVABLES R
           JOIN BCS_MISC_DRCR_RCP CR ON R.REF_NO = CR.TRAN_ID
           JOIN BCS_RECEIVABLES_ADJ ADJ ON CR.TRAN_ID = ADJ.TRAN_ID_RCV
           JOIN BCS_RECEIVABLES INVR ON INVR.TRAN_ID = ADJ.REF_NO
          WHERE R.CUST_CODE = :p_cust AND CR.TRAN_TYPE = 'CD' AND INVR.REF_NO = :p_id AND R.DIVSN = :p_div
          ORDER BY R.REF_NO",
        [':p_cust' => trim((string)$r['CUST_CODE']), ':p_id' => $despId, ':p_div' => $divsn]
    ) ?: [] as $c) {
        if ($left > (float)$c['TOTAMT']) {
            $creditNotes[] = ['refNo' => trim((string)$c['REF_NO']), 'invoice' => trim((string)($c['SALE_ORDER'] ?? '')), 'amount' => eppDspNum($c['TOTAMT'])];
            $left -= (float)$c['TOTAMT'];
        }
    }

    $rounding = eppDspRounding();
    $rnd = $rounding ? round(round($gross) - $gross, 2) : 0.0;
    $net = round($gross + $rnd, 2);
    $gl = $r['GL_AMT'];

    return [
        'despId'       => trim((string)$r['DESP_ID']),
        'date'         => (string)$r['DESP_TXT'],
        'dateIso'      => (string)$r['DESP_ISO'],
        'sordNo'       => $sordNo,
        'custCode'     => trim((string)$r['CUST_CODE']),
        'custName'     => trim((string)($r['CUST_NAME'] ?? '')),
        'amount'       => eppDspNum($r['TOT_AMT']),
        'adjusted'     => eppDspNum($r['ADJ_AMT']),
        'glAmount'     => eppDspNum($gl),
        // The GL credit total doesn't match the net amount.
        'needsProcess' => $gl === null || abs((float)$gl - $net) > 0.005,
        'rounding'     => $rounding,
        'lines'        => $withPrivate ? $lines : array_map(fn($l) => array_intersect_key($l, array_flip(
            ['id', 'itemCode', 'itemDescr', 'lotNo', 'qty', 'rate', 'rateClg', 'schemeDisc', 'taxAmt', 'total']
        )) + ['hasScheme' => $l['factor'] > 0], $lines),
        'taxes'        => $taxes,
        'creditNotes'  => $creditNotes,
        'totals'       => [
            'scheme' => eppDspNum(round(array_sum(array_map(fn($l) => (float)$l['schemeDisc'], $lines)), 2)),
            'tax'    => eppDspNum(round(array_sum(array_map(fn($l) => (float)$l['taxAmt'], $lines)), 2)),
            'gross'  => eppDspNum($gross),
            'round'  => eppDspNum($rnd),
            'net'    => eppDspNum($net),
        ],
    ];
}

/** Checks a typed rate: '' when fine. */
function eppDspRateError(string $value, string $label): string
{
    if ($value === '') {
        return "Please enter the {$label}.";
    }
    $e = eppItemNumError($value, [15, 4], $label);
    if ($e !== '') {
        return $e;
    }
    return (float)$value < 0 ? ucfirst($label) . " can't be negative." : '';
}

/** Runs a PL/SQL block in the open transaction; OUT binds read back as text. Throws on an Oracle error. */
function eppDspPlsql(string $sql, array $binds, array $out = []): array
{
    global $sql___func___con;
    $stmt = oci_parse($sql___func___con, $sql);
    if (!$stmt) {
        throw new RuntimeException(oci_error($sql___func___con)['message'] ?? 'Unable to prepare the call.');
    }
    foreach ($out as $name) {
        $binds[$name] = '';
    }
    foreach (array_keys($binds) as $name) {
        oci_bind_by_name($stmt, $name, $binds[$name], in_array($name, $out, true) ? 60 : -1);
    }
    if (!@oci_execute($stmt, OCI_NO_AUTO_COMMIT)) {
        $error = oci_error($stmt) ?: [];
        oci_free_statement($stmt);
        throw new RuntimeException($error['message'] ?? 'Unable to run the call.', (int)($error['code'] ?? 0));
    }
    oci_free_statement($stmt);
    return $binds;
}

/**
 * Works out a line's scheme discount and tax for the given rates, as the old page: the scheme's
 * free share is taken off the amount, and utility_proc.get_tax_inv_ins (which replaces the line's
 * tax rows - inside the open transaction) is called with quantity 1 and the amounts.
 * Returns {schemeDisc, taxAmt, total} as numbers; throws RuntimeException when the tax fails.
 */
function eppDspWorkOut(array $line, string $despId, string $dateIso, string $finEntity, string $rate, string $rateClg, string $empCode): array
{
    $qty = (float)$line['qty'];
    $disc = $line['factor'] > 0 ? round(($qty * (float)$rate / $line['factor']) * $line['qtyPerF'], 2) : 0.0;
    $discClg = $line['factor'] > 0 ? round(($qty * (float)$rateClg / $line['factor']) * $line['qtyPerF'], 2) : 0.0;
    $taxable = round((float)$rate * $qty - $disc, 2);
    $taxableClg = round((float)$rateClg * $qty - $discClg, 2);

    $num = fn($b) => eppItemNumSql($b);
    $res = eppDspPlsql(
        "DECLARE vtax NUMBER; vgamt NUMBER; vedit VARCHAR2(10); vret NUMBER;
         BEGIN
           utility_proc.get_tax_inv_ins(:p_id, TO_DATE(:p_date, 'YYYY-MM-DD'), :p_item, :p_lot, :p_fin, 'S-INV',
                                        :p_chap, :p_class, :p_env, 1, {$num(':p_amt')}, {$num(':p_clg')},
                                        :p_user, :p_line, vtax, vgamt, vedit, vret);
           :o_ret := TO_CHAR(vret);
           :o_tax := TO_CHAR(NVL(vtax, 0), 'TM9', 'NLS_NUMERIC_CHARACTERS=''.,''');
         END;",
        [
            ':p_id' => $despId, ':p_date' => $dateIso, ':p_item' => $line['itemCode'], ':p_lot' => $line['lotNo'],
            ':p_fin' => $finEntity, ':p_chap' => $line['taxChap'], ':p_class' => $line['taxClass'], ':p_env' => $line['taxEnv'],
            ':p_amt' => number_format($taxable, 2, '.', ''), ':p_clg' => number_format($taxableClg, 2, '.', ''),
            ':p_user' => mb_substr(mb_strtoupper($empCode), 0, 10), ':p_line' => $line['id'],
        ],
        [':o_ret', ':o_tax']
    );
    if ((string)$res[':o_ret'] !== '1') {
        throw new RuntimeException("TAX: unable to work out the tax of line {$line['itemCode']}.");
    }
    $tax = round((float)$res[':o_tax'], 2);
    return ['schemeDisc' => $disc, 'taxAmt' => $tax, 'total' => round($taxable + $tax, 2)];
}

/** The site's finance entity and currency: [finEntity, currCode]. */
function eppDspFinEntity(string $site): array
{
    $r = multiRec(
        "SELECT S.FIN_ENTITY, F.CURR_CODE FROM BCS_SITE S JOIN BCS_FINENT F ON F.FIN_ENTITY = S.FIN_ENTITY WHERE S.SITE_CODE = :p_site",
        [':p_site' => $site]
    );
    return [trim((string)($r[0]['FIN_ENTITY'] ?? '')), trim((string)($r[0]['CURR_CODE'] ?? ''))];
}
