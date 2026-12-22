<?php
/*
 * Sales > Transaction > SO Close (old close_sales_order.php + sales_order_sv.php?closeSo). No task.
 *
 * Lists the company's authorized open sale orders (STATUS O, CONFIRMED Y) dated up to the order date (by default the
 * last day of the month before today, as the old page), optionally of one customer, each with its chain as the old page
 * showed it: its despatches, its purchase order (BCS_SO_PO_SO) with that order's GRNs, and the sale order made from the
 * purchase order with its despatches. An order can be closed only when none of those despatches / GRNs is still new or
 * sent for authorization (N / T).
 *
 * Closing (as the old page), per order: its open lines X and the order C (STATUS_DATE today); its purchase order's
 * open lines X and the purchase order C; the next sale order's open lines X and the order C.
 *
 * Not carried over (old bugs): the list ran 4-6 queries per order (now a few for the whole list); closing trusted the
 * ticked numbers (now each is checked again: still open, of this company, and closable); an order already closed or
 * cancelled further down the chain was set to C again (now left as it is).
 */

require_once __DIR__ . "/soCommon.php";

const EPP_CSO_PROC = 'close_sales_order.php';
const EPP_CSO_SCREEN = 'SO Close';
const EPP_CSO_BLOCK = ['N', 'T']; // despatch / GRN states that keep an order open (old page)
const EPP_CSO_DONE = ['Y', 'A', 'O', 'C']; // shown green; N / T red (old page)

function eppCsoAccess(string $empCode, bool $needEdit = false): string
{
    return eppItemAccess($empCode, EPP_CSO_PROC, EPP_CSO_SCREEN, null, $needEdit);
}

/** The old page's order date: the last day of the month before the page's date (today, kept within the year). */
function eppCsoDefaultDate(): string
{
    $d = new DateTime(eppSoDefaultDate());
    $d->modify('last day of previous month');
    return $d->format('Y-m-d');
}

/** The open orders' filter (site, up to the date, the customer when given) as SQL on S, with its binds. */
function eppCsoWhere(string $site, string $dateIso, string $cust): array
{
    return [
        "S.STATUS = 'O' AND S.CONFIRMED = 'Y' AND S.SITE_CODE = :p_site AND S.ORDER_DATE < TO_DATE(:p_date, 'YYYY-MM-DD') + 1
         AND (:p_cust IS NULL OR S.CUST_CODE = :p_cust)",
        [':p_site' => $site, ':p_date' => $dateIso, ':p_cust' => $cust === '' ? null : $cust],
    ];
}

/** The customers with open orders up to the date (the old page's picker): [{value, label}]. */
function eppCsoCustomers(string $site, string $dateIso): array
{
    [$w, $b] = eppCsoWhere($site, $dateIso, '');
    return eppPoOptions(
        "SELECT DISTINCT S.CUST_CODE AS V, S.CUST_CODE || ' - ' || C.CUST_NAME || ' (' || C.CITY || ')' AS D
           FROM BCS_SALES_ORDER S JOIN BCS_CUSTOMER C ON C.CUST_CODE = S.CUST_CODE
          WHERE {$w}
          ORDER BY 2",
        $b
    );
}

/** A document for the page: {no, status, done}. */
function eppCsoDoc(string $no, string $status): array
{
    return ['no' => $no, 'status' => $status, 'done' => in_array($status, EPP_CSO_DONE, true)];
}

/**
 * The open orders with their chains: [{saleOrder, date, custCode, custName, city, despatches, po, grns, nextSo,
 * nextDespatches, canClose, poNo, nextSoNo}] (documents as {no, status, done}).
 */
