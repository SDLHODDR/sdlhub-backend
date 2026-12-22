<?php
/*
 * EPP > Sales > Transaction > SO Despatch (menu 76 so_despatch.php; old so_despatch.php / so_despatch_sv.php).
 * Task "sales_despatch" (PROG_URL so_despatch.php).
 *
 *   BCS_SO_DESPATCH       DESP_ID (utility_proc.get_tranId(site, year, the order category's invoice series: SO / SP SI,
 *                         MO MI, ZO ZI, EO EI, BO BI, TO TI; a proforma PR)), DESP_DATE, SORD_NO / SORD_DATE, CUST_CODE,
 *                         CUST_CODE_DLV, DLV_* (delivery address), GST_NO / DLV_GST_NO, ITYP_CODE (BCS_INVOICE_TYPE),
 *                         REMARKS, NO_ART, TOT_VALUE, REF_DATE (a proforma is valid till 5 working days on), INVOICE_NO /
 *                         PROFORMA_NO / PROFORMA_FLAG, CONFIRMED N / Y / X, STATUS N new / T sent / C authorized /
 *                         X cancelled.
 *   BCS_DESPATCH_DETAILS  a lot / bin of a sale order line (SODET_ID): QUANTITY, RATE_STDUOM (the order's price list
 *                         for the lot), RATE_CLG (the MRP list), SCHEME_DISC, TAX_AMT (utility_proc.get_tax_inv_ins; its
 *                         rows in BCS_TAX_TRAN), COST_RATE / MFG_DATE / EXP_DATE (stock balance), LOC_CODE (approved),
 *                         LINE_TYPE C, NO_ART (the line's articles).
 *   BCS_DESPATCH_LOG      the lines as they were before each Details save.
 *   BCS_TRAN_DECLARATION  the invoice's declarations (the site's S-INV declarations; the default ones on a new despatch).
 *
 * Flow, as the old page: pick an open authorized sale order and save (Invoice, or Proforma that can later be made an
 * invoice); Dispatch Details: per order line its lots / bins with stock (lots past the item's no-sale months left out),
 * ticking a lot fills what is still needed, and saving allocates the stock (store_bin_proc.alloct_stock_bal) and
 * works out each lot's scheme discount and tax; Declaration; Summary (lines, tax, credit notes, rounding, net) and
 * Send For Authorization (task "sales_despatch"). Authorizing (despPost.php) posts the invoice; rejecting sets it
 * back to New. Saving is blocked while an e-invoice task of the site has been pending for more than 5 days.
 *
 * Not carried over from the old page:
 * - the sale order can only change while the despatch has no lines (the old page offered only the current order then);
 * - Dispatch Details now also shows the lots already on this despatch when the stock procedure doesn't list them
 *   (they were fully allocated to it, so the old page dropped them on the next save);
 * - each lot's rate, scheme discount and tax are worked out again on the server when saving (the page's figures were
 *   saved as sent), and a lot can't take more than its balance nor a line more than is left to despatch;
 * - the tax summary no longer counts a tax twice when its code is in two tax sets;
 * - only a New despatch can change (the old Declaration tab saved on a sent one too);
 * - a proforma can't be sent (as before, the button was hidden), now also refused on the server.
 */

require_once __DIR__ . "/soCommon.php";          // eppSo* helpers, eppPo*, eppTaskFlow, eppPurPlsql, eppItemNumSql
require_once __DIR__ . "/../stores/lotBins.php"; // eppAdiProcList, eppLotNumSql

const EPP_SDP_PROC = 'so_despatch.php';
const EPP_SDP_SCREEN = 'SO Despatch';
const EPP_SDP_TASK = 'sales_despatch';
const EPP_SDP_SERIES = ['SO' => 'SI', 'SP' => 'SI', 'MO' => 'MI', 'ZO' => 'ZI', 'EO' => 'EI', 'BO' => 'BI', 'TO' => 'TI'];
const EPP_SDP_STATUS = [
    'N' => 'New',
    'T' => 'Pending Authorization',
    'C' => 'Authorized',
    'X' => 'Cancelled',
];

/** 'edit' for users with the screen, 'view' for authorizers of the task; stops otherwise. */
function eppSdpAccess(string $empCode, bool $needEdit = false): string
{
    return eppItemAccess($empCode, EPP_SDP_PROC, EPP_SDP_SCREEN, EPP_SDP_TASK, $needEdit);
}

/** A number as text for eppItemNumSql (rounded to $dec decimals). */
function eppSdpN($v, int $dec = 4): string
{
    $s = number_format(round((float)$v, $dec), $dec, '.', '');
    return $s === '-0.' . str_repeat('0', $dec) ? '0' : $s;
}

/** An amount with 2 decimals for the page. */
function eppSdpMoney($v): string
{
    return number_format(round((float)$v, 2), 2, '.', '');
}

/** A quantity for the page (up to 3 decimals, no trailing zeros). */
function eppSdpQty($v): string
{
    $s = number_format(round((float)$v, 3), 3, '.', '');
    $s = rtrim(rtrim($s, '0'), '.');
    return $s === '-0' ? '0' : $s;
}

/** Oracle number as text with a point. */
function eppSdpNumSql(string $col): string
{
    return "TO_CHAR({$col}, 'TM9', 'NLS_NUMERIC_CHARACTERS=''.,''')";
}

/** Text column sizes of the despatch tables. */
function eppSdpSizes(): array
{
    return eppVndTextSizes(['BCS_SO_DESPATCH', 'BCS_TRAN_DECLARATION', 'BCS_SO_INVOICE_DETAILS', 'BCS_PO_RECEIPT']);
}

function eppSdpSize(string $table, string $column, int $fallback): int
{
    $n = eppSdpSizes()[$table][$column] ?? 0;
    return $n > 0 ? $n : $fallback;
}

/** Whether rounding of the net amount is on (BCS_SYS_PARAMS acct_rnd has a value), as the old page. */
function eppSdpRounding(): bool
{
    static $on = null;
    if ($on === null) {
        $on = eppSoT(multiRec("SELECT VALUE FROM BCS_SYS_PARAMS WHERE KEY = 'acct_rnd'")[0]['VALUE'] ?? '') !== '';
    }
    return $on;
}

/** Today's despatch date, or '' when today isn't in the chosen year. */
function eppSdpToday(): string
{
    [, $fr, $to] = eppPoYear();
    $today = date('Y-m-d');
    return ($fr !== '' && $today < $fr) || ($to !== '' && $today > $to) ? '' : $today;
}

/* ---------------------------------------------------------------- pickers */

