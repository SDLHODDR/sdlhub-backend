<?php
/*
 * Sales > Transaction > Sale Return (old so_return.php + so_return_details.php + so_return_sv.php). Task "sale_return".
 *
 *   BCS_SO_RETURN      the return (TRAN_ID from series SR), of one authorized invoice; RET_OPT C complete / P partial
 *   BCS_SO_RETURN_DET  its lines: one per invoice lot line returned (LINE_NO_INVTRACE = BCS_DESPATCH_DETAILS.ID), with the
 *                      bin it goes back to, the scheme discount, tax (BCS_TAX_TRAN, TAX_ON = the line) and net amount
 *
 * Status: N new -> T sent (task "sale_return") -> C authorized; a rejected return goes back to N.
 *
 * Complete: every lot line of the invoice is returned in full (only when the invoice has no other return). Partial:
 * lines are added per item, each lot at most what was despatched less what other returns took.
 *
 * Authorizing (as the old page): the stock goes back into the lines' bins (upd_stock_bal_recp 'S-RET', the lot's
 * dates); when the return has a value, the credit note (BCS_DRCR_RCP 'CRNRCP', not confirmed) with its lines and the
 * "so_cr_note" task for its approver (BCS_AUTH_CONTROL 'CRNRCP' by amount), the S-RET gentran (cost), a cash discount
 * debit note when the invoice had a cash discount credit note, and the customer's S4 despatch total less the return.
 *
 * Not carried over (old bugs): a partial line of an item without a scheme divided by zero; the clearing amount for tax
 * took the charged discount; the stock came back on the authorizer's form date (now the return's date); a complete
 * return saved again kept its old tax rows; deleting a lot also dropped the tax of the item's other lots; bins were
 * saved in a separate step (now with the lines; complete returns start with each lot's despatch bin); the credit note's
 * approver was picked by the stock cost (now by the credit note's amount).
 */

require_once __DIR__ . "/despCommon.php";
require_once __DIR__ . "/despPost.php";

const EPP_SRT_PROC = 'so_return.php';
const EPP_SRT_SCREEN = 'Sale Return';
const EPP_SRT_TASK = 'sale_return';
const EPP_SRT_CR_TASK = 'so_cr_note';
const EPP_SRT_STATUS = [
    'N' => 'New',
    'T' => 'Pending Authorization',
    'C' => 'Authorized',
    'O' => 'Open',
    'X' => 'Cancelled',
];
const EPP_SRT_OPTS = ['C' => 'Complete', 'P' => 'Partial'];

function eppSrtAccess(string $empCode, bool $needEdit = false): string
{
    return eppItemAccess($empCode, EPP_SRT_PROC, EPP_SRT_SCREEN, EPP_SRT_TASK, $needEdit);
}

/* ---------------------------------------------------------------- pickers and lists */

