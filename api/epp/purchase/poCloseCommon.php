<?php
/*
 * EPP > Purchase > Transaction > Close PO (old close_purc_order.php; closed by purchase_order_sv.php closeOrder).
 *
 * Lists the authorized, open orders (STATUS 'O', CONFIRMED 'Y') delivered to the chosen site, raised by the
 * logged-in employee, dated on or before the date given; the ticked ones are closed (order and its lines
 * STATUS 'C'). The magnifier shows an order's lines with what was received and the tolerance quantity
 * (BCS_SITE_ITEMS.QTY_VAR_PERC over the ordered quantity).
 *
 * Not carried over from the old page:
 * - the order / delivery amounts add up all the order's lines (the old page showed only the first line's);
 * - an order with an amendment in progress (New / pending) can't be closed until that is finished;
 * - closing checks each order again (still open, this site, yours) inside one transaction.
 */

require_once __DIR__ . "/poCommon.php";

const EPP_PCL_PROC = 'close_purc_order.php';

function eppPclAccess(string $empCode): string
{
    return eppItemAccess($empCode, EPP_PCL_PROC, 'Close PO', null, true);
}

/* The open orders shared by the list and the close check. */
const EPP_PCL_OPEN = "P.STATUS = 'O' AND P.CONFIRMED = 'Y' AND P.SITE_CODE_DLV = :p_site AND TRIM(P.EMP_CODE) = :p_emp";

/** Open orders dated up to $upTo: [{poNo, date, suppCode, suppName, currency, ordAmt, dlvAmt, lines, amdNo}]. */
function eppPclOrders(string $site, string $empCode, string $upTo): array
{
    return array_map(fn($r) => [
        'poNo'     => trim((string)$r['PURC_ORDER']),
        'date'     => (string)$r['DT'],
        'suppCode' => trim((string)$r['SUPP_CODE']),
        'suppName' => trim((string)$r['SUPP_NAME']),
        'currency' => trim((string)$r['CURR_CODE']),
        'ordAmt'   => eppPoNumText($r['ORD_AMT']),
        'dlvAmt'   => eppPoNumText($r['DLV_AMT']),
        'lines'    => (int)$r['N'],
        'amdNo'    => trim((string)$r['AMD_NO']),
    ], multiRec(
        "SELECT P.PURC_ORDER, TO_CHAR(P.ORD_DATE, 'YYYY-MM-DD') AS DT, P.SUPP_CODE, S.SUPP_NAME, P.CURR_CODE,
                TO_CHAR(NVL(D.ORD_AMT, 0)) AS ORD_AMT, TO_CHAR(NVL(D.DLV_AMT, 0)) AS DLV_AMT, NVL(D.N, 0) AS N,
                (SELECT MIN(A.AMD_NO) FROM BCS_PO_AMND A WHERE A.PURC_ORDER = P.PURC_ORDER AND A.STATUS IN ('N', 'T')) AS AMD_NO
           FROM BCS_PURCHASE_ORDER P
           JOIN BCS_SUPPLIER S ON S.SUPP_CODE = P.SUPP_CODE
           LEFT JOIN (SELECT PURC_ORDER, ROUND(SUM(QUANTITY * RATE), 2) AS ORD_AMT,
                             ROUND(SUM(NVL(DLV_QTY, 0) * RATE), 2) AS DLV_AMT, COUNT(*) AS N
                        FROM BCS_PO_DETAILS GROUP BY PURC_ORDER) D ON D.PURC_ORDER = P.PURC_ORDER
          WHERE " . EPP_PCL_OPEN . " AND TRUNC(P.ORD_DATE) <= TO_DATE(:p_upto, 'YYYY-MM-DD')
          ORDER BY P.PURC_ORDER, P.ORD_DATE",
        [':p_site' => $site, ':p_emp' => $empCode, ':p_upto' => $upTo]
    ) ?: []);
}

/** An order's lines: [{itemCode, descr, quantity, dlvQty, tolerance, unit, rate, taxAmt, total}]. */
function eppPclLines(string $poNo, string $site): array
{
    return array_map(fn($r) => [
        'itemCode'  => trim((string)$r['ITEM_CODE']),
        'descr'     => trim((string)$r['DESCR']),
        'quantity'  => eppPoNumText($r['QUANTITY']),
        'dlvQty'    => eppPoNumText($r['DLV_QTY']),
        'tolerance' => (float)$r['PERC'] != 0.0 ? (string)round((float)$r['QUANTITY'] * (1 + (float)$r['PERC'] / 100), 3) : '',
        'unit'      => trim((string)$r['UNIT']),
        'rate'      => eppPoNumText($r['RATE']),
        'taxAmt'    => eppPoNumText($r['TAX_AMT']),
        'total'     => eppPoNumText($r['TOT_AMT']),
    ], multiRec(
        "SELECT D.ITEM_CODE, B.DESCR, TO_CHAR(D.QUANTITY) AS QUANTITY, TO_CHAR(NVL(D.DLV_QTY, 0)) AS DLV_QTY, D.UNIT,
                TO_CHAR(D.RATE) AS RATE, TO_CHAR(NVL(D.TAX_AMT, 0)) AS TAX_AMT, TO_CHAR(NVL(D.TOT_AMT, 0)) AS TOT_AMT,
                TO_CHAR(NVL((SELECT MAX(I.QTY_VAR_PERC) FROM BCS_SITE_ITEMS I WHERE I.ITEM_CODE = D.ITEM_CODE AND I.SITE_CODE = :p_site), 0)) AS PERC
           FROM BCS_PO_DETAILS D JOIN BCS_ITEM B ON B.ITEM_CODE = D.ITEM_CODE
          WHERE D.PURC_ORDER = :p_po
          ORDER BY D.ID",
        [':p_po' => $poNo, ':p_site' => $site]
    ) ?: []);
}