/** The site's despatches of the year for the picker, latest first: [{value, label}]. */
function eppSdpList(string $site): array
{
    [, $fr, $to] = eppPoYear();
    if ($fr === '' || $to === '') {
        return [];
    }
    return eppPoOptions(
        "SELECT D.DESP_ID AS V,
                D.DESP_ID || ' - ' || D.CUST_CODE || ' - ' || C.CUST_NAME
                  || CASE WHEN D.PROFORMA_NO IS NOT NULL AND D.PROFORMA_NO <> D.DESP_ID THEN ' (Proforma: ' || D.PROFORMA_NO || ')' END AS D
           FROM BCS_SO_DESPATCH D JOIN BCS_CUSTOMER C ON C.CUST_CODE = D.CUST_CODE
          WHERE D.SITE_CODE = :p_site AND D.DESP_DATE BETWEEN TO_DATE(:p_fr, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD')
          ORDER BY D.DESP_ID DESC",
        [':p_site' => $site, ':p_fr' => $fr, ':p_to' => $to]
    );
}

/** Open authorized sale orders of the site that can be despatched (plus $keep): [{value, label}]. */
function eppSdpOrders(string $site, string $keep = ''): array
{
    return eppPoOptions(
        "SELECT S.SALE_ORDER AS V, S.SALE_ORDER || ' - ' || S.CUST_CODE || ' - ' || C.CUST_NAME AS D
           FROM BCS_SALES_ORDER S JOIN BCS_CUSTOMER C ON C.CUST_CODE = S.CUST_CODE
          WHERE S.SITE_CODE = :p_site AND (S.CONFIRMED = 'Y' AND S.STATUS = 'O' OR S.SALE_ORDER = :p_keep)
          ORDER BY S.SALE_ORDER DESC",
        [':p_site' => $site, ':p_keep' => $keep]
    );
}

/** Invoice types: [{value, label}]. */
function eppSdpInvTypes(): array
{
    return eppPoOptions("SELECT ITYP_CODE AS V, ITYP_DESC AS D FROM BCS_INVOICE_TYPE ORDER BY ITYP_ID");
}

/** Whether an e-invoice task of the site has been pending for more than 5 days (since 2024): saving is blocked. */
function eppSdpEInvPending(string $site): bool
{
    $master = eppTaskMaster('e_invoice');
    if (!$master || $site === '') {
        return false;
    }
    return (int)(multiRec(
        "SELECT COUNT(1) AS N FROM BCS_USER_TASKS
          WHERE TASK_ID = :p_tid AND STATUS = 'O' AND SITE_CODE = :p_site
            AND CREATED_ON BETWEEN DATE '2024-01-01' AND TRUNC(SYSDATE) - 5",
        [':p_tid' => (string)$master['ID'], ':p_site' => $site]
    )[0]['N'] ?? 0) > 0;
}

/* ---------------------------------------------------------------- the order */

/** A customer's billing address (BCS_CUSTOMER_ADDR with the bill flag) as bill* fields. */
function eppSdpBillAddress(string $cust): array
{
    $a = [];
    foreach (eppSoAddresses($cust) as $r) {
        if (($r['BILL_ADDR_FLAG'] ?? '') === 'Y') {
            $a = $r;
            break;
        }
    }
    return eppSoAddrFields($a, 'bill');
}

/** What a sale order fills into a despatch: customers, GST numbers, the billing and the order's delivery address. */
function eppSdpOrderInfo(string $soNo, string $site): ?array
{
    $o = multiRec(
        "SELECT S.SALE_ORDER, TO_CHAR(S.ORDER_DATE, 'YYYY-MM-DD') AS ORD_ISO, S.ORDER_CAT, S.CUST_CODE, S.CUST_CODE_BIL,
                S.CUST_CODE_DLV, S.DLV_ADD1, S.DLV_ADD2, S.DLV_ADD3, S.DLV_CITY, S.STATE_CODE_DLV, S.DLV_PIN, S.DLV_TELE1,
                S.DLV_TELE2, S.DLV_TELE3, S.DLV_EMAIL, S.COUNT_CODE_DLV, S.ALLOC_FLAG, S.CONFIRMED, NVL(TRIM(S.STATUS), 'N') AS ST,
                C.CUST_NAME, C.GST_NO, C1.CUST_NAME AS DLV_NAME, C1.GST_NO AS DLV_GST_NO, SD.DESCR AS DLV_STATE_DESC
           FROM BCS_SALES_ORDER S
           JOIN BCS_CUSTOMER C ON C.CUST_CODE = S.CUST_CODE
           JOIN BCS_CUSTOMER C1 ON C1.CUST_CODE = S.CUST_CODE_DLV
           LEFT JOIN BCS_STATE SD ON SD.STATE_CODE = S.STATE_CODE_DLV
          WHERE S.SALE_ORDER = :p_so AND S.SITE_CODE = :p_site",
        [':p_so' => $soNo, ':p_site' => $site]
    )[0] ?? null;
    if (!$o) {
        return null;
    }
    $g = fn($k) => eppSoT($o[$k] ?? '');
    $cat = $g('ORDER_CAT');
    return array_merge([
        'soNo'      => $g('SALE_ORDER'),
        'soDate'    => (string)$o['ORD_ISO'],
        'orderCat'  => $cat,
        'catText'   => EPP_SO_CATS[$cat] ?? $cat,
        'open'      => $g('CONFIRMED') === 'Y' && $o['ST'] === 'O',
        'proformaOrder' => $g('ALLOC_FLAG') === 'Y',
        'custCode'  => $g('CUST_CODE'),
        'custName'  => $g('CUST_NAME'),
        'dlvCust'   => $g('CUST_CODE_DLV'),
        'dlvName'   => $g('DLV_NAME'),
        'gstNo'     => $g('GST_NO'),
        'dlvGstNo'  => $g('DLV_GST_NO'),
        'dlvAdd1' => $g('DLV_ADD1'), 'dlvAdd2' => $g('DLV_ADD2'), 'dlvAdd3' => $g('DLV_ADD3'), 'dlvCity' => $g('DLV_CITY'),
        'dlvState' => $g('STATE_CODE_DLV'), 'dlvStateText' => $g('DLV_STATE_DESC'), 'dlvPin' => $g('DLV_PIN'),
        'dlvEmail' => trim((string)($o['DLV_EMAIL'] ?? '')), 'dlvTele1' => $g('DLV_TELE1'), 'dlvTele2' => $g('DLV_TELE2'),
        'dlvTele3' => $g('DLV_TELE3'), 'dlvCountry' => $g('COUNT_CODE_DLV'),
    ], eppSdpBillAddress($g('CUST_CODE_BIL') ?: $g('CUST_CODE')));
}

/* ---------------------------------------------------------------- the despatch */

/** The despatch's header row with its order's fields, or null. */
function eppSdpRow(string $despId): ?array
{
    if ($despId === '') {
        return null;
    }
    return multiRec(
        "SELECT D.DESP_ID, D.SITE_CODE, D.SORD_NO, D.CUST_CODE, D.CUST_CODE_DLV, D.DLV_ADD1, D.DLV_ADD2, D.DLV_ADD3, D.DLV_CITY,
                D.STATE_CODE_DLV, D.DLV_PIN, D.DLV_EMAIL, D.DLV_TELE1, D.DLV_TELE2, D.DLV_TELE3, D.COUNT_CODE_DLV, D.GST_NO,
                D.DLV_GST_NO, D.ITYP_CODE, D.REMARKS, D.INVOICE_NO, D.PROFORMA_NO, D.PROFORMA_FLAG, D.LR_NO,
                TO_CHAR(D.DESP_DATE, 'YYYY-MM-DD') AS DESP_ISO, TO_CHAR(D.REF_DATE, 'YYYY-MM-DD') AS REF_ISO,
                TO_CHAR(D.NO_ART) AS NO_ART, " . eppSdpNumSql('D.TOT_VALUE') . " AS TOT_TXT,
                NVL(TRIM(D.STATUS), 'N') AS ST, NVL(TRIM(D.CONFIRMED), 'N') AS CONF,
                C.CUST_NAME, DC.CUST_NAME AS DLV_NAME, SD.DESCR AS DLV_STATE_DESC,
                S.ORDER_CAT, S.ORDER_TYPE, S.ITEM_SER, S.PRICE_LIST, S.PRICE_LIST_CLG, S.DIVSN, S.CUST_CODE_BIL, S.ORDER_MODE,
                S.CR_TERM, S.PURC_ORDER, NVL(TRIM(S.STATUS), 'N') AS SO_ST, TO_CHAR(S.ORDER_DATE, 'YYYY-MM-DD') AS ORD_ISO
           FROM BCS_SO_DESPATCH D
           LEFT JOIN BCS_SALES_ORDER S ON S.SALE_ORDER = D.SORD_NO
           LEFT JOIN BCS_CUSTOMER C ON C.CUST_CODE = D.CUST_CODE
           LEFT JOIN BCS_CUSTOMER DC ON DC.CUST_CODE = D.CUST_CODE_DLV
           LEFT JOIN BCS_STATE SD ON SD.STATE_CODE = D.STATE_CODE_DLV
          WHERE D.DESP_ID = :p_id",
        [':p_id' => $despId]
    )[0] ?? null;
}

/** Whether the despatch is a proforma (not yet an invoice). */
function eppSdpIsProforma(array $d): bool
{
    return eppSoT($d['PROFORMA_FLAG'] ?? '') === 'Y';
}

/** The despatch of the request at the login site and New (editable); stops otherwise. */
function eppSdpEditable(string $despId, string $site): array
{
    $d = eppSdpRow($despId);
    if (!$d || eppSoT($d['SITE_CODE']) !== $site) {
        apiResponse(false, "This despatch wasn't found for the chosen company.", null, 404);
    }
    if ($d['ST'] !== 'N') {
        $what = EPP_SDP_STATUS[$d['ST']] ?? $d['ST'];
        apiResponse(false, "This despatch is {$what} and can't be changed.", eppSdpLoad($despId), 409);
    }
    return $d;
}

function eppSdpLock(string $despId): void
{
    $b = [':p_id' => $despId];
    eppTaskExec("UPDATE BCS_SO_DESPATCH SET DESP_ID = DESP_ID WHERE DESP_ID = :p_id", $b);
}

/** Number of lot lines on the despatch. */
function eppSdpLineCount(string $despId): int
{
    return (int)(multiRec("SELECT COUNT(1) AS N FROM BCS_DESPATCH_DETAILS WHERE DESP_ID = :p_id", [':p_id' => $despId])[0]['N'] ?? 0);
}

/** The division of the summary (the order's, else the items' PHY_ATTRIB_4 when they share one, else SDL), as the old page. */
function eppSdpSummaryDivision(array $d): string
{
    $div = eppSoT($d['DIVSN'] ?? '');
    if ($div !== '') {
        return $div;
    }
    $rows = multiRec(
        "SELECT I.PHY_ATTRIB_4 AS DV FROM BCS_DESPATCH_DETAILS D JOIN BCS_ITEM I ON I.ITEM_CODE = D.ITEM_CODE
          WHERE D.DESP_ID = :p_id GROUP BY I.PHY_ATTRIB_4",
        [':p_id' => eppSoT($d['DESP_ID'])]
    ) ?: [];
    return count($rows) === 1 ? eppSoT($rows[0]['DV']) : 'SDL';
}

/**
 * Credit notes against the invoice, as the Summary: authorized, those it adjusted; else the customer's open credit notes
 * (CD, credit) of the site and division, taken while the amount left is more than the note: [{tranId, refNo, saleOrder, amount}].
 */
function eppSdpCreditNotes(string $despId, string $cust, string $site, string $divsn, bool $confirmed, float $gross): array
{
    if ($confirmed) {
        return array_map(fn($r) => [
            'tranId' => '', 'refNo' => eppSoT($r['REF_NO']), 'saleOrder' => eppSoT($r['SALE_ORDER']),
            'amount' => eppSdpMoney(eppPoNumText($r['AMT'])),
        ], multiRec(
            "SELECT DISTINCT R.REF_NO, R.SALE_ORDER, " . eppSdpNumSql('ADJ.ADJ_AMT') . " AS AMT
               FROM BCS_RECEIVABLES R
               JOIN BCS_MISC_DRCR_RCP CR ON R.REF_NO = CR.TRAN_ID
               JOIN BCS_RECEIVABLES_ADJ ADJ ON CR.TRAN_ID = ADJ.TRAN_ID_RCV
               JOIN BCS_RECEIVABLES INVR ON INVR.TRAN_ID = ADJ.REF_NO
              WHERE R.CUST_CODE = :p_cust AND CR.TRAN_TYPE = 'CD' AND INVR.REF_NO = :p_id AND R.DIVSN = :p_div
              ORDER BY R.REF_NO",
            [':p_cust' => $cust, ':p_id' => $despId, ':p_div' => $divsn]
        ) ?: []);
    }
    $left = $gross;
    $out = [];
    foreach (multiRec(
        "SELECT R.TRAN_ID, R.REF_NO, R.SALE_ORDER, " . eppSdpNumSql('R.TOT_AMT - NVL(R.ADJ_AMT, 0)') . " AS AMT
           FROM BCS_RECEIVABLES R JOIN BCS_MISC_DRCR_RCP CR ON R.REF_NO = CR.TRAN_ID
          WHERE R.CUST_CODE = :p_cust AND CR.TRAN_TYPE = 'CD' AND R.TOT_AMT <> R.ADJ_AMT
            AND R.SITE_CODE = :p_site AND CR.DRCR_FLAG = 'C' AND R.DIVSN = :p_div
          ORDER BY R.REF_NO",
        [':p_cust' => $cust, ':p_site' => $site, ':p_div' => $divsn]
    ) ?: [] as $r) {
        $amt = (float)eppPoNumText($r['AMT']);
        if ($left > $amt) {
            $out[] = ['tranId' => eppSoT($r['TRAN_ID']), 'refNo' => eppSoT($r['REF_NO']), 'saleOrder' => eppSoT($r['SALE_ORDER']), 'amount' => eppSdpMoney($amt)];
            $left -= $amt;
        }
    }
    return $out;
}

/** The invoice's taxes (BCS_TAX_TRAN), as the Summary: [{descr, amount, notInTotal}]. */
function eppSdpTaxes(string $despId, string $orderIso): array
{
    return array_map(function ($t) {
        $type = eppSoT($t['TAX_TYPE']);
        $descr = eppSoT($t['DESCR']);
        if ($type === 'P') {
            $descr .= ' @ ' . eppSdpQty(eppPoNumText($t['PERC'])) . '% on ' . eppSdpMoney(eppPoNumText($t['TAXABLE']));
        }
        return ['descr' => $descr, 'amount' => eppSdpMoney(eppPoNumText($t['AMT'])), 'notInTotal' => eppSoT($t['TAX_FORM']) === 'N'];
    }, multiRec(
        "SELECT * FROM (
            SELECT B.DESCR, A.TAX_FORM, A.TAX_CODE, A.TAX_SEQ, " . eppSdpNumSql('A.TAX_PERC') . " AS PERC,
                   " . eppSdpNumSql('SUM(A.TAXABLE_AMT)') . " AS TAXABLE, " . eppSdpNumSql('SUM(A.TAX_AMT)') . " AS AMT, SUM(A.TAX_AMT) AS AMT_N,
                   (SELECT MAX(R.TAX_TYPE) FROM BCS_TAX_SET S JOIN BCS_TAX_SET_RATE R ON R.TAX_SET = S.TAX_SET
                     WHERE S.TAX_CODE = A.TAX_CODE
                       AND TO_DATE(:p_date, 'YYYY-MM-DD') BETWEEN R.EFF_FROM AND NVL(R.EFF_TO, DATE '3000-03-31')) AS TAX_TYPE
              FROM BCS_TAX_TRAN A JOIN BCS_TAX_CODES B ON B.TAX_CODE = A.TAX_CODE
             WHERE A.TRAN_ID = :p_id
             GROUP BY B.DESCR, A.TAX_CODE, A.TAX_SEQ, A.TAX_PERC, A.TAX_FORM
         ) WHERE AMT_N <> 0
         ORDER BY TO_NUMBER(TAX_SEQ)",
        [':p_id' => $despId, ':p_date' => $orderIso !== '' ? $orderIso : date('Y-m-d')]
    ) ?: []);
}