/** The site's returns of the EPP year for the picker, latest first: [{value, label}]. */
function eppSrtList(string $site): array
{
    [, $fr, $to] = eppPoYear();
    if ($fr === '' || $to === '') {
        return [];
    }
    return eppPoOptions(
        "SELECT R.TRAN_ID AS V, R.TRAN_ID || ' - ' || R.CUST_CODE || ' - ' || C.CUST_NAME AS D
           FROM BCS_SO_RETURN R JOIN BCS_CUSTOMER C ON C.CUST_CODE = R.CUST_CODE
          WHERE R.SITE_CODE = :p_site AND R.TRAN_DATE BETWEEN TO_DATE(:p_fr, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD')
          ORDER BY R.TRAN_ID DESC",
        [':p_site' => $site, ':p_fr' => $fr, ':p_to' => $to]
    );
}

/** The site's authorized invoices of the last 18 months (plus $keep): [{value, label}]. */
function eppSrtInvoices(string $site, string $keep = ''): array
{
    return eppPoOptions(
        "SELECT I.INVOICE_ID AS V, I.INVOICE_ID || ' - ' || TO_CHAR(I.TRAN_DATE, 'DD-Mon-YYYY') || ' - ' || C.CUST_NAME AS D
           FROM BCS_SO_INVOICE I JOIN BCS_CUSTOMER C ON C.CUST_CODE = I.CUST_CODE
          WHERE I.SITE_CODE = :p_site AND I.CONFIRMED = 'Y'
            AND (I.TRAN_DATE >= ADD_MONTHS(TRUNC(SYSDATE), -18) OR I.INVOICE_ID = :p_keep)
          ORDER BY I.INVOICE_ID DESC",
        [':p_site' => $site, ':p_keep' => $keep]
    );
}

/** Rows for the month list / table view. */
function eppSrtRows(string $where, array $binds, bool $changed = false): array
{
    $chg = $changed
        ? ", TO_CHAR(R.CHG_ON, 'DD-Mon-YYYY HH:MI AM') AS CHG_TXT, TO_CHAR(R.CHG_ON, 'YYYYMMDDHH24MISS') AS CHG_KEY,
                NVL(GET_EMP_NAME(R.CHG_BY), R.CHG_BY) AS BY_NAME"
        : '';
    return array_map(function ($r) use ($changed) {
        $st = eppSoT($r['ST']);
        return [
            'tranId'     => eppSoT($r['TRAN_ID']),
            'date'       => (string)$r['DT'],
            'customer'   => eppSoT($r['CUST_NAME']) . ' (' . eppSoT($r['CUST_CODE']) . ')',
            'invoiceId'  => eppSoT($r['INVOICE_ID']),
            'net'        => eppSdpMoney(eppPoNumText($r['NET'])),
            'confirmed'  => eppSoT($r['CONFIRMED']) === 'Y' ? 'Yes' : 'No',
            'status'     => $st,
            'statusText' => EPP_SRT_STATUS[$st] ?? $st,
        ] + ($changed ? [
            'changedOn'  => eppSoT($r['CHG_TXT'] ?? ''),
            'changedBy'  => eppSoT($r['BY_NAME'] ?? ''),
            'changedKey' => eppSoT($r['CHG_KEY'] ?? ''),
        ] : []);
    }, multiRec(
        "SELECT R.TRAN_ID, TO_CHAR(R.TRAN_DATE, 'YYYY-MM-DD') AS DT, R.CUST_CODE, C.CUST_NAME, R.INVOICE_ID,
                " . eppSdpNumSql('NVL(R.NET_AMT, 0)') . " AS NET, R.CONFIRMED, NVL(TRIM(R.STATUS), 'N') AS ST{$chg}
           FROM BCS_SO_RETURN R JOIN BCS_CUSTOMER C ON C.CUST_CODE = R.CUST_CODE
          WHERE {$where}
          ORDER BY R.TRAN_DATE DESC, R.TRAN_ID DESC",
        $binds
    ) ?: []);
}

/** The site's returns of a month (old BCS_LIST_QUERY "so-ret"). */
function eppSrtMonth(string $site, string $month): array
{
    return eppSrtRows("R.SITE_CODE = :p_site AND TRUNC(R.TRAN_DATE, 'MM') = TO_DATE(:p_mon, 'YYYY-MM')", [':p_site' => $site, ':p_mon' => $month]);
}

/** The site's returns of the EPP year (table view), with the last change. */
function eppSrtYearList(string $site): array
{
    [, $fr, $to] = eppPoYear();
    if ($fr === '' || $to === '') {
        return [];
    }
    return eppSrtRows(
        "R.SITE_CODE = :p_site AND R.TRAN_DATE BETWEEN TO_DATE(:p_fr, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD')",
        [':p_site' => $site, ':p_fr' => $fr, ':p_to' => $to],
        true
    );
}

/** The stock bins (BCS_STOCK_BIN): [{value, label}]. */
function eppSrtBins(): array
{
    return eppPoOptions("SELECT DISTINCT BIN_DESC AS V, BIN_DESC AS D FROM BCS_STOCK_BIN WHERE BIN_DESC IS NOT NULL ORDER BY 1");
}

/* ---------------------------------------------------------------- the invoice */

/**
 * An authorized invoice of the site as the form shows it: {invoiceId, despDate, soNo, soDate, orderIso, custCode, custName,
 * crTerm, crTermText, otherReturns}, or null.
 */
function eppSrtInvoiceInfo(string $inv, string $site, string $exceptReturn = ''): ?array
{
    $r = multiRec(
        "SELECT I.INVOICE_ID, TO_CHAR(D.DESP_DATE, 'YYYY-MM-DD') AS DESP_ISO, D.SORD_NO, TO_CHAR(S.ORDER_DATE, 'YYYY-MM-DD') AS SO_ISO,
                I.CUST_CODE, C.CUST_NAME, S.CR_TERM, T.DESCR AS CR_DESCR
           FROM BCS_SO_INVOICE I
           JOIN BCS_SO_DESPATCH D ON D.DESP_ID = I.INVOICE_ID
           LEFT JOIN BCS_SALES_ORDER S ON S.SALE_ORDER = D.SORD_NO
           LEFT JOIN BCS_CUSTOMER C ON C.CUST_CODE = I.CUST_CODE
           LEFT JOIN BCS_CREDIT_TERMS T ON T.CR_TERM = S.CR_TERM
          WHERE I.INVOICE_ID = :p_inv AND I.SITE_CODE = :p_site AND I.CONFIRMED = 'Y'",
        [':p_inv' => $inv, ':p_site' => $site]
    )[0] ?? null;
    if (!$r) {
        return null;
    }
    $others = (int)(multiRec(
        "SELECT COUNT(*) AS N FROM BCS_SO_RETURN WHERE INVOICE_ID = :p_inv AND TRAN_ID <> :p_ret AND NVL(STATUS, 'N') <> 'X'",
        [':p_inv' => $inv, ':p_ret' => $exceptReturn === '' ? '-' : $exceptReturn]
    )[0]['N'] ?? 0);
    $cr = eppSoT($r['CR_TERM']);
    return [
        'invoiceId' => eppSoT($r['INVOICE_ID']), 'despDate' => (string)$r['DESP_ISO'], 'soNo' => eppSoT($r['SORD_NO']),
        'soDate' => (string)$r['SO_ISO'], 'custCode' => eppSoT($r['CUST_CODE']), 'custName' => eppSoT($r['CUST_NAME']),
        'crTerm' => $cr, 'crTermText' => $cr === '' ? '' : $cr . ' - ' . eppSoT($r['CR_DESCR']), 'otherReturns' => $others,
    ];
}

/** The invoice's items (Partial: the item picker): [{value, label}]. */
function eppSrtItems(string $inv): array
{
    return eppPoOptions(
        "SELECT DISTINCT D.ITEM_CODE AS V, D.ITEM_CODE || ' - ' || I.DESCR AS D
           FROM BCS_DESPATCH_DETAILS D JOIN BCS_ITEM I ON I.ITEM_CODE = D.ITEM_CODE
          WHERE D.DESP_ID = :p_inv
          ORDER BY 2",
        [':p_inv' => $inv]
    );
}

/* ---------------------------------------------------------------- the return */

/** BCS_SO_RETURN with its invoice's sale order, or null. */
function eppSrtRow(string $id): ?array
{
    $r = multiRec(
        "SELECT R.TRAN_ID, TO_CHAR(R.TRAN_DATE, 'YYYY-MM-DD') AS TRAN_ISO, R.INVOICE_ID, R.CUST_CODE, R.SITE_CODE, R.RET_OPT, R.REMARKS,
                R.ITEM_SER, R.CURR_CODE, TO_CHAR(R.EXCH_RATE) AS EXCH_TXT, R.CONFIRMED, NVL(TRIM(R.STATUS), 'N') AS ST,
                " . eppSdpNumSql('NVL(R.NET_AMT, 0)') . " AS NET, " . eppSdpNumSql('NVL(R.TAX_AMT, 0)') . " AS TAX
           FROM BCS_SO_RETURN R WHERE R.TRAN_ID = :p_id",
        [':p_id' => $id]
    )[0] ?? null;
    return $r ? $r + ['ST' => 'N'] : null;
}

/** Stops unless the return exists at the site and can still be changed (New). */
function eppSrtEditable(string $id, string $site): array
{
    $r = eppSrtRow($id);
    if (!$r || eppSoT($r['SITE_CODE']) !== $site) {
        apiResponse(false, "Sale return {$id} wasn't found for the chosen company.", null, 404);
    }
    if ($r['ST'] !== 'N') {
        $what = EPP_SRT_STATUS[$r['ST']] ?? $r['ST'];
        apiResponse(false, "This sale return is {$what}; it can't be changed.", null, 409);
    }
    return $r;
}

/** The return's lines: [{id, itemCode, descr, lotNo, binNo, unit, rate, despQty, qty, total, scheme, tax, net}]. */
function eppSrtLines(string $id, string $site): array
{
    return array_map(fn($r) => [
        'id' => (string)$r['ID'], 'itemCode' => eppSoT($r['ITEM_CODE']), 'descr' => eppSoT($r['DESCR']), 'lotNo' => eppSoT($r['LOT_NO']),
        'binNo' => eppSoT($r['BIN_NO']), 'unit' => eppSoT($r['UNIT']), 'rate' => eppSdpMoney(eppPoNumText($r['RATE'])),
        'despQty' => eppSdpQty(eppPoNumText($r['DESP_QTY'])), 'qty' => eppSdpQty(eppPoNumText($r['QTY'])),
        'total' => eppSdpMoney(eppPoNumText($r['TOT'])), 'scheme' => eppSdpMoney(eppPoNumText($r['SCH'])),
        'tax' => eppSdpMoney(eppPoNumText($r['TAX'])), 'net' => eppSdpMoney(eppPoNumText($r['NET'])),
    ], multiRec(
        "SELECT TO_CHAR(L.ID) AS ID, L.ITEM_CODE, I.DESCR, L.LOT_NO, L.BIN_NO,
                (SELECT MAX(S.UNIT) FROM BCS_SITE_ITEMS S WHERE S.ITEM_CODE = L.ITEM_CODE AND S.SITE_CODE = :p_site) AS UNIT,
                " . eppSdpNumSql('NVL(L.RATE, 0)') . " AS RATE, " . eppSdpNumSql('L.QUANTITY') . " AS QTY,
                " . eppSdpNumSql('ROUND(L.QUANTITY * NVL(L.RATE, 0), 2)') . " AS TOT, " . eppSdpNumSql('NVL(L.SCHEME_DISC, 0)') . " AS SCH,
                " . eppSdpNumSql('NVL(L.TAX_AMT, 0)') . " AS TAX, " . eppSdpNumSql('NVL(L.NET_AMT, 0)') . " AS NET,
                (SELECT " . eppSdpNumSql('NVL(SUM(D.QUANTITY), 0)') . " FROM BCS_DESPATCH_DETAILS D WHERE D.ID = L.LINE_NO_INVTRACE) AS DESP_QTY
           FROM BCS_SO_RETURN_DET L LEFT JOIN BCS_ITEM I ON I.ITEM_CODE = L.ITEM_CODE
          WHERE L.TRAN_ID = :p_id
          ORDER BY L.ID",
        [':p_id' => $id, ':p_site' => $site]
    ) ?: []);
}

/**
 * The totals as the old page: {totals {qty, amount, scheme, tax}, taxes, gross, rounding, net}; gross = amount - scheme +
 * tax, rounded to the rupee.
 */
function eppSrtSummary(string $id, array $lines, string $orderIso): array
{
    $sum = fn($k) => array_sum(array_map(fn($l) => (float)str_replace(',', '', $l[$k]), $lines));
    $amount = round($sum('total'), 2);
    $scheme = round($sum('scheme'), 2);
    $tax = round($sum('tax'), 2);
    $gross = round($amount - $scheme + $tax, 2);
    $rnd = round(round($gross) - $gross, 2);
    return [
        'totals' => ['qty' => eppSdpQty($sum('qty')), 'amount' => eppSdpMoney($amount), 'scheme' => eppSdpMoney($scheme), 'tax' => eppSdpMoney($tax)],
        'taxes' => $lines ? eppSdpTaxes($id, $orderIso) : [],
        'gross' => eppSdpMoney($gross), 'rounding' => eppSdpMoney($rnd), 'net' => eppSdpMoney($gross + $rnd),
    ];
}

/** {ret, lines, summary, items} of a return, or null. */
function eppSrtLoad(string $id, string $site): ?array
{
    $r = eppSrtRow($id);
    if (!$r) {
        return null;
    }
    $inv = eppSoT($r['INVOICE_ID']);
    $info = eppSrtInvoiceInfo($inv, eppSoT($r['SITE_CODE']), $id) ?? [];
    $cr = multiRec("SELECT TRAN_ID, CONFIRMED FROM BCS_DRCR_RCP WHERE SRETURN_NO = :p_id ORDER BY TRAN_ID DESC", [':p_id' => $id])[0] ?? [];
    $lines = eppSrtLines($id, eppSoT($r['SITE_CODE']));
    $net = (float)eppPoNumText($r['NET']);
    $tax = (float)eppPoNumText($r['TAX']);
    return [
        'ret' => [
            'id' => eppSoT($r['TRAN_ID']), 'tranDate' => (string)$r['TRAN_ISO'], 'invoiceId' => $inv, 'retOpt' => eppSoT($r['RET_OPT']),
            'remarks' => eppSoT($r['REMARKS']), 'site' => eppSoT($r['SITE_CODE']), 'status' => $r['ST'],
            'statusText' => EPP_SRT_STATUS[$r['ST']] ?? $r['ST'], 'amount' => eppSdpMoney($net - $tax), 'taxAmt' => eppSdpMoney($tax),
            'netAmt' => eppSdpMoney($net), 'crNo' => eppSoT($cr['TRAN_ID'] ?? ''), 'crConfirmed' => eppSoT($cr['CONFIRMED'] ?? '') === 'Y',
            'lineCount' => count($lines),
        ] + array_diff_key($info, ['invoiceId' => 1]),
        'lines' => $lines,
        'summary' => eppSrtSummary($id, $lines, (string)($info['soDate'] ?? '')),
        'items' => eppSrtItems($inv),
    ];
}

/* ---------------------------------------------------------------- saving */

/** Net and tax of the return from its lines (old updateAmt). */
function eppSrtUpdateAmt(string $id): void
{
    $b = [':p_id' => $id];
    eppTaskExec(
        "UPDATE BCS_SO_RETURN R
            SET TAX_AMT = (SELECT NVL(SUM(TAX_AMT), 0) FROM BCS_SO_RETURN_DET D WHERE D.TRAN_ID = R.TRAN_ID),
                NET_AMT = (SELECT NVL(SUM(NET_AMT), 0) FROM BCS_SO_RETURN_DET D WHERE D.TRAN_ID = R.TRAN_ID)
          WHERE R.TRAN_ID = :p_id",
        $b
    );
}

/**
 * The invoice's lot lines of an item (or all items): [{detId, itemCode, lotNo, binNo, rate, clg, cost, qty, sodet, soNo,
 * chap, cls, env, factor, perF}], with each line's tax setting from the invoice and scheme from its order line.
 */
function eppSrtInvLots(string $inv, string $item = ''): array
{
    $rows = multiRec(
        "SELECT TO_CHAR(D.ID) AS DET, D.ITEM_CODE, D.LOT_NO, D.BIN_NO, " . eppSdpNumSql('NVL(D.RATE_STDUOM, 0)') . " AS RATE,
                " . eppSdpNumSql('NVL(D.RATE_CLG, 0)') . " AS CLG, " . eppSdpNumSql('NVL(D.COST_RATE, 0)') . " AS COST,
                " . eppSdpNumSql('D.QUANTITY') . " AS QTY, TO_CHAR(D.SODET_ID) AS SODET, D.SORD_NO,
                (SELECT MAX(V.TAX_CHAP) FROM BCS_SO_INVOICE_DETAILS V WHERE V.INVOICE_ID = D.DESP_ID AND V.LINE_NO = D.ID) AS CHAP,
                (SELECT MAX(V.TAX_CLASS) FROM BCS_SO_INVOICE_DETAILS V WHERE V.INVOICE_ID = D.DESP_ID AND V.LINE_NO = D.ID) AS CLS,
                (SELECT MAX(V.TAX_ENV) FROM BCS_SO_INVOICE_DETAILS V WHERE V.INVOICE_ID = D.DESP_ID AND V.LINE_NO = D.ID) AS ENV,
                (SELECT MAX(V.TAX_CHAP) FROM BCS_SO_INVOICE_DETAILS V WHERE V.INVOICE_ID = D.DESP_ID AND V.ITEM_CODE = D.ITEM_CODE) AS CHAP2,
                (SELECT MAX(V.TAX_CLASS) FROM BCS_SO_INVOICE_DETAILS V WHERE V.INVOICE_ID = D.DESP_ID AND V.ITEM_CODE = D.ITEM_CODE) AS CLS2,
                (SELECT MAX(V.TAX_ENV) FROM BCS_SO_INVOICE_DETAILS V WHERE V.INVOICE_ID = D.DESP_ID AND V.ITEM_CODE = D.ITEM_CODE) AS ENV2,
                (SELECT MAX(X.SCHEME_CODE) FROM BCS_SO_ITEMS X
                  WHERE X.SALE_ORDER = D.SORD_NO AND X.ITEM_CODE = D.ITEM_CODE AND X.ITEM_REF = D.SODET_ID AND X.NATURE = 'F') AS SCHEME
           FROM BCS_DESPATCH_DETAILS D
          WHERE D.DESP_ID = :p_inv AND (:p_item IS NULL OR D.ITEM_CODE = :p_item)
          ORDER BY D.ITEM_CODE, D.ID",
        [':p_inv' => $inv, ':p_item' => $item === '' ? null : $item]
    ) ?: [];
    return array_map(function ($r) {
        [$factor, $perF] = eppSdpScheme(eppSoT($r['SCHEME']), eppSoT($r['ITEM_CODE']));
        return [
            'detId' => (string)$r['DET'], 'itemCode' => eppSoT($r['ITEM_CODE']), 'lotNo' => eppSoT($r['LOT_NO']), 'binNo' => eppSoT($r['BIN_NO']),
            'rate' => (float)eppPoNumText($r['RATE']), 'clg' => (float)eppPoNumText($r['CLG']), 'cost' => (float)eppPoNumText($r['COST']),
            'qty' => (float)eppPoNumText($r['QTY']), 'sodet' => (string)$r['SODET'], 'soNo' => eppSoT($r['SORD_NO']),
            'chap' => eppSoT($r['CHAP']) ?: eppSoT($r['CHAP2']), 'cls' => eppSoT($r['CLS']) ?: eppSoT($r['CLS2']),
            'env' => eppSoT($r['ENV']) ?: eppSoT($r['ENV2']), 'factor' => $factor, 'perF' => $perF,
        ];
    }, $rows);
}

/** What other returns (not cancelled) took of each invoice lot line: {detId => qty}. */
function eppSrtReturnedElsewhere(string $inv, string $id): array
{
    return eppSdpSums(
        "SELECT TO_CHAR(L.LINE_NO_INVTRACE) AS K, " . eppSdpNumSql('SUM(L.QUANTITY)') . " AS Q
           FROM BCS_SO_RETURN_DET L JOIN BCS_SO_RETURN R ON R.TRAN_ID = L.TRAN_ID
          WHERE L.INVOICE_ID = :p_inv AND L.TRAN_ID <> :p_id AND NVL(R.STATUS, 'N') <> 'X'
          GROUP BY L.LINE_NO_INVTRACE",
        [':p_inv' => $inv, ':p_id' => $id]
    );
}

/** Inserts one return line for an invoice lot line, with its scheme discount and tax (S-RET, on the order date). */
function eppSrtAddLine(string $id, string $inv, array $lot, float $qty, string $bin, string $orderIso, string $fe, string $by): void
{
    $num = fn($b) => eppItemNumSql($b);
    $scheme = eppSdpDisc($qty, $lot['rate'], $lot['factor'], $lot['perF']);
    $schemeClg = eppSdpDisc($qty, $lot['clg'], $lot['factor'], $lot['perF']);
    $taxable = round($qty * $lot['rate'] - $scheme, 2);
    $taxableClg = round($qty * $lot['clg'] - $schemeClg, 2);
    $b = [
        ':p_id' => $id, ':p_inv' => $inv, ':p_item' => $lot['itemCode'], ':p_qty' => eppSdpN($qty, 3), ':p_rate' => eppSdpN($lot['rate']),
        ':p_lot' => $lot['lotNo'], ':p_bin' => $bin ?: null, ':p_cls' => $lot['cls'] ?: null, ':p_chap' => $lot['chap'] ?: null,
        ':p_env' => $lot['env'] ?: null, ':p_clg' => eppSdpN($lot['clg']), ':p_cost' => eppSdpN($lot['cost']), ':p_so' => $lot['soNo'] ?: null,
        ':p_trace' => $lot['detId'], ':p_by' => $by, ':p_sch' => eppSdpN($scheme, 2), ':o_id' => '',
    ];
    eppTaskExec(
        "INSERT INTO BCS_SO_RETURN_DET (TRAN_ID, LINE_NO, INVOICE_ID, ITEM_CODE, QUANTITY, NET_AMT, STATUS, REAS_CODE, RATE, LOT_NO, BIN_NO,
                                        TAX_CLASS, TAX_CHAP, TAX_ENV, RATE_STDUOM, TAX_AMT, RATE_CLG, RATE_STD, COST_RATE, SALE_ORDER,
                                        LINE_NO_INVTRACE, CHG_DATE, CHG_USER, SCHEME_DISC)
         VALUES (:p_id, 1, :p_inv, :p_item, {$num(':p_qty')}, 0, 'N', '1', {$num(':p_rate')}, :p_lot, :p_bin, :p_cls, :p_chap, :p_env,
                 {$num(':p_rate')}, 0, {$num(':p_clg')}, {$num(':p_rate')}, {$num(':p_cost')}, :p_so, TO_NUMBER(:p_trace), SYSDATE, :p_by,
                 {$num(':p_sch')})
         RETURNING TO_CHAR(ID) INTO :o_id",
        $b,
        [':o_id']
    );
    $detId = (string)$b[':o_id'];
    $tax = eppSdpTaxIns($id, $orderIso !== '' ? $orderIso : date('Y-m-d'), $lot['itemCode'], $lot['lotNo'], $fe, $lot['chap'], $lot['cls'],
        $lot['env'], $taxable, $taxableClg, $detId, $by, 'S-RET');
    if ($tax === null) {
        eppSdpFail("The tax of {$lot['itemCode']} (lot {$lot['lotNo']}) couldn't be worked out.");
    }
    $ub = [':p_tax' => eppSdpN($tax, 2), ':p_net' => eppSdpN($taxable + $tax, 2), ':p_det' => $detId];
    eppTaskExec("UPDATE BCS_SO_RETURN_DET SET TAX_AMT = {$num(':p_tax')}, NET_AMT = {$num(':p_net')} WHERE ID = TO_NUMBER(:p_det)", $ub);
}