function eppCsoRows(string $site, string $dateIso, string $cust = ''): array
{
    [$w, $b] = eppCsoWhere($site, $dateIso, $cust);
    $orders = multiRec(
        "SELECT S.SALE_ORDER, TO_CHAR(S.ORDER_DATE, 'YYYY-MM-DD') AS DT, S.CUST_CODE, C.CUST_NAME, C.CITY
           FROM BCS_SALES_ORDER S JOIN BCS_CUSTOMER C ON C.CUST_CODE = S.CUST_CODE
          WHERE {$w}
          ORDER BY S.ORDER_DATE, S.SALE_ORDER",
        $b
    ) ?: [];
    if (!$orders) {
        return [];
    }
    $soSub = "SELECT S.SALE_ORDER FROM BCS_SALES_ORDER S WHERE {$w}";
    $poSub = "SELECT P.PURC_ORDER FROM BCS_PURCHASE_ORDER P WHERE P.SALE_ORDER IN ({$soSub})";

    $desp = [];
    foreach (multiRec(
        "SELECT D.SORD_NO, D.DESP_ID, NVL(TRIM(D.CONFIRMED), 'N') AS ST FROM BCS_SO_DESPATCH D
          WHERE D.SORD_NO IN ({$soSub}) OR D.SORD_NO IN (SELECT N.SALE_ORDER FROM BCS_SALES_ORDER N WHERE N.PURC_ORDER IN ({$poSub}))
          ORDER BY D.DESP_ID",
        $b
    ) ?: [] as $r) {
        $desp[eppSoT($r['SORD_NO'])][] = eppCsoDoc(eppSoT($r['DESP_ID']), eppSoT($r['ST']));
    }
    $po = [];
    foreach (multiRec(
        "SELECT P.SALE_ORDER, MIN(P.PURC_ORDER) AS PO FROM BCS_PURCHASE_ORDER P WHERE P.SALE_ORDER IN ({$soSub}) GROUP BY P.SALE_ORDER",
        $b
    ) ?: [] as $r) {
        $po[eppSoT($r['SALE_ORDER'])] = eppSoT($r['PO']);
    }
    $poSt = [];
    $grn = [];
    $next = [];
    if ($po) {
        foreach (multiRec("SELECT P.PURC_ORDER, NVL(TRIM(P.STATUS), 'N') AS ST FROM BCS_PURCHASE_ORDER P WHERE P.PURC_ORDER IN ({$poSub})", $b) ?: [] as $r) {
            $poSt[eppSoT($r['PURC_ORDER'])] = eppSoT($r['ST']);
        }
        foreach (multiRec(
            "SELECT G.PURC_ORDER, G.TRAN_ID, NVL(TRIM(G.STATUS), 'N') AS ST FROM BCS_PO_RECEIPT G WHERE G.PURC_ORDER IN ({$poSub}) ORDER BY G.TRAN_ID",
            $b
        ) ?: [] as $r) {
            $grn[eppSoT($r['PURC_ORDER'])][] = eppCsoDoc(eppSoT($r['TRAN_ID']), eppSoT($r['ST']));
        }
        foreach (multiRec(
            "SELECT N.PURC_ORDER, MIN(N.SALE_ORDER) AS SO, MIN(NVL(TRIM(N.STATUS), 'N')) KEEP (DENSE_RANK FIRST ORDER BY N.SALE_ORDER) AS ST
               FROM BCS_SALES_ORDER N WHERE N.PURC_ORDER IN ({$poSub}) GROUP BY N.PURC_ORDER",
            $b
        ) ?: [] as $r) {
            $next[eppSoT($r['PURC_ORDER'])] = eppCsoDoc(eppSoT($r['SO']), eppSoT($r['ST']));
        }
    }

    $blocked = fn(array $docs) => (bool)array_filter($docs, fn($d) => in_array($d['status'], EPP_CSO_BLOCK, true));
    return array_map(function ($o) use ($desp, $po, $poSt, $grn, $next, $blocked) {
        $so = eppSoT($o['SALE_ORDER']);
        $poNo = $po[$so] ?? '';
        $nx = $poNo !== '' ? ($next[$poNo] ?? null) : null;
        $d = $desp[$so] ?? [];
        $g = $poNo !== '' ? ($grn[$poNo] ?? []) : [];
        $nd = $nx ? ($desp[$nx['no']] ?? []) : [];
        return [
            'saleOrder' => $so, 'date' => (string)$o['DT'], 'custCode' => eppSoT($o['CUST_CODE']), 'custName' => eppSoT($o['CUST_NAME']),
            'city' => eppSoT($o['CITY']), 'despatches' => $d,
            'po' => $poNo !== '' ? eppCsoDoc($poNo, $poSt[$poNo] ?? '') : null, 'grns' => $g,
            'nextSo' => $nx, 'nextDespatches' => $nd,
            'canClose' => !$blocked($d) && !$blocked($g) && !$blocked($nd),
            'poNo' => $poNo, 'nextSoNo' => $nx['no'] ?? '',
        ];
    }, $orders);
}

/** Closes the ticked orders (one transaction); each must still be listed for the date and closable. Returns the count. */
function eppCsoClose(string $site, string $dateIso, array $orders): int
{
    $want = array_values(array_unique(array_filter(array_map(fn($s) => mb_strtoupper(trim((string)$s)), $orders))));
    if (!$want) {
        apiResponse(false, "Please tick the sale orders to close.", null, 400);
    }
    $rows = [];
    foreach (eppCsoRows($site, $dateIso) as $r) {
        $rows[$r['saleOrder']] = $r;
    }
    foreach ($want as $so) {
        if (!isset($rows[$so])) {
            apiResponse(false, "Sale order {$so} is no longer open for this company and date. Please get the data again.", null, 409);
        }
        if (!$rows[$so]['canClose']) {
            apiResponse(false, "Sale order {$so} has a despatch or GRN still pending; it can't be closed.", null, 409);
        }
    }
    foreach ($want as $so) {
        $r = $rows[$so];
        $b = [':p_so' => $so];
        eppTaskExec("UPDATE BCS_SO_DETAILS SET STATUS = 'X', STATUS_DATE = SYSDATE WHERE STATUS = 'O' AND SALE_ORDER = :p_so", $b);
        $b = [':p_so' => $so];
        eppTaskExec("UPDATE BCS_SALES_ORDER SET STATUS = 'C', STATUS_DATE = SYSDATE WHERE SALE_ORDER = :p_so AND STATUS = 'O'", $b);
        if ($r['poNo'] !== '') {
            $b = [':p_po' => $r['poNo']];
            eppTaskExec("UPDATE BCS_PO_DETAILS SET STATUS = 'X' WHERE STATUS = 'O' AND PURC_ORDER = :p_po", $b);
            $b = [':p_po' => $r['poNo']];
            eppTaskExec("UPDATE BCS_PURCHASE_ORDER SET STATUS = 'C' WHERE PURC_ORDER = :p_po AND NVL(STATUS, 'N') NOT IN ('C', 'X')", $b);
        }
        if ($r['nextSoNo'] !== '') {
            $b = [':p_so' => $r['nextSoNo']];
            eppTaskExec("UPDATE BCS_SO_DETAILS SET STATUS = 'X', STATUS_DATE = SYSDATE WHERE STATUS = 'O' AND SALE_ORDER = :p_so", $b);
            $b = [':p_so' => $r['nextSoNo']];
            eppTaskExec("UPDATE BCS_SALES_ORDER SET STATUS = 'C', STATUS_DATE = SYSDATE WHERE SALE_ORDER = :p_so AND NVL(STATUS, 'N') NOT IN ('C', 'X')", $b);
        }
    }
    return count($want);
}