/**
 * The Summary: {lines, totals {qty, amount, scheme, tax, total}, taxes, gross, division, creditNotes, creditTotal,
 * rounding (null when off), net}; _gross / _rnd / _credit (tran ids) for authorizing.
 */
function eppSdpSummary(array $d): array
{
    $despId = eppSoT($d['DESP_ID']);
    $raw = multiRec(
        "SELECT A.ID, A.ITEM_CODE, I.DESCR, A.LOT_NO, A.BIN_NO, " . eppSdpNumSql('A.QUANTITY') . " AS QTY,
                " . eppSdpNumSql('NVL(A.RATE_STDUOM, 0)') . " AS RATE, " . eppSdpNumSql('NVL(A.SCHEME_DISC, 0)') . " AS DISC,
                " . eppSdpNumSql('NVL(A.RATE_CLG, 0)') . " AS CLG, " . eppSdpNumSql('NVL(A.TAX_AMT, 0)') . " AS TAX
           FROM BCS_DESPATCH_DETAILS A LEFT JOIN BCS_ITEM I ON I.ITEM_CODE = A.ITEM_CODE
          WHERE A.DESP_ID = :p_id AND A.LINE_TYPE = 'C' AND A.SORD_NO = :p_so
          ORDER BY A.ID",
        [':p_id' => $despId, ':p_so' => eppSoT($d['SORD_NO'])]
    ) ?: [];
    $lines = [];
    $t = ['qty' => 0.0, 'amount' => 0.0, 'scheme' => 0.0, 'tax' => 0.0, 'total' => 0.0];
    foreach ($raw as $r) {
        $qty = (float)eppPoNumText($r['QTY']);
        $rate = (float)eppPoNumText($r['RATE']);
        $disc = (float)eppPoNumText($r['DISC']);
        $tax = (float)eppPoNumText($r['TAX']);
        $amt = $rate * $qty;
        $total = $amt - $disc + $tax;
        $t['qty'] += $qty;
        $t['amount'] += $amt;
        $t['scheme'] += $disc;
        $t['tax'] += $tax;
        $t['total'] += $total;
        $lines[] = [
            'id' => (string)$r['ID'], 'itemCode' => eppSoT($r['ITEM_CODE']), 'descr' => eppSoT($r['DESCR']),
            'lotNo' => eppSoT($r['LOT_NO']), 'binNo' => eppSoT($r['BIN_NO']), 'mrp' => eppSdpMoney(eppPoNumText($r['CLG'])),
            'rate' => eppSdpMoney($rate), 'qty' => eppSdpQty($qty), 'amount' => eppSdpMoney($amt),
            'schemeDisc' => eppSdpMoney($disc), 'taxAmt' => eppSdpMoney($tax), 'total' => eppSdpMoney($total),
        ];
    }
    $gross = round($t['total'], 2);
    $divsn = eppSdpSummaryDivision($d);
    $credit = eppSdpCreditNotes($despId, eppSoT($d['CUST_CODE']), eppSoT($d['SITE_CODE']), $divsn, $d['CONF'] === 'Y', $gross);
    $rnd = eppSdpRounding() ? round(round($gross) - $gross, 2) : null;
    return [
        'lines'       => $lines,
        'totals'      => [
            'qty' => eppSdpQty($t['qty']), 'amount' => eppSdpMoney($t['amount']), 'scheme' => eppSdpMoney($t['scheme']),
            'tax' => eppSdpMoney($t['tax']), 'total' => eppSdpMoney($t['total']),
        ],
        'taxes'       => eppSdpTaxes($despId, (string)($d['ORD_ISO'] ?? '')),
        'gross'       => eppSdpMoney($gross),
        'division'    => $divsn,
        'creditNotes' => array_map(fn($c) => ['refNo' => $c['refNo'], 'saleOrder' => $c['saleOrder'], 'amount' => $c['amount']], $credit),
        'creditTotal' => eppSdpMoney(array_sum(array_map(fn($c) => (float)$c['amount'], $credit))),
        'rounding'    => $rnd === null ? null : eppSdpMoney($rnd),
        'net'         => eppSdpMoney($gross + ($rnd ?? 0)),
        '_gross'      => $gross,
        '_rnd'        => $rnd ?? 0.0,
        '_credit'     => array_values(array_filter(array_column($credit, 'refNo'))),
    ];
}