/** Complete return: every lot line of the invoice in full, back to its despatch bin (lines and tax redone). */
function eppSrtFillComplete(string $id, string $inv, string $orderIso, string $fe, string $by): void
{
    $b = [':p_id' => $id];
    eppTaskExec("DELETE FROM BCS_TAX_TRAN WHERE TRAN_ID = :p_id", $b);
    $b = [':p_id' => $id];
    eppTaskExec("DELETE FROM BCS_SO_RETURN_DET WHERE TRAN_ID = :p_id", $b);
    foreach (eppSrtInvLots($inv) as $lot) {
        if ($lot['qty'] > 0) {
            eppSrtAddLine($id, $inv, $lot, $lot['qty'], $lot['binNo'], $orderIso, $fe, $by);
        }
    }
    eppSrtUpdateAmt($id);
}

/** Saves the header (new or New); stops with field errors. Returns the return's number. */
function eppSrtSave(array $in, string $site, string $empCode): string
{
    $num = fn($b) => eppItemNumSql($b);
    $by = eppSoBy($empCode);
    $id = mb_strtoupper(trim((string)($in['id'] ?? '')));
    $inv = mb_strtoupper(trim((string)($in['invoiceId'] ?? '')));
    $opt = (string)($in['retOpt'] ?? '');
    $remarks = mb_strtoupper(trim(preg_replace('/\s+/u', ' ', (string)($in['remarks'] ?? ''))));
    $old = $id !== '' ? eppSrtEditable($id, $site) : null;
    $hasLines = $old && (int)(multiRec("SELECT COUNT(*) AS N FROM BCS_SO_RETURN_DET WHERE TRAN_ID = :p_id", [':p_id' => $id])[0]['N'] ?? 0) > 0;

    $e = [];
    $info = $inv === '' ? null : eppSrtInvoiceInfo($inv, $site, $id);
    if ($inv === '') {
        $e['invoiceId'] = "Please select the invoice.";
    } elseif (!$info) {
        $e['invoiceId'] = "Invoice {$inv} isn't an authorized invoice of this company.";
    } elseif ($hasLines && $inv !== eppSoT($old['INVOICE_ID'])) {
        $e['invoiceId'] = "This return has lines; its invoice can't be changed.";
    }
    if ($hasLines) {
        $opt = eppSoT($old['RET_OPT']) ?: $opt; // fixed once it has lines, as the old page
    } elseif ($info && $info['otherReturns'] > 0) {
        $opt = 'P'; // the invoice already has a return: only partial
    }
    if (!isset(EPP_SRT_OPTS[$opt])) {
        $e['retOpt'] = "Please select the return option.";
    }
    if (mb_strlen($remarks) > 60) {
        $e['remarks'] = "The remarks can be 60 characters at most.";
    }
    $date = $old ? (string)$old['TRAN_ISO'] : eppSdpToday();
    if ($date === '') {
        $e['tranDate'] = "Today isn't in the EPP year chosen; a return can't be made in it.";
    }
    if ($e) {
        apiResponse(false, reset($e), null, 400, $e);
    }

    $invRow = multiRec(
        "SELECT S.ITEM_SER, S.PRICE_LIST, S.PRICE_LIST_CLG, I.CURR_CODE, TO_CHAR(I.EXCH_RATE) AS RT, I.LR_NO, TO_CHAR(I.LR_DATE, 'YYYY-MM-DD') AS LR_ISO,
                I.LORRY_NO
           FROM BCS_SO_INVOICE I JOIN BCS_SALES_ORDER S ON S.SALE_ORDER = I.SALE_ORDER WHERE I.INVOICE_ID = :p_inv",
        [':p_inv' => $inv]
    )[0] ?? [];
    $b = [
        ':p_date' => $date, ':p_inv' => $inv, ':p_cust' => $info['custCode'], ':p_ser' => eppSoT($invRow['ITEM_SER'] ?? '') ?: null,
        ':p_opt' => $opt, ':p_site' => $site, ':p_rem' => $remarks ?: null, ':p_curr' => eppSoT($invRow['CURR_CODE'] ?? '') ?: null,
        ':p_rt' => eppPoNumText($invRow['RT'] ?? '') ?: '1', ':p_lr' => eppSoT($invRow['LR_NO'] ?? '') ?: null,
        ':p_lrd' => ($invRow['LR_ISO'] ?? '') ?: null, ':p_lorry' => eppSoT($invRow['LORRY_NO'] ?? '') ?: null,
        ':p_pl' => eppSoT($invRow['PRICE_LIST'] ?? '') ?: null, ':p_plc' => eppSoT($invRow['PRICE_LIST_CLG'] ?? '') ?: null, ':p_by' => $by,
    ];
    if ($old) {
        $b[':p_id'] = $id;
        unset($b[':p_date']);
        eppTaskExec(
            "UPDATE BCS_SO_RETURN
                SET INVOICE_ID = :p_inv, CUST_CODE = :p_cust, ITEM_SER = :p_ser, RET_OPT = :p_opt, SITE_CODE = :p_site, REMARKS = :p_rem,
                    CURR_CODE = :p_curr, EXCH_RATE = {$num(':p_rt')}, LR_NO = :p_lr, LR_DATE = TO_DATE(:p_lrd, 'YYYY-MM-DD'),
                    LORRY_NO = :p_lorry, PRICE_LIST = :p_pl, PRICE_LIST_CLG = :p_plc, CHG_ON = SYSDATE, CHG_BY = :p_by
              WHERE TRAN_ID = :p_id",
            $b
        );
    } else {
        $id = eppSdpNeedId($site, 'SR');
        $b[':p_id'] = $id;
        eppTaskExec(
            "INSERT INTO BCS_SO_RETURN (TRAN_ID, TRAN_DATE, TRAN_TYPE, EFF_DATE, INVOICE_ID, CUST_CODE, ITEM_SER, RET_OPT, SITE_CODE, REMARKS,
                                        CURR_CODE, EXCH_RATE, NET_AMT, LR_NO, LR_DATE, LORRY_NO, PRICE_LIST, CONFIRMED, TAX_AMT, STATUS,
                                        PRICE_LIST_CLG, CHG_ON, CHG_BY)
             VALUES (:p_id, TO_DATE(:p_date, 'YYYY-MM-DD'), 'SR', TO_DATE(:p_date, 'YYYY-MM-DD'), :p_inv, :p_cust, :p_ser, :p_opt, :p_site,
                     :p_rem, :p_curr, {$num(':p_rt')}, 0, :p_lr, TO_DATE(:p_lrd, 'YYYY-MM-DD'), :p_lorry, :p_pl, 'N', 0, 'N', :p_plc,
                     SYSDATE, :p_by)",
            $b
        );
    }
    // Complete: the whole invoice, every time it's saved (as the old page).
    if ($opt === 'C') {
        [$fe] = eppSoFin($site);
        eppSrtFillComplete($id, $inv, $info['soDate'], $fe, $by);
    }
    return $id;
}

