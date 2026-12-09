<?php
/*
 * EPP > Purchase > Transaction > PO Amendment (old purchase_amd.php; saved by purchase_order_sv.php
 * saveDataAmd / saveDetAmd / delItemDetAmd / sendAuthAmd / authAmd).
 *
 *   BCS_PO_AMND          the amendment: AMD_NO (utility_proc.get_tranId(site, year, 'PA')), AMD_DATE, PURC_ORDER,
 *                        ORD_DATE (the order's), REMARKS, STATUS N new / T sent for authorization / C authorized,
 *                        CONFIRMED Y/N, CONF_DATE, CHG_DATE, CHG_USER.
 *   BCS_PO_AMND_DETAILS  the order's lines it changes: ITEM_CODE, QUANTITY, RATE, TAX_ENV, TAX_AMT, TOT_AMT
 *                        (tax by utility_proc.get_tax 'P-AMD'), STATUS N / C; on authorizing, the line's earlier
 *                        values in QUANTITY_OLD, RATE_OLD, TAX_ENV_OLD.
 *
 * Flow, as the old page: pick an authorized open order, save; add the lines to change (new quantity, rate,
 * tax environment); Send For Authorization (task "po_amnd"). Authorizing writes the new values to the order's
 * lines (tax worked out again, 'P-ORD', on the amendment date; a line delivered in full is closed), stamps the
 * amendment on the order and puts its totals in step; rejecting sets it back to New.
 *
 * Not carried over from the old page:
 * - an amendment can only be changed while New; its order can't change once it has lines;
 * - an order can have only one amendment in progress (New or pending) at a time;
 * - a new quantity can't be below what was already received (the old page only reset it on leaving the field);
 * - the amendment date must be in the chosen year and not before the order date;
 * - authorizing checks the order is still open.
 */

require_once __DIR__ . "/poCommon.php";

const EPP_PAM_PROC = 'purchase_amd.php';
const EPP_PAM_TASK = 'po_amnd';
const EPP_PAM_STATUS = [
    'N' => 'New',
    'T' => 'Pending Authorization',
    'C' => 'Authorized',
];

/** 'edit' for users with the screen, 'view' for authorizers of the task; stops otherwise. */
function eppPamAccess(string $empCode, bool $needEdit = false): string
{
    return eppItemAccess($empCode, EPP_PAM_PROC, 'PO Amendment', EPP_PAM_TASK, $needEdit);
}

/** Authorized, open orders of the site: [{value, label}]. $keep: an order to list anyway (the amendment's own). */
function eppPamOrders(string $site, string $keep = ''): array
{
    return eppPoOptions(
        "SELECT P.PURC_ORDER AS V, P.PURC_ORDER || ' - ' || S.SUPP_NAME AS D
           FROM BCS_PURCHASE_ORDER P JOIN BCS_SUPPLIER S ON S.SUPP_CODE = P.SUPP_CODE
          WHERE P.SITE_CODE_ORD = :p_site AND ((P.STATUS = 'O' AND P.CONFIRMED = 'Y') OR P.PURC_ORDER = :p_keep)
          ORDER BY 1",
        [':p_site' => $site, ':p_keep' => $keep]
    );
}