/** The despatch's declarations: the site's S-INV ones, ticked when on the invoice (with its text): [{id, descr, checked}]. */
function eppSdpDeclarations(string $despId, string $site, bool $editable): array
{
    $out = [];
    foreach (multiRec(
        "SELECT TO_CHAR(S.ID) AS ID, S.DESCR, (SELECT MAX(T.DESCR) FROM BCS_TRAN_DECLARATION T WHERE T.DECL_ID = S.ID AND T.TRAN_ID = :p_id) AS TXT,
                (SELECT COUNT(1) FROM BCS_TRAN_DECLARATION T WHERE T.DECL_ID = S.ID AND T.TRAN_ID = :p_id) AS ON_INV
           FROM BCS_SITE_DECLARATION S
          WHERE S.SITE_CODE = :p_site AND S.TRAN_REF = 'S-INV' AND S.STATUS = 'A'
          ORDER BY S.ID",
        [':p_id' => $despId, ':p_site' => $site]
    ) ?: [] as $r) {
        $on = (int)$r['ON_INV'] > 0;
        if (!$on && !$editable) {
            continue;
        }
        $out[] = ['id' => (string)$r['ID'], 'descr' => trim((string)($on ? $r['TXT'] : $r['DESCR'])), 'checked' => $on];
    }
    return $out;
}

/** The whole despatch for the page: {desp, summary, declarations}. */
function eppSdpLoad(string $despId, bool $editable = false): ?array
{
    $d = eppSdpRow($despId);
    if (!$d) {
        return null;
    }
    $g = fn($k) => eppSoT($d[$k] ?? '');
    $cat = $g('ORDER_CAT');
    $proforma = eppSdpIsProforma($d);
    $summary = eppSdpSummary($d);
    foreach (['_gross', '_rnd', '_credit'] as $k) {
        unset($summary[$k]);
    }
    $lineCount = eppSdpLineCount($despId);
    return [
        'desp' => array_merge([
            'despId'     => $g('DESP_ID'),
            'site'       => $g('SITE_CODE'),
            'despDate'   => (string)$d['DESP_ISO'],
            'soNo'       => $g('SORD_NO'),
            'soDate'     => (string)($d['ORD_ISO'] ?? ''),
            'orderCat'   => $cat,
            'catText'    => EPP_SO_CATS[$cat] ?? $cat,
            'orderType'  => $g('ORDER_TYPE'),
            'custCode'   => $g('CUST_CODE'),
            'custName'   => $g('CUST_NAME'),
            'dlvCust'    => $g('CUST_CODE_DLV'),
            'dlvName'    => $g('DLV_NAME'),
            'gstNo'      => $g('GST_NO'),
            'dlvGstNo'   => $g('DLV_GST_NO'),
            'itypCode'   => $g('ITYP_CODE'),
            'remarks'    => $g('REMARKS'),
            'noArt'      => $g('NO_ART'),
            'totValue'   => eppSdpMoney(eppPoNumText($d['TOT_TXT'] ?? '')),
            'invFlag'    => $proforma ? 'PROFORMA' : 'INVOICE',
            'invoiceNo'  => $g('INVOICE_NO'),
            'proformaNo' => $g('PROFORMA_NO'),
            'refDate'    => (string)($d['REF_ISO'] ?? ''),
            'dlvAdd1' => $g('DLV_ADD1'), 'dlvAdd2' => $g('DLV_ADD2'), 'dlvAdd3' => $g('DLV_ADD3'), 'dlvCity' => $g('DLV_CITY'),
            'dlvState' => $g('STATE_CODE_DLV'), 'dlvStateText' => $g('DLV_STATE_DESC'), 'dlvPin' => $g('DLV_PIN'),
            'dlvEmail' => trim((string)($d['DLV_EMAIL'] ?? '')), 'dlvTele1' => $g('DLV_TELE1'), 'dlvTele2' => $g('DLV_TELE2'),
            'dlvTele3' => $g('DLV_TELE3'), 'dlvCountry' => $g('COUNT_CODE_DLV'),
        ], eppSdpBillAddress($g('CUST_CODE_BIL') ?: $g('CUST_CODE')), [
            'status'     => $d['ST'],
            'statusText' => $proforma && $d['ST'] === 'N' ? 'Proforma' : (EPP_SDP_STATUS[$d['ST']] ?? $d['ST']),
            'confirmed'  => $d['CONF'] === 'Y',
            'lineCount'  => $lineCount,
            'canSend'    => $d['ST'] === 'N' && !$proforma && count($summary['lines']) > 0,
        ]),
        'summary'      => $summary,
        'declarations' => eppSdpDeclarations($despId, $g('SITE_CODE'), $editable && $d['ST'] === 'N'),
    ];
}