/**
 * The item popup (Partial): the invoice's lot lines of the item with what's left to return and this return's lines:
 * [{detId, lotNo, binNo, rate, despQty, balance, qty, scheme}].
 */
function eppSrtItemLots(string $id, string $site, string $item): array
{
    $r = eppSrtRow($id);
    if (!$r || eppSoT($r['SITE_CODE']) !== $site) {
        apiResponse(false, "Sale return {$id} wasn't found for the chosen company.", null, 404);
    }
    $inv = eppSoT($r['INVOICE_ID']);
    $elsewhere = eppSrtReturnedElsewhere($inv, $id);
    $mine = [];
    foreach (multiRec(
        "SELECT TO_CHAR(LINE_NO_INVTRACE) AS K, BIN_NO, " . eppSdpNumSql('QUANTITY') . " AS Q FROM BCS_SO_RETURN_DET
          WHERE TRAN_ID = :p_id AND ITEM_CODE = :p_item",
        [':p_id' => $id, ':p_item' => $item]
    ) ?: [] as $m) {
        $mine[(string)$m['K']] = ['qty' => (float)eppPoNumText($m['Q']), 'bin' => eppSoT($m['BIN_NO'])];
    }
    return array_map(fn($l) => [
        'detId' => $l['detId'], 'lotNo' => $l['lotNo'], 'binNo' => $mine[$l['detId']]['bin'] ?? $l['binNo'],
        'rate' => eppSdpMoney($l['rate']), 'despQty' => eppSdpQty($l['qty']),
        'balance' => eppSdpQty(max(0.0, round($l['qty'] - ($elsewhere[$l['detId']] ?? 0), 3))),
        'qty' => isset($mine[$l['detId']]) ? eppSdpQty($mine[$l['detId']]['qty']) : '',
        'factor' => $l['factor'], 'perF' => $l['perF'],
    ], eppSrtInvLots($inv, $item));
}