/** The site's amendments of the year for the picker, latest first: [{value, label}]. */
function eppPamList(string $site): array
{
    [, $fr, $to] = eppPoYear();
    if ($fr === '' || $to === '') {
        return [];
    }
    return eppPoOptions(
        "SELECT A.AMD_NO AS V, A.AMD_NO || ' - ' || P.PURC_ORDER || ' - ' || S.SUPP_NAME AS D
           FROM BCS_PO_AMND A JOIN BCS_PURCHASE_ORDER P ON P.PURC_ORDER = A.PURC_ORDER JOIN BCS_SUPPLIER S ON S.SUPP_CODE = P.SUPP_CODE
          WHERE P.SITE_CODE_ORD = :p_site AND A.AMD_DATE BETWEEN TO_DATE(:p_fr, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD')
          ORDER BY A.AMD_DATE DESC, A.AMD_NO DESC",
        [':p_site' => $site, ':p_fr' => $fr, ':p_to' => $to]
    );
}

/** The site's amendments of one month (the old list): [...]. */
function eppPamMonth(string $site, string $month): array
{
    return array_map(fn($r) => [
        'amdNo'      => trim((string)$r['AMD_NO']),
        'date'       => (string)$r['DT'],
        'poNo'       => trim((string)$r['PURC_ORDER']),
        'supplier'   => trim((string)$r['SUPP_NAME']),
        'remarks'    => trim((string)$r['REMARKS']),
        'lines'      => (int)$r['N'],
        'status'     => trim((string)$r['ST']),
        'statusText' => EPP_PAM_STATUS[trim((string)$r['ST'])] ?? trim((string)$r['ST']),
    ], multiRec(
        "SELECT A.AMD_NO, TO_CHAR(A.AMD_DATE, 'YYYY-MM-DD') AS DT, A.PURC_ORDER, S.SUPP_NAME, A.REMARKS, NVL(TRIM(A.STATUS), 'N') AS ST,
                (SELECT COUNT(*) FROM BCS_PO_AMND_DETAILS D WHERE D.AMD_NO = A.AMD_NO) AS N
           FROM BCS_PO_AMND A JOIN BCS_PURCHASE_ORDER P ON P.PURC_ORDER = A.PURC_ORDER JOIN BCS_SUPPLIER S ON S.SUPP_CODE = P.SUPP_CODE
          WHERE P.SITE_CODE_ORD = :p_site AND TRUNC(A.AMD_DATE, 'MM') = TO_DATE(:p_mon, 'YYYY-MM')
          ORDER BY A.AMD_DATE DESC, A.AMD_NO DESC",
        [':p_site' => $site, ':p_mon' => $month]
    ) ?: []);
}

/** The amendment's row (with its order's site, supplier, status), or null. */
function eppPamRow(string $amdNo): ?array
{
    if ($amdNo === '') {
        return null;
    }
    return multiRec(
        "SELECT A.AMD_NO, A.PURC_ORDER, A.REMARKS, NVL(TRIM(A.STATUS), 'N') AS STATUS, TO_CHAR(A.AMD_DATE, 'YYYY-MM-DD') AS AMD_ISO,
                TO_CHAR(A.AMD_DATE, 'DD-Mon-YYYY') AS AMD_TXT, P.SITE_CODE_ORD, P.SUPP_CODE, S.SUPP_NAME,
                NVL(TRIM(P.STATUS), 'N') AS PO_STATUS, TO_CHAR(P.ORD_DATE, 'YYYY-MM-DD') AS ORD_ISO, P.ITEM_SER, P.CURR_CODE
           FROM BCS_PO_AMND A JOIN BCS_PURCHASE_ORDER P ON P.PURC_ORDER = A.PURC_ORDER LEFT JOIN BCS_SUPPLIER S ON S.SUPP_CODE = P.SUPP_CODE
          WHERE A.AMD_NO = :p_amd",
        [':p_amd' => $amdNo]
    )[0] ?? null;
}

/** The amendment of the request at the login site and New; stops otherwise. */
function eppPamEditable(string $amdNo, string $site): array
{
    $a = eppPamRow($amdNo);
    if (!$a || trim((string)$a['SITE_CODE_ORD']) !== $site) {
        apiResponse(false, "This amendment wasn't found for the chosen company.", null, 404);
    }
    if ($a['STATUS'] !== 'N') {
        $what = EPP_PAM_STATUS[$a['STATUS']] ?? $a['STATUS'];
        apiResponse(false, "This amendment is {$what} and can't be changed.", null, 409);
    }
    if ($a['PO_STATUS'] !== 'O') {
        apiResponse(false, "Purchase order {$a['PURC_ORDER']} is no longer open; this amendment can't be changed.", null, 409);
    }
    return $a;
}

function eppPamLock(string $amdNo): void
{
    $b = [':p_amd' => $amdNo];
    eppTaskExec("UPDATE BCS_PO_AMND SET AMD_NO = AMD_NO WHERE AMD_NO = :p_amd", $b);
}

/** Another amendment of the order still in progress (New / pending), or ''. */
function eppPamOpenOther(string $poNo, string $amdNo = ''): string
{
    return trim((string)(multiRec(
        "SELECT MAX(AMD_NO) AS A FROM BCS_PO_AMND WHERE PURC_ORDER = :p_po AND NVL(TRIM(STATUS), 'N') IN ('N', 'T') AND AMD_NO <> NVL(:p_amd, '-')",
        [':p_po' => $poNo, ':p_amd' => $amdNo === '' ? null : $amdNo]
    )[0]['A'] ?? ''));
}

/** Tax environments for amendment lines (set up for 'P-AMD'), plus $keep: [{value, label}]. */
function eppPamTaxEnvs(string $keep = ''): array
{
    $list = eppPoOptions(
        "SELECT DISTINCT E.TAX_ENV AS V, E.TAX_ENV || ' - ' || E.DESCR AS D
           FROM BCS_TAX_ENVIRONMENTS E
           JOIN BCS_TAX_ENV_STATE S ON S.TAX_ENV = E.TAX_ENV
           JOIN BCS_TAX_ENV_SEQ Q ON Q.TAX_ENV = S.TAX_ENV
          WHERE E.STATUS = 'A' AND Q.REF_SER = 'P-AMD'
          ORDER BY 1"
    );
    if ($keep !== '' && !in_array($keep, array_column($list, 'value'), true)) {
        $list[] = ['value' => $keep, 'label' => $keep];
    }
    return $list;
}

/** The order's lines (what can be amended): [{lineId, itemCode, descr, unit, quantity, rate, taxEnv, taxAmt, total, dlvQty, taxChap, taxClass}]. */
function eppPamOrderLines(string $poNo): array
{
    return array_map(fn($r) => [
        'lineId'   => (string)$r['ID'],
        'itemCode' => trim((string)$r['ITEM_CODE']),
        'descr'    => trim((string)$r['DESCR']),
        'unit'     => trim((string)$r['UNIT']),
        'quantity' => eppPoNumText($r['QUANTITY']),
        'rate'     => eppPoNumText($r['RATE']),
        'taxEnv'   => trim((string)$r['TAX_ENV']),
        'taxAmt'   => eppPoNumText($r['TAX_AMT']),
        'total'    => eppPoNumText($r['TOT_AMT']),
        'dlvQty'   => eppPoNumText($r['DLV_QTY']),
        'taxChap'  => trim((string)$r['TAX_CHAP']),
        'taxClass' => trim((string)$r['TAX_CLASS']),
    ], multiRec(
        "SELECT D.ID, D.ITEM_CODE, B.DESCR, D.UNIT, TO_CHAR(D.QUANTITY) AS QUANTITY, TO_CHAR(D.RATE) AS RATE, D.TAX_ENV,
                TO_CHAR(NVL(D.TAX_AMT, 0)) AS TAX_AMT, TO_CHAR(NVL(D.TOT_AMT, 0)) AS TOT_AMT, TO_CHAR(NVL(D.DLV_QTY, 0)) AS DLV_QTY,
                D.TAX_CHAP, D.TAX_CLASS
           FROM BCS_PO_DETAILS D JOIN BCS_ITEM B ON B.ITEM_CODE = D.ITEM_CODE
          WHERE D.PURC_ORDER = :p_po
          ORDER BY D.ID",
        [':p_po' => $poNo]
    ) ?: []);
}

/** The amendment's lines, with the order line's current (or, once authorized, earlier) values: [...]. */
function eppPamLines(array $a): array
{
    $po = array_column(eppPamOrderLines(trim((string)$a['PURC_ORDER'])), null, 'itemCode');
    $done = $a['STATUS'] === 'C';
    return array_map(function ($r) use ($po, $done) {
        $item = trim((string)$r['ITEM_CODE']);
        $cur = $po[$item] ?? [];
        return [
            'id'       => (string)$r['ID'],
            'itemCode' => $item,
            'descr'    => $cur['descr'] ?? trim((string)$r['DESCR']),
            'unit'     => $cur['unit'] ?? '',
            'quantity' => eppPoNumText($r['QUANTITY']),
            'rate'     => eppPoNumText($r['RATE']),
            'amount'   => (string)round((float)$r['QUANTITY'] * (float)$r['RATE'], 2),
            'taxAmt'   => eppPoNumText($r['TAX_AMT']),
            'total'    => eppPoNumText($r['TOT_AMT']),
            'taxEnv'   => trim((string)$r['TAX_ENV']),
            // What the order had: before authorizing, the order line now; after, the values kept on the amendment.
            'oldQty'   => $done ? eppPoNumText($r['QUANTITY_OLD']) : ($cur['quantity'] ?? ''),
            'oldRate'  => $done ? eppPoNumText($r['RATE_OLD']) : ($cur['rate'] ?? ''),
            'oldEnv'   => $done ? trim((string)$r['TAX_ENV_OLD']) : ($cur['taxEnv'] ?? ''),
            'dlvQty'   => $cur['dlvQty'] ?? '',
        ];
    }, multiRec(
        "SELECT D.ID, D.ITEM_CODE, I.DESCR, TO_CHAR(D.QUANTITY) AS QUANTITY, TO_CHAR(D.RATE) AS RATE, D.TAX_ENV,
                TO_CHAR(NVL(D.TAX_AMT, 0)) AS TAX_AMT, TO_CHAR(NVL(D.TOT_AMT, 0)) AS TOT_AMT,
                TO_CHAR(D.QUANTITY_OLD) AS QUANTITY_OLD, TO_CHAR(D.RATE_OLD) AS RATE_OLD, D.TAX_ENV_OLD
           FROM BCS_PO_AMND_DETAILS D LEFT JOIN BCS_ITEM I ON I.ITEM_CODE = D.ITEM_CODE
          WHERE D.AMD_NO = :p_amd
          ORDER BY D.ID",
        [':p_amd' => trim((string)$a['AMD_NO'])]
    ) ?: []);
}

/** The whole amendment for the page: {amendment, lines}. */
function eppPamLoad(string $amdNo): ?array
{
    $a = eppPamRow($amdNo);
    if (!$a) {
        return null;
    }
    $lines = eppPamLines($a);
    $sum = fn($k) => (string)round(array_sum(array_map(fn($l) => (float)$l[$k], $lines)), 2);
    return [
        'amendment' => [
            'amdNo'      => trim((string)$a['AMD_NO']),
            'amdDate'    => (string)$a['AMD_ISO'],
            'poNo'       => trim((string)$a['PURC_ORDER']),
            'ordDate'    => (string)$a['ORD_ISO'],
            'site'       => trim((string)$a['SITE_CODE_ORD']),
            'suppCode'   => trim((string)$a['SUPP_CODE']),
            'suppName'   => trim((string)$a['SUPP_NAME']),
            'currency'   => trim((string)$a['CURR_CODE']),
            'remarks'    => trim((string)$a['REMARKS']),
            'status'     => $a['STATUS'],
            'statusText' => EPP_PAM_STATUS[$a['STATUS']] ?? $a['STATUS'],
            'poOpen'     => $a['PO_STATUS'] === 'O',
            'amount'     => $sum('amount'),
            'taxAmt'     => $sum('taxAmt'),
            'total'      => $sum('total'),
        ],
        'lines' => $lines,
    ];
}

/** Before deciding a "po_amnd" task: pending, at the login site, its order still open. Stops otherwise. */
function eppPamCheckDecide(string $amdNo, string $decision): void
{
    $a = eppPamRow($amdNo);
    if (!$a) {
        apiResponse(false, "This amendment no longer exists.", null, 404);
    }
    if ($a['STATUS'] !== 'T') {
        $what = EPP_PAM_STATUS[$a['STATUS']] ?? $a['STATUS'];
        apiResponse(false, "This amendment is {$what}, not pending authorization.", null, 409);
    }
    $site = trim((string)$a['SITE_CODE_ORD']);
    if ($site !== eppTaskSite()) {
        apiResponse(false, "This amendment belongs to {$site}. Please choose that company to authorize it.", null, 400);
    }
    if ($decision === 'C' && $a['PO_STATUS'] !== 'O') {
        apiResponse(false, "Purchase order {$a['PURC_ORDER']} is no longer open; this amendment can only be rejected.", null, 409);
    }
}

/**
 * The "po_amnd" task was decided. Reject: back to New. Authorize: the order's lines get the new quantity /
 * rate / tax environment (tax worked out again, 'P-ORD', on the amendment date; the earlier values kept on
 * the amendment); a line received in full is closed; the order gets the amendment number / date and its
 * totals again. Runs inside the caller's transaction.
 */
function eppPamDecided(string $amdNo, string $decision, string $empCode): void
{
    $a = eppPamRow($amdNo);
    if (!$a) {
        return;
    }
    $b = [':p_amd' => $amdNo];
    if ($decision !== 'C') {
        eppTaskExec("UPDATE BCS_PO_AMND SET STATUS = 'N' WHERE AMD_NO = :p_amd", $b);
        return;
    }
    $poNo = trim((string)$a['PURC_ORDER']);
    eppPoLock($poNo);
    eppTaskExec("UPDATE BCS_PO_AMND SET STATUS = 'C', CONFIRMED = 'Y', CONF_DATE = SYSDATE WHERE AMD_NO = :p_amd", $b);
    eppTaskExec("UPDATE BCS_PO_AMND_DETAILS SET STATUS = 'C' WHERE AMD_NO = :p_amd", $b);

    $poLines = array_column(eppPamOrderLines($poNo), null, 'itemCode');
    $num = fn($x) => eppItemNumSql($x);
    $taxPo = ['PURC_ORDER' => $poNo, 'ORD_ISO' => (string)$a['AMD_ISO']];
    foreach (multiRec(
        "SELECT ID, ITEM_CODE, TO_CHAR(QUANTITY) AS QTY, TO_CHAR(RATE) AS RATE, TAX_ENV FROM BCS_PO_AMND_DETAILS WHERE AMD_NO = :p_amd ORDER BY ID",
        [':p_amd' => $amdNo]
    ) ?: [] as $d) {
        $item = trim((string)$d['ITEM_CODE']);
        $pod = $poLines[$item] ?? null;
        if (!$pod) {
            continue; // the line is no longer on the order
        }
        $qty = eppPoNumText($d['QTY']);
        $rate = eppPoNumText($d['RATE']);
        $env = trim((string)$d['TAX_ENV']);
        $kb = [':p_env' => $pod['taxEnv'] === '' ? null : $pod['taxEnv'], ':p_qty' => $pod['quantity'], ':p_rate' => $pod['rate'], ':p_id' => (string)$d['ID']];
        eppTaskExec(
            "UPDATE BCS_PO_AMND_DETAILS SET TAX_ENV_OLD = :p_env, QUANTITY_OLD = {$num(':p_qty')}, RATE_OLD = {$num(':p_rate')} WHERE ID = TO_NUMBER(:p_id)",
            $kb
        );
        $tb = [':p_po' => $poNo, ':p_item' => $item];
        eppTaskExec("DELETE FROM BCS_TAX_TRAN WHERE TRAN_ID = :p_po AND ITEM_CODE = :p_item", $tb);
        $tax = eppPoTax($taxPo, $item, $pod['taxChap'], $pod['taxClass'], $env, $qty, $rate, $pod['lineId'], $empCode);
        if (!$tax) {
            throw new RuntimeException("get_tax failed for {$poNo} / {$item} with tax environment {$env}");
        }
        $ub = [
            ':p_env' => $env === '' ? null : $env, ':p_qty' => $qty, ':p_rate' => $rate, ':p_tax' => $tax['tax'],
            ':p_tot' => (string)round((float)$qty * (float)$rate + (float)$tax['tax'], 2),
            ':p_st' => (float)$pod['dlvQty'] >= (float)$qty ? 'C' : 'O', ':p_id' => $pod['lineId'],
        ];
        eppTaskExec(
            "UPDATE BCS_PO_DETAILS
                SET TAX_ENV = :p_env, QUANTITY = {$num(':p_qty')}, RATE = {$num(':p_rate')}, RATE_STDUOM = {$num(':p_rate')},
                    STD_RATE = {$num(':p_rate')}, TAX_AMT = {$num(':p_tax')}, TOT_AMT = {$num(':p_tot')}, STATUS = :p_st, STATUS_DATE = SYSDATE
              WHERE ID = TO_NUMBER(:p_id)",
            $ub
        );
    }
    $ob = [':p_amd' => $amdNo, ':p_date' => (string)$a['AMD_ISO'], ':p_po' => $poNo];
    eppTaskExec("UPDATE BCS_PURCHASE_ORDER SET AMD_NO = :p_amd, AMD_DATE = TO_DATE(:p_date, 'YYYY-MM-DD') WHERE PURC_ORDER = :p_po", $ob);
    eppPoUpdateTotals($poNo);
}