/** Despatch rows for the lists: [{despId, date, customer, soNo, invFlag, value, confirmed, status, statusText[, changed*]}]. */
function eppSdpRows(string $where, array $binds, bool $changed = false): array
{
    $chg = $changed
        ? ", TO_CHAR(D.CHG_ON, 'DD-Mon-YYYY HH:MI AM') AS CHG_TXT, TO_CHAR(D.CHG_ON, 'YYYYMMDDHH24MISS') AS CHG_KEY,
                NVL(GET_EMP_NAME(D.CHG_BY), D.CHG_BY) AS BY_NAME"
        : '';
    return array_map(function ($r) use ($changed) {
        $st = eppSoT($r['ST']);
        $proforma = eppSoT($r['PROFORMA_FLAG']) === 'Y';
        return [
            'despId'     => eppSoT($r['DESP_ID']),
            'date'       => (string)$r['DT'],
            'customer'   => eppSoT($r['CUST_NAME']) . ' (' . eppSoT($r['CUST_CODE']) . ')',
            'soNo'       => eppSoT($r['SORD_NO']),
            'invFlag'    => $proforma ? 'Proforma' : 'Invoice',
            'value'      => eppSdpMoney(eppPoNumText($r['VAL'])),
            'confirmed'  => eppSoT($r['CONFIRMED']) === 'Y' ? 'Yes' : 'No',
            'status'     => $st,
            'statusText' => $proforma && $st === 'N' ? 'Proforma' : (EPP_SDP_STATUS[$st] ?? $st),
        ] + ($changed ? [
            'changedOn'  => eppSoT($r['CHG_TXT'] ?? ''),
            'changedBy'  => eppSoT($r['BY_NAME'] ?? ''),
            'changedKey' => eppSoT($r['CHG_KEY'] ?? ''),
        ] : []);
    }, multiRec(
        "SELECT D.DESP_ID, TO_CHAR(D.DESP_DATE, 'YYYY-MM-DD') AS DT, D.CUST_CODE, C.CUST_NAME, D.SORD_NO, D.PROFORMA_FLAG,
                " . eppSdpNumSql('NVL(D.TOT_VALUE, 0)') . " AS VAL, D.CONFIRMED, NVL(TRIM(D.STATUS), 'N') AS ST{$chg}
           FROM BCS_SO_DESPATCH D JOIN BCS_CUSTOMER C ON C.CUST_CODE = D.CUST_CODE
          WHERE {$where}
          ORDER BY D.DESP_DATE DESC, D.DESP_ID",
        $binds
    ) ?: []);
}

/** The site's despatches of a month (old BCS_LIST_QUERY "so-desp"). */
function eppSdpMonth(string $site, string $month): array
{
    return eppSdpRows("D.SITE_CODE = :p_site AND TRUNC(D.DESP_DATE, 'MM') = TO_DATE(:p_mon, 'YYYY-MM')", [':p_site' => $site, ':p_mon' => $month]);
}

/** The site's despatches of the EPP year (table view), with the last change. */
function eppSdpYearList(string $site): array
{
    [, $fr, $to] = eppPoYear();
    if ($fr === '' || $to === '') {
        return [];
    }
    return eppSdpRows(
        "D.SITE_CODE = :p_site AND D.DESP_DATE BETWEEN TO_DATE(:p_fr, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD')",
        [':p_site' => $site, ':p_fr' => $fr, ':p_to' => $to],
        true
    );
}

/* ---------------------------------------------------------------- numbers */

/** A proforma's valid-till date: the 5th day after $dateIso that isn't a bank holiday (old getBankHolidayNextDate). */
function eppSdpRefDate(string $dateIso): string
{
    return (string)(multiRec(
        "SELECT TO_CHAR(MAX(DT), 'YYYY-MM-DD') AS D FROM (
            SELECT DT FROM (
                SELECT TO_DATE(:p_d, 'YYYY-MM-DD') + LEVEL AS DT FROM DUAL CONNECT BY LEVEL <= 15
            ) X
             WHERE NOT EXISTS (SELECT 1 FROM BCS_BANK_HOLIDAY H WHERE TRUNC(H.DAY_DATE) = X.DT)
             ORDER BY DT
         ) WHERE ROWNUM <= 5",
        [':p_d' => $dateIso]
    )[0]['D'] ?? '');
}

/** The number series of a despatch: PR for a proforma, else the order category's invoice series. */
function eppSdpSeries(string $orderCat, bool $proforma): string
{
    return $proforma ? 'PR' : (EPP_SDP_SERIES[$orderCat] ?? '');
}

/** A new number of the series at the site, or '' when the series isn't set up. */
function eppSdpNewId(string $site, string $ref): string
{
    if ($ref === '') {
        return '';
    }
    try {
        return eppSoTranId($site, $ref);
    } catch (RuntimeException $e) {
        error_log("eppSdpNewId: " . $e->getMessage());
        return '';
    }
}

/** The message for a number series that isn't set up. */
function eppSdpSeriesMissing(string $site, string $ref): string
{
    [$year] = eppPoYear();
    return "The number series {$ref} isn't set up for {$site} in year {$year} (BCS_TRAN_SEQ). Please ask IT to add it.";
}

/** Renumbers a despatch (proforma <-> invoice): its lines, log, declarations, tax rows and header; $set: header columns. */
function eppSdpRename(string $old, string $new, string $set, array $setBinds = []): void
{
    foreach ([
        "UPDATE BCS_DESPATCH_DETAILS SET DESP_ID = :p_new WHERE DESP_ID = :p_old",
        "UPDATE BCS_DESPATCH_LOG SET DESP_ID = :p_new WHERE DESP_ID = :p_old",
        "UPDATE BCS_TRAN_DECLARATION SET TRAN_ID = :p_new WHERE TRAN_ID = :p_old",
        "UPDATE BCS_TAX_TRAN SET TRAN_ID = :p_new WHERE TRAN_ID = :p_old",
    ] as $sql) {
        $b = [':p_new' => $new, ':p_old' => $old];
        eppTaskExec($sql, $b);
    }
    $b = [':p_new' => $new, ':p_old' => $old] + $setBinds;
    eppTaskExec("UPDATE BCS_SO_DESPATCH SET DESP_ID = :p_new, {$set} WHERE DESP_ID = :p_old", $b);
}

/* ---------------------------------------------------------------- dispatch details */

/** utility_proc.get_item_price: the lot's rate on a price list (0 when none). */
function eppSdpLotPrice(string $pl, string $item, string $lot): float
{
    if ($pl === '') {
        return 0.0;
    }
    return (float)eppPoNumText(multiRec(
        "SELECT " . eppSdpNumSql('utility_proc.get_item_price(:p_pl, :p_item, :p_lot)') . " AS R FROM DUAL",
        [':p_pl' => $pl, ':p_item' => $item, ':p_lot' => $lot]
    )[0]['R'] ?? '');
}

/** A line's scheme quantities per unit: [charged + free (0 = no scheme), free]. */
function eppSdpScheme(string $scheme, string $item): array
{
    if ($scheme === '') {
        return [0.0, 0.0];
    }
    $per = ['C' => 0.0, 'F' => 0.0];
    foreach (multiRec(
        "SELECT NATURE, " . eppSdpNumSql('NVL(MAX(QTY_PER), 0)') . " AS Q FROM BCS_SCHEME_DETAILS
          WHERE BOM_CODE = :p_sch AND ITEM_CODE = :p_item AND NATURE IN ('C', 'F') GROUP BY NATURE",
        [':p_sch' => $scheme, ':p_item' => $item]
    ) ?: [] as $r) {
        $per[eppSoT($r['NATURE'])] = (float)eppPoNumText($r['Q']);
    }
    return [$per['C'] + $per['F'], $per['F']];
}