/** Partial: saves an item's lines ({detId, qty, binNo} per lot), each within its balance and with a bin. */
function eppSrtSaveItem(string $id, string $site, string $item, array $in, string $empCode): void
{
    $r = eppSrtEditable($id, $site);
    if (eppSoT($r['RET_OPT']) !== 'P') {
        apiResponse(false, "A complete return takes the whole invoice; its lines can't be chosen.", null, 409);
    }
    $by = eppSoBy($empCode);
    $inv = eppSoT($r['INVOICE_ID']);
    $lots = [];
    foreach (eppSrtInvLots($inv, $item) as $l) {
        $lots[$l['detId']] = $l;
    }
    if (!$lots) {
        apiResponse(false, "Item {$item} isn't on invoice {$inv}.", null, 400);
    }
    $elsewhere = eppSrtReturnedElsewhere($inv, $id);
    $bins = array_column(eppSrtBins(), 'value', 'value');
    $want = [];
    $e = [];
    foreach ($in as $x) {
        $det = (string)($x['detId'] ?? '');
        $q = trim((string)($x['qty'] ?? ''));
        if ($q === '' || (float)$q == 0.0) {
            continue;
        }
        if (!isset($lots[$det])) {
            apiResponse(false, "A lot line isn't on invoice {$inv}. Please reopen the item.", null, 400);
        }
        $lot = $lots[$det];
        $bal = round($lot['qty'] - ($elsewhere[$det] ?? 0), 3);
        $bin = trim((string)($x['binNo'] ?? ''));
        if (!is_numeric($q) || (float)$q < 0) {
            $e[$det] = "Lot {$lot['lotNo']}: please enter a valid quantity.";
        } elseif ((float)$q > $bal + 0.0005) {
            $e[$det] = "Lot {$lot['lotNo']}: at most " . eppSdpQty($bal) . " can be returned.";
        } elseif (!isset($bins[$bin])) {
            $e[$det] = "Lot {$lot['lotNo']}: please select the bin it goes back to.";
        } else {
            $want[$det] = [round((float)$q, 3), $bin];
        }
    }
    if ($e) {
        apiResponse(false, reset($e), null, 400, $e);
    }
    $b = [':p_id' => $id, ':p_item' => $item];
    eppTaskExec(
        "DELETE FROM BCS_TAX_TRAN WHERE TRAN_ID = :p_id AND TAX_ON IN (SELECT TO_CHAR(ID) FROM BCS_SO_RETURN_DET WHERE TRAN_ID = :p_id AND ITEM_CODE = :p_item)",
        $b
    );
    $b = [':p_id' => $id, ':p_item' => $item];
    eppTaskExec("DELETE FROM BCS_SO_RETURN_DET WHERE TRAN_ID = :p_id AND ITEM_CODE = :p_item", $b);
    [$fe] = eppSoFin($site);
    $orderIso = (string)(eppSrtInvoiceInfo($inv, $site, $id)['soDate'] ?? '');
    foreach ($want as $det => [$q, $bin]) {
        eppSrtAddLine($id, $inv, $lots[$det], $q, $bin, $orderIso, $fe, $by);
    }
    eppSrtUpdateAmt($id);
}

/** The bins of the lines ({lineId => bin}). */
function eppSrtSaveBins(string $id, string $site, array $in): void
{
    eppSrtEditable($id, $site);
    $bins = array_column(eppSrtBins(), 'value', 'value');
    foreach ($in as $line => $bin) {
        $bin = trim((string)$bin);
        if ($bin !== '' && !isset($bins[$bin])) {
            apiResponse(false, "Bin {$bin} isn't a stock bin.", null, 400);
        }
        $b = [':p_bin' => $bin ?: null, ':p_line' => (string)$line, ':p_id' => $id];
        eppTaskExec("UPDATE BCS_SO_RETURN_DET SET BIN_NO = :p_bin WHERE ID = TO_NUMBER(:p_line) AND TRAN_ID = :p_id", $b);
    }
}

/** Deletes a line with its tax (Partial). */
function eppSrtDeleteLine(string $id, string $site, string $line): void
{
    $r = eppSrtEditable($id, $site);
    if (eppSoT($r['RET_OPT']) !== 'P' || !ctype_digit($line)) {
        apiResponse(false, "Lines of a complete return can't be deleted one by one.", null, 409);
    }
    $b = [':p_id' => $id, ':p_line' => $line];
    eppTaskExec("DELETE FROM BCS_TAX_TRAN WHERE TRAN_ID = :p_id AND TAX_ON = :p_line", $b);
    $b = [':p_id' => $id, ':p_line' => $line];
    eppTaskExec("DELETE FROM BCS_SO_RETURN_DET WHERE TRAN_ID = :p_id AND ID = TO_NUMBER(:p_line)", $b);
    eppSrtUpdateAmt($id);
}

/** Send for authorization: needs lines, each with a bin; raises "sale_return". */
function eppSrtSend(string $id, string $site, string $empCode): void
{
    $r = eppSrtEditable($id, $site);
    $lines = eppSrtLines($id, $site);
    if (!$lines) {
        apiResponse(false, "Please add the items returned first.", null, 400);
    }
    $noBin = array_filter($lines, fn($l) => $l['binNo'] === '');
    if ($noBin) {
        $l = reset($noBin);
        apiResponse(false, "Please select the bin of {$l['itemCode']} (lot {$l['lotNo']}) and save the bins first.", null, 400);
    }
    $cust = eppSoT($r['CUST_CODE']);
    $name = eppSoT(multiRec("SELECT CUST_NAME FROM BCS_CUSTOMER WHERE CUST_CODE = :p_c", [':p_c' => $cust])[0]['CUST_NAME'] ?? '');
    $b = [':p_id' => $id];
    eppTaskExec("UPDATE BCS_SO_RETURN SET STATUS = 'T' WHERE TRAN_ID = :p_id AND NVL(STATUS, 'N') = 'N'", $b);
    eppSdpRaiseTask(EPP_SRT_TASK, $id, "{$cust} - {$name}", $site, '', (string)$r['TRAN_ISO'], $empCode);
}