/** A lot's scheme discount at a rate, as the old page: ((qty x rate) / (charged + free)) x free, 2 decimals. */
function eppSdpDisc(float $qty, float $rate, float $factor, float $perF): float
{
    return $factor > 0 ? round(($qty * $rate / $factor) * $perF, 2) : 0.0;
}

/** {group key => quantity} from a summing query. */
function eppSdpSums(string $sql, array $binds): array
{
    $out = [];
    foreach (multiRec($sql, $binds) ?: [] as $r) {
        $out[eppSoT($r['K'])] = (float)eppPoNumText($r['Q']);
    }
    return $out;
}

/**
 * A lot's tax for the page (utility_proc.get_tax_inv; rolled back by the caller), as the old page: order type 5AZ by
 * quantity and rate, else quantity 1 and the amounts. Returns {schemeDisc, schemeDiscClg, taxAmt, total, error}.
 */
function eppSdpPreview(array $d, array $line, string $lot, float $qty, float $rate, float $clg): array
{
    $disc = eppSdpDisc($qty, $rate, $line['factor'], $line['perF']);
    $discClg = eppSdpDisc($qty, $clg, $line['factor'], $line['perF']);
    $taxable = round($rate * $qty - $disc, 2);
    if ($qty <= 0) {
        return ['schemeDisc' => 0.0, 'schemeDiscClg' => 0.0, 'taxAmt' => 0.0, 'total' => 0.0, 'error' => ''];
    }
    $byQty = eppSoT($d['ORDER_TYPE'] ?? '') === '5AZ';
    [$fe] = eppSoFin(eppSoT($d['SITE_CODE']));
    $num = fn($b) => eppItemNumSql($b);
    $res = eppPurPlsql(
        "DECLARE vtax NUMBER; vamt NUMBER; vedit VARCHAR2(10); vret NUMBER;
         BEGIN
           utility_proc.get_tax_inv(:p_id, TO_DATE(:p_date, 'YYYY-MM-DD'), :p_item, :p_lot, :p_fin, 'S-INV', :p_chap, :p_class,
                                    :p_env, {$num(':p_q')}, {$num(':p_r')}, {$num(':p_c')}, :p_user, vtax, vamt, vedit, vret);
           :o_ret := TO_CHAR(vret);
           :o_tax := TO_CHAR(NVL(vtax, 0), 'TM9', 'NLS_NUMERIC_CHARACTERS=''.,''');
         END;",
        [
            ':p_id' => eppSoT($d['DESP_ID']), ':p_date' => (string)$d['ORD_ISO'], ':p_item' => $line['itemCode'], ':p_lot' => $lot,
            ':p_fin' => $fe, ':p_chap' => $line['taxChap'] ?: null, ':p_class' => $line['taxClass'] ?: null, ':p_env' => $line['taxEnv'] ?: null,
            ':p_q' => $byQty ? eppSdpN($qty, 3) : '1',
            ':p_r' => $byQty ? eppSdpN($rate) : eppSdpN($taxable, 2),
            ':p_c' => $byQty ? eppSdpN($clg) : eppSdpN(round($clg * $qty - $discClg, 2), 2),
            ':p_user' => 'PREVIEW',
        ],
        [':o_ret', ':o_tax']
    );
    if ((string)$res[':o_ret'] === '-1') {
        return ['schemeDisc' => $disc, 'schemeDiscClg' => $discClg, 'taxAmt' => 0.0, 'total' => $taxable,
                'error' => "The tax of {$line['itemCode']} (lot {$lot}) couldn't be worked out."];
    }
    $tax = round((float)eppPoNumText($res[':o_tax']), 2);
    return ['schemeDisc' => $disc, 'schemeDiscClg' => $discClg, 'taxAmt' => $tax, 'total' => round($taxable + $tax, 2), 'error' => ''];
}

/**
 * The Dispatch Details: per sale order line still to despatch, its lots / bins (as the old page):
 * [{sodetId, itemCode, descr, unit, ordered, confirmed, unconfirmed, free, need, max, noArt, factor, perF, taxChap, taxClass,
 *   taxEnv, lots: [{key, lotNo, binNo, expDate, balance, rate, rateClg, qty, schemeDisc, taxAmt, total, checked, mine}]}].
 * $live: offer the stock (a New despatch); else only the despatch's own lots. $autoFill: with no lines yet, a lot / bin
 * that has all that is needed is ticked with it (its tax worked out; the caller rolls back).
 */
function eppSdpDetails(array $d, bool $live, bool $autoFill): array
{
    $despId = eppSoT($d['DESP_ID']);
    $soNo = eppSoT($d['SORD_NO']);
    $site = eppSoT($d['SITE_CODE']);
    $date = (string)$d['DESP_ISO'];
    $zero = eppSoT($d['ORDER_CAT']) === 'ZO';
    $pl = eppSoT($d['PRICE_LIST']);
    $plc = eppSoT($d['PRICE_LIST_CLG']);
    $sb = [':p_so' => $soNo, ':p_id' => $despId];

    $unconf = eppSdpSums(
        "SELECT TO_CHAR(B.SODET_ID) AS K, " . eppSdpNumSql('SUM(B.QUANTITY)') . " AS Q
           FROM BCS_SO_DESPATCH A JOIN BCS_DESPATCH_DETAILS B ON B.DESP_ID = A.DESP_ID
          WHERE A.SORD_NO = :p_so AND A.CONFIRMED = 'N' AND B.LOT_NO IS NOT NULL AND B.LINE_TYPE = 'C' AND B.DESP_ID <> :p_id
          GROUP BY B.SODET_ID",
        $sb
    );
    $confC = eppSdpSums(
        "SELECT TO_CHAR(B.SODET_ID) AS K, " . eppSdpNumSql('SUM(B.QUANTITY)') . " AS Q
           FROM BCS_SO_DESPATCH A JOIN BCS_DESPATCH_DETAILS B ON B.DESP_ID = A.DESP_ID
          WHERE A.SORD_NO = :p_so AND A.CONFIRMED = 'Y' AND B.LOT_NO IS NOT NULL AND B.LINE_TYPE = 'C'
          GROUP BY B.SODET_ID",
        [':p_so' => $soNo]
    );
    $confAll = eppSdpSums(
        "SELECT TO_CHAR(B.SODET_ID) AS K, " . eppSdpNumSql('SUM(B.QUANTITY)') . " AS Q
           FROM BCS_SO_DESPATCH A JOIN BCS_DESPATCH_DETAILS B ON B.DESP_ID = A.DESP_ID
          WHERE A.SORD_NO = :p_so AND A.CONFIRMED = 'Y' AND B.LOT_NO IS NOT NULL
          GROUP BY B.SODET_ID",
        [':p_so' => $soNo]
    );
    $free = eppSdpSums(
        "SELECT B.ITEM_CODE AS K, " . eppSdpNumSql('SUM(B.QUANTITY)') . " AS Q
           FROM BCS_SO_DESPATCH A JOIN BCS_DESPATCH_DETAILS B ON B.DESP_ID = A.DESP_ID
          WHERE A.SORD_NO = :p_so AND A.CONFIRMED = 'Y' AND B.LOT_NO IS NOT NULL AND B.LINE_TYPE = 'F'
          GROUP BY B.ITEM_CODE",
        [':p_so' => $soNo]
    );
    $ret = eppSdpSums(
        "SELECT D.ITEM_CODE AS K, " . eppSdpNumSql('SUM(D.QUANTITY)') . " AS Q
           FROM BCS_SO_RETURN R JOIN BCS_SO_RETURN_DET D ON R.TRAN_ID = D.TRAN_ID JOIN BCS_SO_DESPATCH SD ON SD.DESP_ID = R.INVOICE_ID
          WHERE SD.SORD_NO = :p_so
          GROUP BY D.ITEM_CODE",
        [':p_so' => $soNo]
    );
    // This despatch's own lots: {sodet: {lot|bin: row}}.
    $own = [];
    foreach (multiRec(
        "SELECT TO_CHAR(ID) AS ID, TO_CHAR(SODET_ID) AS SODET, LOT_NO, BIN_NO, " . eppSdpNumSql('QUANTITY') . " AS QTY,
                " . eppSdpNumSql('NVL(RATE_STDUOM, 0)') . " AS RATE, " . eppSdpNumSql('NVL(RATE_CLG, 0)') . " AS CLG,
                " . eppSdpNumSql('NVL(SCHEME_DISC, 0)') . " AS DISC, " . eppSdpNumSql('NVL(TAX_AMT, 0)') . " AS TAX, TO_CHAR(NO_ART) AS NO_ART
           FROM BCS_DESPATCH_DETAILS WHERE DESP_ID = :p_id AND LINE_TYPE = 'C' AND LOT_NO IS NOT NULL ORDER BY ID",
        [':p_id' => $despId]
    ) ?: [] as $r) {
        $own[(string)$r['SODET']][eppSoT($r['LOT_NO']) . '|' . eppSoT($r['BIN_NO'])] = $r;
    }
    $hasLines = !empty($own);

    $lines = [];
    foreach (multiRec(
        "SELECT TO_CHAR(D.ID) AS ID, D.ITEM_CODE, I.DESCR, TO_CHAR(NVL(I.NO_SALES_MONTH, 0)) AS NSM, " . eppSdpNumSql('D.QUANTITY') . " AS QTY,
                D.TAX_CLASS, D.TAX_CHAP, D.TAX_ENV,
                (SELECT MAX(X.SCHEME_CODE) FROM BCS_SO_ITEMS X
                  WHERE X.SALE_ORDER = D.SALE_ORDER AND X.ITEM_CODE = D.ITEM_CODE AND X.ITEM_REF = D.ID AND X.NATURE = 'F') AS SCH,
                (SELECT MAX(L.LOC_CODE_APRV) FROM BCS_SITE_ITEMS L WHERE L.ITEM_CODE = D.ITEM_CODE AND L.SITE_CODE = :p_site) AS LOC,
                (SELECT MAX(L.UNIT) FROM BCS_SITE_ITEMS L WHERE L.ITEM_CODE = D.ITEM_CODE AND L.SITE_CODE = :p_site) AS UNIT
           FROM BCS_SO_DETAILS D JOIN BCS_ITEM I ON I.ITEM_CODE = D.ITEM_CODE
          WHERE D.SALE_ORDER = :p_so
          ORDER BY D.ID",
        [':p_so' => $soNo, ':p_site' => $site]
    ) ?: [] as $l) {
        $sodet = (string)$l['ID'];
        $item = eppSoT($l['ITEM_CODE']);
        $ordered = (float)eppPoNumText($l['QTY']);
        $c = $confC[$sodet] ?? 0.0;
        $ca = $confAll[$sodet] ?? 0.0;
        $u = $unconf[$sodet] ?? 0.0;
        $rt = $ret[$item] ?? 0.0;
        if (abs($ordered - ($c + $u - $rt)) < 0.0005 && empty($own[$sodet])) {
            continue; // already despatched in full
        }
        [$factor, $perF] = eppSdpScheme(eppSoT($l['SCH']), $item);
        $loc = eppSoT($l['LOC']);
        $line = [
            'sodetId' => $sodet, 'itemCode' => $item, 'descr' => eppSoT($l['DESCR']), 'unit' => eppSoT($l['UNIT']),
            'ordered' => eppSdpQty($ordered), 'confirmed' => eppSdpQty($c - $rt), 'unconfirmed' => eppSdpQty($u),
            'free' => eppSdpQty($free[$item] ?? 0.0),
            'need' => max(0.0, round($ordered - (($ca + $u) - $rt), 3)),
            'max' => max(0.0, round($ordered - (($c - $rt) + $u), 3)),
            'noArt' => '', 'factor' => $factor, 'perF' => $perF,
            'taxChap' => eppSoT($l['TAX_CHAP']), 'taxClass' => eppSoT($l['TAX_CLASS']), 'taxEnv' => eppSoT($l['TAX_ENV']),
            'loc' => $loc, 'lots' => [],
        ];
        $mine = $own[$sodet] ?? [];
        foreach ($mine as $r) {
            if ($line['noArt'] === '' && eppSoT($r['NO_ART']) !== '') {
                $line['noArt'] = eppSoT($r['NO_ART']);
            }
        }
        $lotList = array_map(fn($k) => explode('|', $k)[0], array_keys($mine));
        if ($live && $loc !== '') {
            $lotList = array_merge($lotList, eppAdiProcList(
                "store_bin_proc.get_item_lotnos(TO_DATE(:p_date, 'YYYY-MM-DD'), :p_item, :p_site, :p_loc)",
                [':p_date' => $date, ':p_item' => $item, ':p_site' => $site, ':p_loc' => $loc]
            ));
        }
        $lotList = array_values(array_unique($lotList));
        sort($lotList);
        $need = $line['need'];
        foreach ($lotList as $lot) {
            $ex = multiRec(
                "SELECT TO_CHAR(EXP_DATE, 'YYYY-MM-DD') AS EXP,
                        CASE WHEN ADD_MONTHS(EXP_DATE, -TO_NUMBER(:p_nsm)) < TO_DATE(:p_date, 'YYYY-MM-DD') THEN 1 ELSE 0 END AS OLD
                   FROM (SELECT EXP_DATE FROM BCS_STOCK_BALANCE
                          WHERE LOT_NO = :p_lot AND ITEM_CODE = :p_item AND SITE_CODE = :p_site AND ASON_DATE <= TO_DATE(:p_date, 'YYYY-MM-DD')
                          ORDER BY ASON_DATE DESC)
                  WHERE ROWNUM = 1",
                [':p_nsm' => (string)$l['NSM'], ':p_date' => $date, ':p_lot' => $lot, ':p_item' => $item, ':p_site' => $site]
            )[0] ?? [];
            $mineLot = array_filter($mine, fn($k) => explode('|', $k)[0] === $lot, ARRAY_FILTER_USE_KEY);
            if ((int)($ex['OLD'] ?? 0) === 1 && !$mineLot) {
                continue; // past the item's no-sale months
            }
            $bins = array_map(fn($k) => explode('|', $k)[1], array_keys($mineLot));
            if ($live && $loc !== '') {
                $bins = array_merge($bins, eppAdiProcList(
                    "store_bin_proc.get_item_lotbins(TO_DATE(:p_date, 'YYYY-MM-DD'), :p_item, :p_lot, :p_site, :p_loc)",
                    [':p_date' => $date, ':p_item' => $item, ':p_lot' => $lot, ':p_site' => $site, ':p_loc' => $loc]
                ));
            }
            $bins = array_values(array_unique($bins));
            sort($bins);
            $rate = null;
            $clg = null;
            foreach ($bins as $bin) {
                $key = "{$lot}|{$bin}";
                $o = $mine[$key] ?? null;
                $bal = 0.0;
                if ($live && $loc !== '') {
                    $bal = (float)eppPoNumText(multiRec(
                        "SELECT " . eppSdpNumSql("store_bin_proc.get_bin_stock(TO_DATE(:p_date, 'YYYY-MM-DD'), :p_item, :p_site, :p_lot, :p_bin, :p_loc)") . " AS B FROM DUAL",
                        [':p_date' => $date, ':p_item' => $item, ':p_site' => $site, ':p_lot' => $lot, ':p_bin' => $bin, ':p_loc' => $loc]
                    )[0]['B'] ?? '');
                }
                if ($o) {
                    $bal += (float)eppPoNumText($o['QTY']);
                }
                if ($bal <= 0.0005 && !$o) {
                    continue;
                }
                if ($o) {
                    $q = (float)eppPoNumText($o['QTY']);
                    $r = (float)eppPoNumText($o['RATE']);
                    $disc = (float)eppPoNumText($o['DISC']);
                    $tax = (float)eppPoNumText($o['TAX']);
                    $line['lots'][] = [
                        'key' => $key, 'lotNo' => $lot, 'binNo' => $bin, 'expDate' => (string)($ex['EXP'] ?? ''),
                        'balance' => eppSdpQty($bal), 'rate' => eppSdpMoney($r), 'rateClg' => eppSdpMoney(eppPoNumText($o['CLG'])),
                        'qty' => eppSdpQty($q), 'schemeDisc' => eppSdpMoney($disc), 'taxAmt' => eppSdpMoney($tax),
                        'total' => eppSdpMoney(round($r * $q - $disc, 2) + $tax), 'checked' => true, 'mine' => true, 'error' => '',
                    ];
                    continue;
                }
                if ($rate === null) {
                    $rate = $zero ? 0.0 : round(eppSdpLotPrice($pl, $item, $lot), 2);
                    $clg = eppSdpLotPrice($plc, $item, $lot);
                }
                $row = [
                    'key' => $key, 'lotNo' => $lot, 'binNo' => $bin, 'expDate' => (string)($ex['EXP'] ?? ''),
                    'balance' => eppSdpQty($bal), 'rate' => eppSdpMoney($rate), 'rateClg' => eppSdpMoney($clg),
                    'qty' => '0', 'schemeDisc' => '0.00', 'taxAmt' => '0.00', 'total' => '0.00', 'checked' => false, 'mine' => false, 'error' => '',
                ];
                if ($autoFill && !$hasLines && $need > 0 && $bal + 0.0005 >= $need) {
                    $p = eppSdpPreview($d, $line, $lot, $need, $rate, $clg);
                    $row = array_merge($row, [
                        'qty' => eppSdpQty($need), 'schemeDisc' => eppSdpMoney($p['schemeDisc']), 'taxAmt' => eppSdpMoney($p['taxAmt']),
                        'total' => eppSdpMoney($p['total']), 'checked' => true, 'error' => $p['error'],
                    ]);
                    $need = 0.0;
                }
                $line['lots'][] = $row;
            }
        }
        $line['need'] = eppSdpQty($line['need']);
        $line['max'] = eppSdpQty($line['max']);
        $lines[] = $line;
    }
    return $lines;
}