/* ---------------------------------------------------------------- authorization */

/** Before deciding a "sale_return" task: pending, at the login site. */
function eppSrtCheckDecide(string $id): void
{
    $r = eppSrtRow($id);
    if (!$r) {
        apiResponse(false, "This sale return no longer exists.", null, 404);
    }
    if ($r['ST'] !== 'T') {
        $what = EPP_SRT_STATUS[$r['ST']] ?? $r['ST'];
        apiResponse(false, "This sale return is {$what}, not pending authorization.", null, 409);
    }
    $site = eppSoT($r['SITE_CODE']);
    if ($site !== eppTaskSite()) {
        apiResponse(false, "This sale return belongs to {$site}. Please choose that company to authorize it.", null, 400);
    }
}

/** The "sale_return" task was decided (inside decideEppTask's transaction): reject -> New; authorize -> the postings. */
function eppSrtDecided(string $id, string $decision, string $empCode, string $taskId): void
{
    if ($decision !== 'C') {
        $b = [':p_id' => $id];
        eppTaskExec("UPDATE BCS_SO_RETURN SET CONFIRMED = 'N', CONF_DATE = SYSDATE, STATUS = 'N' WHERE TRAN_ID = :p_id AND STATUS = 'T'", $b);
        $b = [':p_id' => $id];
        eppTaskExec("UPDATE BCS_SO_RETURN_DET SET STATUS = 'N' WHERE TRAN_ID = :p_id", $b);
        return;
    }
    eppSrtAuthorize($id, $empCode, $taskId);
}

/** The credit note approver for an amount (BCS_AUTH_CONTROL 'CRNRCP', first in sequence, with a current transfer). */
function eppSrtCrApprover(string $site, float $amount): string
{
    return eppSoT(multiRec(
        "SELECT * FROM (
            SELECT NVL((SELECT MAX(T.EMP_CODE_TO) FROM BCS_AUTH_EMP_TRANSFER T
                         WHERE T.TRAN_SER = C.TRAN_SER AND T.EMP_CODE_FROM = E.EMP_CODE
                           AND TRUNC(SYSDATE) BETWEEN TRUNC(T.EFFEC_FROM) AND TRUNC(T.EFFEC_TO)), E.EMP_CODE) AS EMP
              FROM BCS_AUTH_CONTROL C JOIN BCS_AUTH_EMP E ON E.AUTH_ID = C.ID
             WHERE " . eppItemNumSql(':p_amt') . " BETWEEN C.MIN_AMT AND C.MAX_AMT AND C.SITE_CODE = :p_site
               AND C.TRAN_SER = 'CRNRCP' AND C.STATUS = 'A' AND E.STATUS = 'A'
             ORDER BY E.AUTH_SEQ)
          WHERE ROWNUM = 1",
        [':p_amt' => eppSdpN($amount, 2), ':p_site' => $site]
    )[0]['EMP'] ?? '');
}

/** One bcs_gentran.manual_gentran posting of the cash discount debit note ('C' / 'D'); stops when it fails. */
function eppSrtManualGentran(array $c, ?string $sundry, string $acct, string $cctr, float $amount, string $dc, string $flag): void
{
    $num = fn($b) => eppItemNumSql($b);
    $res = eppPurPlsql(
        "DECLARE l_trace VARCHAR2(20); l_res NUMBER;
         BEGIN
             bcs_gentran.manual_gentran('MDRCRD', :p_id, TO_DATE(:p_date, 'YYYY-MM-DD'), :p_site, NULL, :p_yr, :p_prd, :p_sund, :p_stype,
                                        :p_curr, {$num(':p_rt')}, :p_narr, :p_user, :p_acct, :p_cctr, {$num(':p_amt')}, :p_dc, :p_flag,
                                        l_trace, l_res);
             :o_res := TO_CHAR(l_res);
         END;",
        [
            ':p_id' => $c['id'], ':p_date' => $c['date'], ':p_site' => $c['site'], ':p_yr' => $c['year'], ':p_prd' => $c['prd'],
            ':p_sund' => $sundry, ':p_stype' => $sundry === null ? null : 'C', ':p_curr' => $c['curr'], ':p_rt' => $c['rate'],
            ':p_narr' => $c['narr'], ':p_user' => $c['user'], ':p_acct' => $acct, ':p_cctr' => $cctr === '' ? null : $cctr,
            ':p_amt' => eppSdpN($amount, 2), ':p_dc' => $dc, ':p_flag' => $flag,
        ],
        [':o_res']
    );
    if (trim((string)$res[':o_res']) === '-1') {
        eppSdpFail("The cash discount debit note's posting failed (account {$acct}).");
    }
}

/**
 * Authorizing a return (as the old page): stock back into the bins; when it has a value, the credit note with its task,
 * the S-RET gentran, the cash discount debit note and the S4 total. A retail return ($retail, old
 * so_return_sv.php?retailSaleReturn) has no cash discount debit note or S4 total.
 */