/* ---------------------------------------------------------------- saving */

/** Stops with a message, rolled back. */
function eppSdpFail(string $message): void
{
    global $sql___func___con;
    oci_rollback($sql___func___con);
    apiResponse(false, $message . " Nothing was changed.", null, 400);
}

/** A store_bin_proc stock call for one lot / bin under 'S-DSP': alloc / dealloc / issue. Stops on its error codes. */
function eppSdpStock(string $kind, string $dateIso, string $item, string $site, string $lot, string $bin, float $qty, string $loc, string $despId, string $ser = 'S-DSP'): void
{
    $q = eppItemNumSql(':p_qty');
    $dt = "TO_DATE(:p_date, 'YYYY-MM-DD')";
    $call = [
        'alloc'   => "store_bin_proc.alloct_stock_bal({$dt}, :p_item, :p_site, :p_lot, :p_bin, {$q}, :p_loc, :p_id, '{$ser}')",
        'dealloc' => "store_bin_proc.dealloct_stock_bal({$dt}, :p_item, :p_site, :p_lot, :p_bin, {$q}, :p_loc, :p_id, '{$ser}')",
        'issue'   => "store_bin_proc.upd_stock_bal({$dt}, :p_item, :p_site, :p_lot, :p_bin, {$q}, :p_loc, 'S-DSP', :p_id, {$dt})",
    ][$kind];
    $res = eppPurPlsql("BEGIN :o_k := TO_CHAR({$call}); END;", [
        ':p_date' => $dateIso, ':p_item' => $item, ':p_site' => $site, ':p_lot' => $lot, ':p_bin' => $bin,
        ':p_qty' => eppSdpN($qty, 3), ':p_loc' => $loc, ':p_id' => $despId,
    ], [':o_k']);
    $k = trim((string)$res[':o_k']);
    $what = ['alloc' => 'allocate', 'dealloc' => 'release', 'issue' => 'issue'][$kind];
    if ($k === '-1') {
        eppSdpFail("Unable to {$what} the stock of {$item} (lot {$lot}, bin {$bin}).");
    }
    if ($k === '-8' || $k === '-9') {
        eppSdpFail("The stock of {$item} (lot {$lot}, bin {$bin}) would go negative.");
    }
}

/**
 * utility_proc.get_tax_inv_ins: a despatch line's tax (its BCS_TAX_TRAN rows written), as the old page: quantity 1 and
 * the amounts, on the order date. Returns the tax, or null when it couldn't be worked out.
 */
function eppSdpTaxIns(string $despId, string $orderIso, string $item, string $lot, string $fe, string $chap, string $class, string $env,
                      float $taxable, float $clgAmt, string $detId, string $by, string $ser = 'S-INV'): ?float
{
    $num = fn($b) => eppItemNumSql($b);
    $res = eppPurPlsql(
        "DECLARE vtax NUMBER; vamt NUMBER; vedit VARCHAR2(10); vret NUMBER;
         BEGIN
           utility_proc.get_tax_inv_ins(:p_id, TO_DATE(:p_date, 'YYYY-MM-DD'), :p_item, :p_lot, :p_fin, '{$ser}', :p_chap, :p_class,
                                        :p_env, 1, {$num(':p_amt')}, {$num(':p_clg')}, :p_user, :p_det, vtax, vamt, vedit, vret);
           :o_ret := TO_CHAR(vret);
           :o_tax := TO_CHAR(NVL(vtax, 0), 'TM9', 'NLS_NUMERIC_CHARACTERS=''.,''');
         END;",
        [
            ':p_id' => $despId, ':p_date' => $orderIso, ':p_item' => $item, ':p_lot' => $lot, ':p_fin' => $fe,
            ':p_chap' => $chap ?: null, ':p_class' => $class ?: null, ':p_env' => $env ?: null,
            ':p_amt' => eppSdpN($taxable, 2), ':p_clg' => eppSdpN($clgAmt, 2), ':p_user' => $by, ':p_det' => $detId,
        ],
        [':o_ret', ':o_tax']
    );
    if ((string)$res[':o_ret'] === '-1') {
        return null;
    }
    return round((float)eppPoNumText($res[':o_tax']), 2);
}

/* ---------------------------------------------------------------- authorization */

/** Before deciding a "sales_despatch" task: pending, at the login site, and (to authorize) its sale order still open. */
function eppSdpCheckDecide(string $despId, string $decision): void
{
    $d = eppSdpRow($despId);
    if (!$d) {
        apiResponse(false, "This despatch no longer exists.", null, 404);
    }
    if ($d['ST'] !== 'T') {
        $what = EPP_SDP_STATUS[$d['ST']] ?? $d['ST'];
        apiResponse(false, "This despatch is {$what}, not pending authorization.", null, 409);
    }
    $site = eppSoT($d['SITE_CODE']);
    if ($site !== eppTaskSite()) {
        apiResponse(false, "This despatch belongs to {$site}. Please choose that company to authorize it.", null, 400);
    }
    if ($decision === 'C' && $d['SO_ST'] !== 'O') {
        apiResponse(false, "Sale order " . eppSoT($d['SORD_NO']) . " is no longer open; this despatch can only be rejected.", null, 409);
    }
}

/**
 * The "sales_despatch" task was decided (tasks/decideEppTask.php, inside its transaction). Reject: back to New (the stock
 * stays allocated, as before). Authorize: the invoice and its postings (despPost.php).
 */
function eppSdpDecided(string $despId, string $decision, string $empCode): void
{
    if ($decision !== 'C') {
        $b = [':p_id' => $despId];
        eppTaskExec("UPDATE BCS_SO_DESPATCH SET STATUS = 'N', CONFIRMED = 'N', CONF_DATE = SYSDATE WHERE DESP_ID = :p_id AND STATUS = 'T'", $b);
        return;
    }
    require_once __DIR__ . "/despPost.php";
    eppSdpAuthorize($despId, $empCode);
}