function eppSrtAuthorize(string $id, string $empCode, string $taskId, bool $retail = false): void
{
    $num = fn($b) => eppItemNumSql($b);
    $site = eppTaskSite();
    [$year] = eppPoYear();
    [$fe, $siteCurr] = eppSoFin($site);
    $by = eppSoBy($empCode);
    $b = [':p_id' => $id];
    eppTaskExec("UPDATE BCS_SO_RETURN SET TRAN_ID = TRAN_ID WHERE TRAN_ID = :p_id", $b);
    $r = eppSrtRow($id);
    $b = [':p_id' => $id];
    eppTaskExec("UPDATE BCS_SO_RETURN SET CONFIRMED = 'Y', CONF_DATE = SYSDATE, STATUS = 'C' WHERE TRAN_ID = :p_id AND STATUS = 'T'", $b);
    $b = [':p_id' => $id];
    eppTaskExec("UPDATE BCS_SO_RETURN_DET SET STATUS = 'C' WHERE TRAN_ID = :p_id", $b);

    $date = (string)$r['TRAN_ISO'];
    $inv = eppSoT($r['INVOICE_ID']);
    $cust = eppSoT($r['CUST_CODE']);
    $invRow = multiRec(
        "SELECT FIN_ENTITY, SITE_CODE, CR_TERM, SALE_ORDER FROM BCS_SO_INVOICE WHERE INVOICE_ID = :p_inv",
        [':p_inv' => $inv]
    )[0] ?? [];
    $so = multiRec(
        "SELECT SALE_ORDER, ITEM_SER, ORDER_TYPE, CURR_CODE, TO_CHAR(EXCH_RATE) AS RT FROM BCS_SALES_ORDER WHERE SALE_ORDER = :p_so",
        [':p_so' => eppSoT($invRow['SALE_ORDER'] ?? '')]
    )[0] ?? [];
    $c = multiRec("SELECT ACCT_CODE_AR, CCTR_CODE_AR FROM BCS_CUSTOMER WHERE CUST_CODE = :p_c", [':p_c' => $cust])[0] ?? [];
    $divsn = eppSoT(multiRec("SELECT MAX(DIVSN) AS D FROM BCS_RECEIVABLES WHERE REF_NO = :p_inv", [':p_inv' => $inv])[0]['D'] ?? '');
    $curr = eppSoT($so['CURR_CODE'] ?? '') ?: $siteCurr;
    $rate = eppPoNumText($so['RT'] ?? '') ?: '1';
    $net = (float)eppPoNumText($r['NET']);
    $rnd = eppSdpRounding() ? round(round($net) - $net, 2) : 0.0;
    $crAmt = round($net + $rnd, 2);
    $prd = eppSdpPeriod($date, $year);

    // The stock comes back into the lines' bins at the item's approved location, with the lot's dates.
    $lines = multiRec(
        "SELECT TO_CHAR(L.ID) AS ID, L.ITEM_CODE, L.LOT_NO, L.BIN_NO, " . eppSdpNumSql('L.QUANTITY') . " AS QTY,
                " . eppSdpNumSql('NVL(L.COST_RATE, 0)') . " AS COST, " . eppSdpNumSql('NVL(L.RATE, 0)') . " AS RATE,
                " . eppSdpNumSql('NVL(L.RATE_CLG, 0)') . " AS CLG, " . eppSdpNumSql('NVL(L.SCHEME_DISC, 0)') . " AS SCH,
                " . eppSdpNumSql('NVL(L.TAX_AMT, 0)') . " AS TAX, " . eppSdpNumSql('NVL(L.NET_AMT, 0)') . " AS NET,
                L.TAX_CLASS, L.TAX_CHAP, L.TAX_ENV, TO_CHAR(L.LINE_NO_INVTRACE) AS TRACE, L.INVOICE_ID,
                (SELECT MAX(S.LOC_CODE_APRV) FROM BCS_SITE_ITEMS S WHERE S.ITEM_CODE = L.ITEM_CODE AND S.SITE_CODE = :p_site) AS LOC
           FROM BCS_SO_RETURN_DET L WHERE L.TRAN_ID = :p_id ORDER BY L.ID",
        [':p_id' => $id, ':p_site' => $site]
    ) ?: [];
    $cost = 0.0;
    foreach ($lines as $l) {
        $item = eppSoT($l['ITEM_CODE']);
        $lot = eppSoT($l['LOT_NO']);
        $loc = eppSoT($l['LOC']);
        $q = (float)eppPoNumText($l['QTY']);
        $cost += $q * (float)eppPoNumText($l['COST']);
        $dates = multiRec(
            "SELECT * FROM (SELECT TO_CHAR(MFG_DATE, 'YYYY-MM-DD') AS MFG, TO_CHAR(EXP_DATE, 'YYYY-MM-DD') AS EXP FROM BCS_STOCK_BALANCE
                             WHERE ITEM_CODE = :p_item AND LOT_NO = :p_lot AND SITE_CODE = :p_site AND LOC_CODE = :p_loc
                             ORDER BY ASON_DATE DESC)
              WHERE ROWNUM = 1",
            [':p_item' => $item, ':p_lot' => $lot, ':p_site' => $site, ':p_loc' => $loc]
        )[0] ?? [];
        $res = eppPurPlsql(
            "BEGIN :o_k := TO_CHAR(store_bin_proc.upd_stock_bal_recp(TO_DATE(:p_date, 'YYYY-MM-DD'), :p_item, :p_site, :p_lot, :p_bin,
                 {$num(':p_qty')}, :p_loc, 'S-RET', :p_id, {$num(':p_cost')}, TO_DATE(:p_mfg, 'YYYY-MM-DD'), TO_DATE(:p_exp, 'YYYY-MM-DD'))); END;",
            [
                ':p_date' => $date, ':p_item' => $item, ':p_site' => $site, ':p_lot' => $lot, ':p_bin' => eppSoT($l['BIN_NO']),
                ':p_qty' => eppSdpN($q, 3), ':p_loc' => $loc ?: null, ':p_id' => $id, ':p_cost' => eppSdpN((float)eppPoNumText($l['COST'])),
                ':p_mfg' => ($dates['MFG'] ?? '') ?: null, ':p_exp' => ($dates['EXP'] ?? '') ?: null,
            ],
            [':o_k']
        );
        $k = trim((string)$res[':o_k']);
        if ($k === '-1') {
            eppSdpFail("Unable to take {$item} (lot {$lot}) back into stock.");
        }
        if ($k === '-9') {
            eppSdpFail("The allocated stock of {$item} (lot {$lot}) would go negative.");
        }
    }
    if ($net <= 0) {
        return; // no value: no credit note or postings (as the old page)
    }

    // The credit note (not confirmed: its own task), one line per return line.
    $crNo = eppSdpNeedId($site, 'CR');
    $hb = [
        ':p_cr' => $crNo, ':p_date' => $date, ':p_fe' => eppSoT($invRow['FIN_ENTITY'] ?? '') ?: $fe, ':p_cust' => $cust,
        ':p_ar' => eppSoT($c['ACCT_CODE_AR'] ?? '') ?: null, ':p_cc' => eppSoT($c['CCTR_CODE_AR'] ?? '') ?: null, ':p_inv' => $inv,
        ':p_amt' => eppSdpN($crAmt, 2), ':p_curr' => $curr ?: null, ':p_rt' => $rate,
        ':p_rem' => "Auto Generated Credit Note For Sales Return No {$id}", ':p_site' => eppSoT($invRow['SITE_CODE'] ?? '') ?: $site,
        ':p_crt' => eppSoT($invRow['CR_TERM'] ?? '') ?: null, ':p_ser' => eppSoT($so['ITEM_SER'] ?? '') ?: null, ':p_rnd' => eppSdpN($rnd, 2),
        ':p_ret' => $id, ':p_by' => $by,
    ];
    eppTaskExec(
        "INSERT INTO BCS_DRCR_RCP (TRAN_ID, TRAN_DATE, FIN_ENTITY, CUST_CODE, ACCT_CODE, CCTR_CODE, EFF_DATE, INVOICE_ID, AMOUNT, CURR_CODE,
                                   EXCH_RATE, REMARKS, SITE_CODE, DRCR_FLAG, CONFIRMED, TRAN_SER, CR_TERM, ITEM_SER, ROUND_ADJ, SUNDRY_TYPE,
                                   SUNDRY_CODE, SRETURN_NO, CHG_DATE, CHG_USER)
         VALUES (:p_cr, TO_DATE(:p_date, 'YYYY-MM-DD'), :p_fe, :p_cust, :p_ar, :p_cc, TO_DATE(:p_date, 'YYYY-MM-DD'), :p_inv, {$num(':p_amt')},
                 :p_curr, {$num(':p_rt')}, :p_rem, :p_site, 'C', 'N', 'CRNRCP', :p_crt, :p_ser, {$num(':p_rnd')}, 'C', :p_cust, :p_ret,
                 SYSDATE, :p_by)",
        $hb
    );
    $s4Net = 0.0;
    foreach ($lines as $l) {
        $q = (float)eppPoNumText($l['QTY']);
        $lr = (float)eppPoNumText($l['RATE']);
        $s4Net += (float)eppPoNumText($l['NET']);
        $db = [
            ':p_cr' => $crNo, ':p_inv' => eppSoT($l['INVOICE_ID']), ':p_item' => eppSoT($l['ITEM_CODE']), ':p_cls' => eppSoT($l['TAX_CLASS']) ?: null,
            ':p_chap' => eppSoT($l['TAX_CHAP']) ?: null, ':p_env' => eppSoT($l['TAX_ENV']) ?: null,
            ':p_amt' => eppSdpN(round($q * $lr - (float)eppPoNumText($l['SCH']), 2), 2), ':p_tax' => eppPoNumText($l['TAX']) ?: '0',
            ':p_net' => eppPoNumText($l['NET']) ?: '0', ':p_cost' => eppPoNumText($l['COST']) ?: '0', ':p_rate' => eppPoNumText($l['RATE']) ?: '0',
            ':p_qty' => eppPoNumText($l['QTY']), ':p_clg' => eppPoNumText($l['CLG']) ?: '0', ':p_line' => (string)$l['ID'],
            ':p_trace' => (string)$l['TRACE'], ':p_lot' => eppSoT($l['LOT_NO']) ?: null,
        ];
        eppTaskExec(
            "INSERT INTO BCS_DRCR_RCP_DET (TRAN_ID, LINE_NO, INVOICE_ID, ITEM_CODE, TAX_CLASS, TAX_CHAP, TAX_ENV, DRCR_AMT, TAX_AMT, NET_AMT,
                                           REAS_CODE, COST_RATE, RATE_STD, QUANTITY, RATE, RATE_CLG, LINE_NO_SRET, LINE_NO_INVTRACE, LOT_NO)
             VALUES (:p_cr, 1, :p_inv, :p_item, :p_cls, :p_chap, :p_env, {$num(':p_amt')}, {$num(':p_tax')}, {$num(':p_net')}, '1',
                     {$num(':p_cost')}, {$num(':p_rate')}, {$num(':p_qty')}, {$num(':p_rate')}, {$num(':p_clg')}, TO_NUMBER(:p_line),
                     TO_NUMBER(:p_trace), :p_lot)",
            $db
        );
    }

    // GL: the stock's cost back.
    $base = ['id' => $id, 'date' => $date, 'site' => $site, 'itemSer' => eppSoT($so['ITEM_SER'] ?? ''), 'year' => $year, 'prd' => $prd,
             'type' => eppSoT($so['ORDER_TYPE'] ?? ''), 'user' => $by, 'curr' => $siteCurr];
    eppSdpGentran($base + ['ser' => 'S-RET', 'p' => [1 => eppSdpN($cost, 2), 2 => eppSdpN($cost, 2)]]);

    // The credit note's task, for its approver (by amount), referring to this task.
    eppSdpRaiseTask(EPP_SRT_CR_TASK, $crNo, "Auto Generated Credit Note For Sales Return No {$id}", $site, '', $date, $empCode);
    $approver = eppSrtCrApprover($site, $crAmt); // by the credit note's amount (the old page used the stock cost)
    $tb = [':p_emp' => $approver ?: null, ':p_ref' => $taskId === '' ? null : $taskId, ':p_code' => $crNo, ':p_site' => $site, ':p_grp' => EPP_SRT_CR_TASK];
    eppTaskExec(
        "UPDATE BCS_USER_TASKS SET EMP_CODE_FOR = :p_emp, REF_TASK_ID = TO_NUMBER(:p_ref)
          WHERE TRAN_CODE = :p_code AND SITE_CODE = :p_site AND STATUS = 'O'
            AND TASK_ID = (SELECT MAX(ID) FROM BCS_TASK_MASTER WHERE LOWER(TRIM(TASK_GRP)) = :p_grp)",
        $tb
    );

    if ($retail) {
        return;
    }

    // The cash discount given on the invoice (a cash discount credit note exists) comes back as a debit note.
    $hadCd = eppSoT(multiRec(
        "SELECT MAX(D.TRAN_ID) AS T FROM BCS_MISC_DRCR_RCP M JOIN BCS_MISC_DRCR_RCPDET D ON M.TRAN_ID = D.TRAN_ID
          WHERE M.TRAN_SER = 'MDRCRC' AND D.REF_NO = :p_inv",
        [':p_inv' => $inv]
    )[0]['T'] ?? '');
    if ($hadCd !== '') {
        $cd = multiRec(
            "SELECT ACCT_CODE, " . eppSdpNumSql('SUM(ABS(TAX_AMT))') . " AS AMT FROM BCS_TAX_TRAN
              WHERE TRAN_ID = :p_id AND TAX_FORM = 'N' GROUP BY ACCT_CODE ORDER BY ACCT_CODE",
            [':p_id' => $id]
        )[0] ?? [];
        $cdAmt = round((float)eppPoNumText($cd['AMT'] ?? '0'), 2);
        if ($cdAmt > 0) {
            $md = eppSdpNeedId($site, 'MD');
            $narr = "Cash Discount Auto Debit Note {$md} on Invoice No:{$inv}" . ($divsn !== '' ? " {$divsn}" : '');
            $mb = [
                ':p_md' => $md, ':p_date' => $date, ':p_fe' => $fe, ':p_site' => $site, ':p_cust' => $cust,
                ':p_ar' => eppSoT($c['ACCT_CODE_AR'] ?? '') ?: null, ':p_cc' => eppSoT($c['CCTR_CODE_AR'] ?? '') ?: null,
                ':p_amt' => eppSdpN($cdAmt, 2), ':p_curr' => $curr ?: null, ':p_rt' => $rate,
                ':p_rem' => mb_substr("Cash Discount Auto Debit Note on Invoice No:{$inv}" . ($divsn !== '' ? " {$divsn}" : ''), 0, 200), ':p_by' => $by,
            ];
            eppTaskExec(
                "INSERT INTO BCS_MISC_DRCR_RCP (TRAN_ID, TRAN_SER, TRAN_DATE, EFF_DATE, FIN_ENTITY, SITE_CODE, SUNDRY_TYPE, SUNDRY_CODE, ACCT_CODE,
                                                CCTR_CODE, AMOUNT, CURR_CODE, EXCH_RATE, REMARKS, DRCR_FLAG, CONFIRMED, CONF_DATE, EMP_CODE_APRV,
                                                TRAN_TYPE, CHG_USER, CHG_DATE)
                 VALUES (:p_md, 'MDRCRD', TO_DATE(:p_date, 'YYYY-MM-DD'), TO_DATE(:p_date, 'YYYY-MM-DD'), :p_fe, :p_site, 'C', :p_cust, :p_ar,
                         :p_cc, {$num(':p_amt')}, :p_curr, {$num(':p_rt')}, :p_rem, 'D', 'Y', SYSDATE, :p_by, 'CD', :p_by, SYSDATE)",
                $mb
            );
            $mdb = [':p_md' => $md, ':p_acct' => eppSoT($cd['ACCT_CODE'] ?? ''), ':p_amt' => eppSdpN($cdAmt, 2), ':p_inv' => $inv];
            eppTaskExec(
                "INSERT INTO BCS_MISC_DRCR_RCPDET (TRAN_ID, LINE_NO, ACCT_CODE, CCTR_CODE, AMOUNT, NET_AMT, TAX_AMT, REF_NO)
                 VALUES (:p_md, 1, :p_acct, 'CORP', {$num(':p_amt')}, {$num(':p_amt')}, 0, :p_inv)",
                $mdb
            );
            $rr = eppSdpNeedId($site, 'RR');
            $rb = [
                ':p_rr' => $rr, ':p_date' => $date, ':p_md' => $md, ':p_curr' => $curr ?: null, ':p_rt' => $rate, ':p_cust' => $cust,
                ':p_ar' => eppSoT($c['ACCT_CODE_AR'] ?? '') ?: null, ':p_cc' => eppSoT($c['CCTR_CODE_AR'] ?? '') ?: null, ':p_fe' => $fe,
                ':p_site' => $site, ':p_amt' => eppSdpN($cdAmt, 2), ':p_so' => eppSoT($invRow['SALE_ORDER'] ?? '') ?: null,
                ':p_div' => $divsn ?: null,
            ];
            eppTaskExec(
                "INSERT INTO BCS_RECEIVABLES (TRAN_ID, TRAN_SER, TRAN_DATE, REF_NO, REF_DATE, CURR_CODE, EXCH_RATE, CUST_CODE, ACCT_CODE, CCTR_CODE,
                                              DUE_DATE, FIN_ENTITY, SITE_CODE, TOT_AMT, ADJ_AMT, STATUS, STAT_DATE, DISCOUNT, TAX_AMT, EFF_DATE,
                                              REF_SER_ORG, SALE_ORDER, EXP_RCP_DATE, DIVSN, CHG_ON)
                 VALUES (:p_rr, 'MDRCRD', TO_DATE(:p_date, 'YYYY-MM-DD'), :p_md, TO_DATE(:p_date, 'YYYY-MM-DD'), :p_curr, {$num(':p_rt')}, :p_cust,
                         :p_ar, :p_cc, TO_DATE(:p_date, 'YYYY-MM-DD'), :p_fe, :p_site, {$num(':p_amt')}, 0, 'A', TO_DATE(:p_date, 'YYYY-MM-DD'), 0,
                         0, TO_DATE(:p_date, 'YYYY-MM-DD'), 'MDRCRD', :p_so, TO_DATE(:p_date, 'YYYY-MM-DD'), :p_div, SYSDATE)",
                $rb
            );
            $ctx = ['id' => $md, 'date' => $date, 'site' => $site, 'year' => $year, 'prd' => $prd, 'curr' => $curr, 'rate' => $rate,
                    'narr' => mb_substr($narr, 0, 200), 'user' => $by];
            eppSrtManualGentran($ctx, null, eppSoT($cd['ACCT_CODE'] ?? ''), 'CORP', $cdAmt, 'C', 'Y');
            eppSrtManualGentran($ctx, $cust, eppSoT($c['ACCT_CODE_AR'] ?? ''), eppSoT($c['CCTR_CODE_AR'] ?? ''), $cdAmt, 'D', 'N');
        }
    }

    // S4: the customer's despatch total of the month, less the return.
    $sb = [':p_net' => eppSdpN($s4Net, 2), ':p_cust' => $cust, ':p_prd' => $prd, ':p_fe' => $fe];
    eppTaskExec(
        "UPDATE BCS_S4_DATA SET TOT_DESP = NVL(TOT_DESP, 0) - {$num(':p_net')} WHERE CUST_CODE = :p_cust AND PRD_CODE = :p_prd AND FIN_ENTITY = :p_fe",
        $sb
    );
}
