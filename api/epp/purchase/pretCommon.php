<?php
/*
 * EPP > Purchase > Transaction > Purchase Return (old po_return.php; saved by po_return_sv.php saveData /
 * saveDetails / delItemDet / sendAuth / auth).
 *
 *   BCS_PO_RECEIPT (TRAN_SER 'P-RET')  the return: TRAN_ID (utility_proc.get_tranId(site, year, 'GN')), TRAN_DATE,
 *                                      PURC_ORDER, TRAN_ID_REF (the GRN returned against: authorized, with its purchase
 *                                      voucher made, INVOICE_NO), SUPP_CODE / DC_NO / DC_DATE (the GRN's), REMARKS,
 *                                      AMOUNT / TAX / NET_AMT, STATUS N new / T pending / O authorized.
 *                                      RECIEPT_TYPE 'Q': a QC-failed return made by the QC order (shown read-only here).
 *   BCS_PO_RECEIPT_DETAILS             the lots returned: the GRN lot's rate / tax / batch / dates, the quantity
 *                                      returned; TAX_AMT by utility_proc.get_tax('P-RET').
 *
 * Authorizing (task "po_return"), as the old page:
 * - a return against a GRN whose voucher is made: each lot moves from the approved to the rejected location
 *   (store_bin_proc.trf_item_stock), the order line's DLV_QTY goes down, a debit note (BCS_DRCR_PAY 'DRNPAY' +
 *   details, number 'DP') is made against the GRN's purchase voucher, and the return is posted to the GL (P-RET);
 * - a QC-failed return: a debit note against the return itself, and the GL posting.
 *
 * Not carried over from the old page:
 * - the order / GRN can't change once items are added (the old page asked "reinsert items?" but kept them);
 * - the date must be in the chosen year and not before the GRN date; the return quantity can't go over what is
 *   left of the lot (received - returned) or the stock at the approved location, checked on the server too;
 * - deleting an item removes only that lot's tax rows (the old page removed the whole item's);
 * - the order line's DLV_QTY goes down on one line of the item (the old page reduced every line of the item);
 * - rejecting keeps the lots' tax rows; a QC-failed return can't be rejected (its Reject button was hidden).
 */

require_once __DIR__ . "/poCommon.php";

const EPP_PRT_PROC = 'po_return.php';
const EPP_PRT_TASK = 'po_return';
const EPP_PRT_STATUS = [
    'N' => 'New',
    'T' => 'Pending Authorization',
    'O' => 'Authorized',
    'C' => 'Authorized',
];

function eppPrtAccess(string $empCode, bool $needEdit = false): string
{
    return eppItemAccess($empCode, EPP_PRT_PROC, 'Purchase Return', EPP_PRT_TASK, $needEdit);
}

/* ---------------------------------------------------------------- pickers */

/** Orders with a GRN whose voucher is made: [{value, label}]. $keep: the return's own. */
function eppPrtOrders(string $site, string $keep = ''): array
{
    return eppPoOptions(
        "SELECT DISTINCT A.PURC_ORDER AS V, A.PURC_ORDER || ' - ' || A.SUPP_CODE || ' - ' || B.SUPP_NAME AS D
           FROM BCS_PO_RECEIPT A JOIN BCS_SUPPLIER B ON B.SUPP_CODE = A.SUPP_CODE
          WHERE A.SITE_CODE = :p_site AND ((A.TRAN_SER = 'P-RCP' AND A.INVOICE_NO IS NOT NULL) OR A.PURC_ORDER = :p_keep)
          ORDER BY 1 DESC",
        [':p_site' => $site, ':p_keep' => $keep === '' ? null : $keep]
    );
}

/** The order's authorized GRNs with a voucher: [{value, label, date}]. */
function eppPrtGrns(string $poNo, string $site): array
{
    return array_map(fn($r) => [
        'value' => trim((string)$r['TRAN_ID']),
        'label' => trim((string)$r['TRAN_ID']) . ' (' . date('d-M-Y', strtotime((string)$r['DT'])) . ')',
        'date'  => (string)$r['DT'],
    ], multiRec(
        "SELECT TRAN_ID, TO_CHAR(TRAN_DATE, 'YYYY-MM-DD') AS DT FROM BCS_PO_RECEIPT
          WHERE PURC_ORDER = :p_po AND SITE_CODE = :p_site AND STATUS = 'C' AND TRAN_SER = 'P-RCP' AND INVOICE_NO IS NOT NULL
          ORDER BY TRAN_ID DESC",
        [':p_po' => $poNo, ':p_site' => $site]
    ) ?: []);
}

/** The site's returns of the year for the picker: [{value, label}]. */
function eppPrtList(string $site): array
{
    [, $fr, $to] = eppPoYear();
    if ($fr === '' || $to === '') {
        return [];
    }
    return eppPoOptions(
        "SELECT P.TRAN_ID AS V, P.TRAN_ID || ' - ' || P.PURC_ORDER || ', ' || S.SUPP_CODE || ' - ' || S.SUPP_NAME AS D
           FROM BCS_PO_RECEIPT P JOIN BCS_SUPPLIER S ON S.SUPP_CODE = P.SUPP_CODE
          WHERE P.TRAN_SER = 'P-RET' AND P.SITE_CODE = :p_site
            AND P.TRAN_DATE BETWEEN TO_DATE(:p_fr, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD')
          ORDER BY P.TRAN_ID DESC",
        [':p_site' => $site, ':p_fr' => $fr, ':p_to' => $to]
    );
}

/** The site's returns of a month: [{tranId, date, poNo, grnNo, supplier, remarks, amount, taxAmt, total, qc, status, statusText}]. */
function eppPrtMonth(string $site, string $month): array
{
    return array_map(fn($r) => [
        'tranId'     => trim((string)$r['TRAN_ID']),
        'date'       => (string)$r['DT'],
        'poNo'       => trim((string)$r['PURC_ORDER']),
        'grnNo'      => trim((string)$r['TRAN_ID_REF']),
        'supplier'   => trim((string)$r['SUPP_NAME']),
        'remarks'    => trim((string)$r['REMARKS']),
        'amount'     => eppPoNumText($r['AMOUNT']),
        'taxAmt'     => eppPoNumText($r['TAX']),
        'total'      => eppPoNumText($r['NET_AMT']),
        'qc'         => trim((string)$r['RECIEPT_TYPE']) === 'Q',
        'status'     => trim((string)$r['STATUS']),
        'statusText' => EPP_PRT_STATUS[trim((string)$r['STATUS'])] ?? trim((string)$r['STATUS']),
    ], multiRec(
        "SELECT P.TRAN_ID, TO_CHAR(P.TRAN_DATE, 'YYYY-MM-DD') AS DT, P.PURC_ORDER, P.TRAN_ID_REF, S.SUPP_NAME, P.REMARKS,
                TO_CHAR(NVL(P.AMOUNT, 0)) AS AMOUNT, TO_CHAR(NVL(P.TAX, 0)) AS TAX, TO_CHAR(NVL(P.NET_AMT, 0)) AS NET_AMT,
                P.RECIEPT_TYPE, P.STATUS
           FROM BCS_PO_RECEIPT P LEFT JOIN BCS_SUPPLIER S ON S.SUPP_CODE = P.SUPP_CODE
          WHERE P.TRAN_SER = 'P-RET' AND P.SITE_CODE = :p_site AND TO_CHAR(P.TRAN_DATE, 'YYYY-MM') = :p_mon
          ORDER BY P.TRAN_DATE DESC, P.TRAN_ID DESC",
        [':p_site' => $site, ':p_mon' => $month]
    ) ?: []);
}

/* ---------------------------------------------------------------- the return */

function eppPrtRow(string $tranId): ?array
{
    return multiRec(
        "SELECT R.ID, R.TRAN_ID, TO_CHAR(R.TRAN_DATE, 'YYYY-MM-DD') AS TRAN_ISO, R.PURC_ORDER, R.TRAN_ID_REF, R.SUPP_CODE, S.SUPP_NAME,
                R.SITE_CODE, R.REMARKS, R.STATUS, R.CONFIRMED, R.RECIEPT_TYPE,
                TO_CHAR(NVL(R.AMOUNT, 0)) AS AMOUNT, TO_CHAR(NVL(R.TAX, 0)) AS TAX, TO_CHAR(NVL(R.NET_AMT, 0)) AS NET_AMT,
                TO_CHAR(G.TRAN_DATE, 'YYYY-MM-DD') AS GRN_ISO, G.INVOICE_NO, G.VOUCH_CREATED
           FROM BCS_PO_RECEIPT R
           LEFT JOIN BCS_SUPPLIER S ON S.SUPP_CODE = R.SUPP_CODE
           LEFT JOIN BCS_PO_RECEIPT G ON G.TRAN_ID = R.TRAN_ID_REF
          WHERE R.TRAN_ID = :p_id AND R.TRAN_SER = 'P-RET'",
        [':p_id' => $tranId]
    )[0] ?? null;
}

/** The return, New, not QC-failed, of this site (else stops). */
function eppPrtEditable(string $tranId, string $site): array
{
    $r = $tranId === '' ? null : eppPrtRow($tranId);
    if (!$r || trim((string)$r['SITE_CODE']) !== $site) {
        apiResponse(false, "Return {$tranId} wasn't found for the chosen company.", null, 404);
    }
    if (trim((string)$r['RECIEPT_TYPE']) === 'Q') {
        apiResponse(false, "A QC-failed return can't be changed here.", null, 409);
    }
    if ($r['STATUS'] !== 'N') {
        $what = EPP_PRT_STATUS[$r['STATUS']] ?? $r['STATUS'];
        apiResponse(false, "This return is {$what}; it can't be changed.", null, 409);
    }
    return $r;
}

function eppPrtLock(string $tranId): void
{
    $b = [':p_id' => $tranId];
    eppTaskExec("UPDATE BCS_PO_RECEIPT SET TRAN_ID = TRAN_ID WHERE TRAN_ID = :p_id", $b);
}

function eppPrtUpdateTotals(string $tranId): void
{
    $b = [':p_id' => $tranId];
    eppTaskExec(
        "UPDATE BCS_PO_RECEIPT R
            SET (AMOUNT, TAX, NET_AMT) = (SELECT NVL(SUM(D.QUANTITY * D.RATE), 0), NVL(SUM(D.TAX_AMT), 0), NVL(SUM(D.NET_AMT), 0)
                                            FROM BCS_PO_RECEIPT_DETAILS D WHERE D.TRAN_ID = R.TRAN_ID)
          WHERE R.TRAN_ID = :p_id",
        $b
    );
}

/** The return's lots: [{id, itemCode, descr, unit, lotNo, rcvQty, quantity, rate, amount, taxAmt, total}]. */
function eppPrtLines(array $r): array
{
    return array_map(fn($x) => [
        'id'       => (string)$x['ID'],
        'itemCode' => trim((string)$x['ITEM_CODE']),
        'descr'    => trim((string)$x['DESCR']),
        'unit'     => trim((string)$x['UNIT']),
        'lotNo'    => trim((string)$x['LOT']),
        'rcvQty'   => eppPoNumText($x['RCV']),
        'quantity' => eppPoNumText($x['QTY']),
        'rate'     => eppPoNumText($x['RATE']),
        'amount'   => (string)round((float)$x['AMT'], 2),
        'taxAmt'   => eppPoNumText($x['TAX_AMT']),
        'total'    => eppPoNumText($x['NET_AMT']),
    ], multiRec(
        "SELECT D.ID, D.ITEM_CODE, B.DESCR, NVL(D.UNIT, B.UNIT) AS UNIT, NVL(D.LOT_NO, D.BATCH_NO) AS LOT, TO_CHAR(D.QUANTITY) AS QTY,
                TO_CHAR(D.RATE) AS RATE, TO_CHAR(D.QUANTITY * D.RATE) AS AMT, TO_CHAR(NVL(D.TAX_AMT, 0)) AS TAX_AMT,
                TO_CHAR(NVL(D.NET_AMT, 0)) AS NET_AMT,
                (SELECT TO_CHAR(SUM(G.QUANTITY)) FROM BCS_PO_RECEIPT_DETAILS G
                  WHERE G.TRAN_ID = :p_ref AND G.ITEM_CODE = D.ITEM_CODE AND NVL(G.LOT_NO, G.BATCH_NO) = NVL(D.LOT_NO, D.BATCH_NO)) AS RCV
           FROM BCS_PO_RECEIPT_DETAILS D JOIN BCS_ITEM B ON B.ITEM_CODE = D.ITEM_CODE
          WHERE D.TRAN_ID = :p_id
          ORDER BY D.ID",
        [':p_id' => trim((string)$r['TRAN_ID']), ':p_ref' => trim((string)$r['TRAN_ID_REF'])]
    ) ?: []);
}

/**
 * The GRN's lots that can still be returned on this return:
 * [{itemCode, descr, unit, lotNo, rcvQty, retQty, rate}] (retQty: on all returns against the GRN).
 */
function eppPrtGrnLots(string $grnNo, string $tranId): array
{
    return array_map(fn($x) => [
        'itemCode' => trim((string)$x['ITEM_CODE']),
        'descr'    => trim((string)$x['DESCR']),
        'unit'     => trim((string)$x['UNIT']),
        'lotNo'    => trim((string)$x['LOT']),
        'rcvQty'   => eppPoNumText($x['RCV']),
        'retQty'   => eppPoNumText($x['RET']) ?: '0',
        'rate'     => eppPoNumText($x['RATE']),
    ], multiRec(
        "SELECT G.ITEM_CODE, B.DESCR, NVL(MAX(G.UNIT), MAX(B.UNIT)) AS UNIT, NVL(G.LOT_NO, G.BATCH_NO) AS LOT,
                TO_CHAR(SUM(G.QUANTITY)) AS RCV, TO_CHAR(MAX(G.RATE)) AS RATE,
                (SELECT TO_CHAR(NVL(SUM(X.QUANTITY), 0)) FROM BCS_PO_RECEIPT_DETAILS X JOIN BCS_PO_RECEIPT P ON P.TRAN_ID = X.TRAN_ID
                  WHERE P.TRAN_ID_REF = :p_grn AND X.ITEM_CODE = G.ITEM_CODE AND NVL(X.LOT_NO, X.BATCH_NO) = NVL(G.LOT_NO, G.BATCH_NO)) AS RET
           FROM BCS_PO_RECEIPT_DETAILS G JOIN BCS_ITEM B ON B.ITEM_CODE = G.ITEM_CODE
          WHERE G.TRAN_ID = :p_grn AND NVL(G.LOT_NO, G.BATCH_NO) IS NOT NULL
            AND NOT EXISTS (SELECT 1 FROM BCS_PO_RECEIPT_DETAILS Y
                             WHERE Y.TRAN_ID = :p_id AND Y.ITEM_CODE = G.ITEM_CODE AND NVL(Y.LOT_NO, Y.BATCH_NO) = NVL(G.LOT_NO, G.BATCH_NO))
          GROUP BY G.ITEM_CODE, B.DESCR, NVL(G.LOT_NO, G.BATCH_NO)
          ORDER BY B.DESCR, 4",
        [':p_grn' => $grnNo, ':p_id' => $tranId]
    ) ?: []);
}

/** Stock of the item at its approved location (store_bin_proc.get_item_stock); null when it couldn't be read. */
function eppPrtStock(string $item, string $site): ?string
{
    $loc = trim((string)(multiRec(
        "SELECT LOC_CODE_APRV FROM BCS_SITE_ITEMS WHERE ITEM_CODE = :p_item AND SITE_CODE = :p_site",
        [':p_item' => $item, ':p_site' => $site]
    )[0]['LOC_CODE_APRV'] ?? ''));
    try {
        $res = eppPurPlsql(
            "BEGIN :o_s := TO_CHAR(store_bin_proc.get_item_stock(TRUNC(SYSDATE), :p_item, :p_site, :p_loc), 'TM9', 'NLS_NUMERIC_CHARACTERS=''.,'''); END;",
            [':p_item' => $item, ':p_site' => $site, ':p_loc' => $loc === '' ? null : $loc],
            [':o_s']
        );
        return eppPoNumText($res[':o_s']) ?: '0';
    } catch (Throwable $e) {
        error_log("eppPrtStock: " . $e->getMessage());
        return null;
    }
}

/** { ret, lines, grns, lots } or null. */
function eppPrtLoad(string $tranId, string $site): ?array
{
    $r = eppPrtRow($tranId);
    if (!$r) {
        return null;
    }
    $qc = trim((string)$r['RECIEPT_TYPE']) === 'Q';
    $editable = $r['STATUS'] === 'N' && !$qc;
    $qcOrder = null;
    $lines = eppPrtLines($r);
    if ($qc && $lines) {
        $q = multiRec(
            "SELECT QORDER_NO, TO_CHAR(QORDER_DATE, 'YYYY-MM-DD') AS QD, TO_CHAR(QUANTITY) AS QTY, REMARKS FROM BCS_QC_ORDER
              WHERE PORCP_NO = :p_ref AND ITEM_CODE = :p_item AND LOT_NO = :p_lot AND ROWNUM = 1",
            [':p_ref' => trim((string)$r['TRAN_ID_REF']), ':p_item' => $lines[0]['itemCode'], ':p_lot' => $lines[0]['lotNo']]
        )[0] ?? null;
        if ($q) {
            $qcOrder = [
                'qcNo' => trim((string)$q['QORDER_NO']), 'qcDate' => (string)$q['QD'],
                'quantity' => eppPoNumText($q['QTY']), 'remarks' => trim((string)$q['REMARKS']),
            ];
        }
    }
    return [
        'ret' => [
            'tranId'     => trim((string)$r['TRAN_ID']),
            'tranDate'   => (string)$r['TRAN_ISO'],
            'poNo'       => trim((string)$r['PURC_ORDER']),
            'grnNo'      => trim((string)$r['TRAN_ID_REF']),
            'grnDate'    => (string)$r['GRN_ISO'],
            'suppCode'   => trim((string)$r['SUPP_CODE']),
            'suppName'   => trim((string)$r['SUPP_NAME']),
            'site'       => trim((string)$r['SITE_CODE']),
            'remarks'    => trim((string)$r['REMARKS']),
            'status'     => $r['STATUS'],
            'statusText' => EPP_PRT_STATUS[$r['STATUS']] ?? $r['STATUS'],
            'qc'         => $qc,
            'qcOrder'    => $qcOrder,
            'amount'     => eppPoNumText($r['AMOUNT']),
            'taxAmt'     => eppPoNumText($r['TAX']),
            'total'      => eppPoNumText($r['NET_AMT']),
        ],
        'lines' => $lines,
        'grns'  => $editable ? eppPrtGrns(trim((string)$r['PURC_ORDER']), $site) : [],
        'lots'  => $editable ? eppPrtGrnLots(trim((string)$r['TRAN_ID_REF']), trim((string)$r['TRAN_ID'])) : [],
    ];
}

/* ---------------------------------------------------------------- authorization */

function eppPrtCheckDecide(string $tranId, string $decision): void
{
    $r = eppPrtRow($tranId);
    if (!$r) {
        apiResponse(false, "This return no longer exists.", null, 404);
    }
    if ($r['STATUS'] !== 'T') {
        $what = EPP_PRT_STATUS[$r['STATUS']] ?? $r['STATUS'];
        apiResponse(false, "This return is {$what}, not pending authorization.", null, 409);
    }
    $site = trim((string)$r['SITE_CODE']);
    if ($site !== eppTaskSite()) {
        apiResponse(false, "This return belongs to {$site}. Please choose that company to authorize it.", null, 400);
    }
    if ($decision !== 'C' && trim((string)$r['RECIEPT_TYPE']) === 'Q') {
        apiResponse(false, "A QC-failed return can't be rejected.", null, 400);
    }
}

function eppPrtFail(string $message): void
{
    global $sql___func___con;
    oci_rollback($sql___func___con);
    apiResponse(false, $message . " Nothing was changed.", null, 400);
}

/**
 * The "po_return" task was decided (tasks/decideEppTask.php, inside its transaction). Reject: back to New.
 * Authorize: see the top of this file.
 */
function eppPrtDecided(string $tranId, string $decision, string $empCode): void
{
    $by = mb_substr(mb_strtoupper($empCode), 0, 10);
    if ($decision !== 'C') {
        $b = [':p_id' => $tranId];
        eppTaskExec("UPDATE BCS_PO_RECEIPT SET STATUS = 'N' WHERE TRAN_ID = :p_id AND STATUS = 'T'", $b);
        return;
    }
    $site = eppTaskSite();
    $year = trim((string)($_SESSION['epp_context']['year'] ?? ''));
    eppPrtLock($tranId);
    $b = [':p_id' => $tranId, ':p_by' => $by];
    eppTaskExec(
        "UPDATE BCS_PO_RECEIPT SET STATUS = 'O', CONFIRMED = 'Y', CONF_DATE = SYSDATE, EMP_CODE_APRV = :p_by
          WHERE TRAN_ID = :p_id AND STATUS = 'T'",
        $b
    );

    $ret = multiRec(
        "SELECT A.TRAN_ID_REF, TO_CHAR(A.TRAN_DATE, 'YYYY-MM-DD') AS TRAN_ISO, B.INVOICE_NO, B.VOUCH_CREATED, A.PURC_ORDER, A.SUPP_CODE,
                TO_CHAR(NVL(A.AMOUNT, 0)) AS AMOUNT, TO_CHAR(NVL(A.TAX, 0)) AS TAX, A.RECIEPT_TYPE,
                (SELECT P.CODE FROM BCS_PERIOD P WHERE TRUNC(A.TRAN_DATE) BETWEEN P.FR_DATE AND P.TO_DATE
                    AND P.ACCT_PRD = :p_year AND ROWNUM = 1) AS PRD_CODE,
                (SELECT S.FIN_ENTITY FROM BCS_SITE S WHERE S.SITE_CODE = :p_site) AS FIN_ENTITY
           FROM BCS_PO_RECEIPT A JOIN BCS_PO_RECEIPT B ON B.TRAN_ID = A.TRAN_ID_REF
          WHERE A.TRAN_ID = :p_id",
        [':p_id' => $tranId, ':p_year' => $year, ':p_site' => $site]
    )[0] ?? null;
    if (!$ret) {
        eppPrtFail("The GRN of this return wasn't found.");
    }
    $qc = trim((string)$ret['RECIEPT_TYPE']) === 'Q';
    if (!$qc && $ret['VOUCH_CREATED'] !== 'Y') {
        return; // as the old page: nothing more until the GRN's voucher is made
    }
    if (trim((string)$ret['PRD_CODE']) === '') {
        eppPrtFail("No accounting period of year {$year} covers the return date.");
    }
    $dateIso = (string)$ret['TRAN_ISO'];
    $poNo = trim((string)$ret['PURC_ORDER']);
    $supp = multiRec(
        "SELECT ACCT_CODE_AP, CCTR_CODE_AP, CURR_CODE FROM BCS_SUPPLIER WHERE SUPP_CODE = :p_s",
        [':p_s' => trim((string)$ret['SUPP_CODE'])]
    )[0] ?? [];
    $po = multiRec("SELECT CR_TERM, PORD_TYPE, ITEM_SER FROM BCS_PURCHASE_ORDER WHERE PURC_ORDER = :p_po", [':p_po' => $poNo])[0] ?? [];
    $curr = trim((string)($supp['CURR_CODE'] ?? ''));
    $exch = eppPoExchRate($curr);
    $lots = multiRec(
        "SELECT ID, ITEM_CODE, TO_CHAR(QUANTITY) AS QTY, TO_CHAR(RATE) AS RATE, TO_CHAR(NVL(TAX_AMT, 0)) AS TAX_AMT,
                TO_CHAR(NVL(NET_AMT, 0)) AS NET_AMT, TAX_CHAP, TAX_CLASS, TAX_ENV, NVL(LOT_NO, BATCH_NO) AS LOT,
                TO_CHAR(MFG_DATE, 'YYYY-MM-DD') AS MFG, TO_CHAR(EXPIRY_DATE, 'YYYY-MM-DD') AS EXP
           FROM BCS_PO_RECEIPT_DETAILS WHERE TRAN_ID = :p_id ORDER BY ID",
        [':p_id' => $tranId]
    ) ?: [];
    $num = fn($x) => eppItemNumSql($x);

    // The debit note's reference: the GRN's purchase voucher, or (QC-failed) the return itself.
    $vouch = null;
    if (!$qc) {
        foreach ($lots as $l) {
            $item = trim((string)$l['ITEM_CODE']);
            $locs = multiRec(
                "SELECT LOC_CODE_APRV, LOC_CODE_REJ FROM BCS_SITE_ITEMS WHERE ITEM_CODE = :p_item AND SITE_CODE = :p_site",
                [':p_item' => $item, ':p_site' => $site]
            )[0] ?? [];
            $res = eppPurPlsql(
                "BEGIN
                   :o_k := TO_CHAR(store_bin_proc.trf_item_stock(TO_DATE(:p_date, 'YYYY-MM-DD'), :p_item, :p_site, :p_lot, :p_lot, 'NA',
                               {$num(':p_qty')}, 0, :p_from, :p_to, 'P-RET', :p_id, {$num(':p_rate')},
                               TO_DATE(:p_mfg, 'YYYY-MM-DD'), TO_DATE(:p_exp, 'YYYY-MM-DD')));
                 END;",
                [
                    ':p_date' => $dateIso, ':p_item' => $item, ':p_site' => $site, ':p_lot' => trim((string)$l['LOT']),
                    ':p_qty' => eppPoNumText($l['QTY']), ':p_from' => $locs['LOC_CODE_APRV'] ?? null, ':p_to' => $locs['LOC_CODE_REJ'] ?? null,
                    ':p_id' => $tranId, ':p_rate' => eppPoNumText($l['RATE']) ?: '0',
                    ':p_mfg' => (string)$l['MFG'] === '' ? null : (string)$l['MFG'], ':p_exp' => (string)$l['EXP'] === '' ? null : (string)$l['EXP'],
                ],
                [':o_k']
            );
            if ((string)$res[':o_k'] === '-1') {
                eppPrtFail("Unable to move the stock of {$item} (lot " . trim((string)$l['LOT']) . ") to the rejected location.");
            }
            $db = [':p_qty' => eppPoNumText($l['QTY']), ':p_po' => $poNo, ':p_item' => $item];
            eppTaskExec(
                "UPDATE BCS_PO_DETAILS SET DLV_QTY = NVL(DLV_QTY, 0) - {$num(':p_qty')}
                  WHERE ID = (SELECT MIN(ID) FROM BCS_PO_DETAILS WHERE PURC_ORDER = :p_po AND ITEM_CODE = :p_item)",
                $db
            );
        }
        $vouch = multiRec(
            "SELECT TRAN_ID, ACCT_CODE, CCTR_CODE, TO_CHAR(EFF_DATE, 'YYYY-MM-DD') AS EFF, CR_TERM, TO_CHAR(DUE_DATE, 'YYYY-MM-DD') AS DUE,
                    TO_CHAR(BILL_DATE, 'YYYY-MM-DD') AS BILL_DT, BILL_NO
               FROM BCS_PO_VOUCHER WHERE TRAN_ID = :p_v",
            [':p_v' => trim((string)$ret['INVOICE_NO'])]
        )[0] ?? null;
        if (!$vouch) {
            eppPrtFail("The GRN's purchase voucher (" . trim((string)$ret['INVOICE_NO']) . ") wasn't found.");
        }
    }

    // Debit note.
    $dp = trim((string)(multiRec(
        "SELECT utility_proc.get_tranId(:p_site, :p_yr, 'DP') AS T FROM DUAL",
        [':p_site' => $site, ':p_yr' => $year]
    )[0]['T'] ?? ''));
    if ($dp === '') {
        eppPrtFail("Unable to generate the debit note number for {$site} (transaction series DP).");
    }
    $total = (string)round((float)$ret['AMOUNT'] + (float)$ret['TAX'], 2);
    $nb = [
        ':p_dp' => $dp, ':p_date' => $dateIso, ':p_fe' => trim((string)$ret['FIN_ENTITY']), ':p_supp' => trim((string)$ret['SUPP_CODE']),
        ':p_acct' => $qc ? ($supp['ACCT_CODE_AP'] ?? null) : $vouch['ACCT_CODE'], ':p_cctr' => $qc ? ($supp['CCTR_CODE_AP'] ?? null) : $vouch['CCTR_CODE'],
        ':p_eff' => $qc ? $dateIso : ((string)$vouch['EFF'] ?: null), ':p_vser' => $qc ? 'P-RET' : 'P-VOUC',
        ':p_vno' => $qc ? $tranId : trim((string)$ret['INVOICE_NO']), ':p_amt' => $total, ':p_curr' => $curr === '' ? null : $curr,
        ':p_exch' => $exch === '' ? null : $exch,
        ':p_rem' => 'Auto Generated Debit Note on' . ($qc ? $tranId : trim((string)$vouch['TRAN_ID'])), ':p_site' => $site,
        ':p_bill' => $qc ? $tranId : (trim((string)$vouch['BILL_NO']) ?: null),
        ':p_cr' => $qc ? (trim((string)($po['CR_TERM'] ?? '')) ?: null) : (trim((string)$vouch['CR_TERM']) ?: null),
        ':p_due' => $qc ? $dateIso : ((string)$vouch['DUE'] ?: null), ':p_by' => $by,
        ':p_billdt' => $qc ? $dateIso : ((string)$vouch['BILL_DT'] ?: null), ':p_parent' => $tranId,
    ];
    eppTaskExec(
        "INSERT INTO BCS_DRCR_PAY (TRAN_ID, TRAN_SER, TRAN_DATE, FIN_ENTITY, SUPP_CODE, ACCT_CODE, CCTR_CODE, EFF_DATE, VOUCH_SER, VOUCH_NO,
                                   AMOUNT, CURR_CODE, EXCH_RATE, REMARKS, SITE_CODE, BILL_NO, DRCR_FLAG, CONFIRMED, CONF_DATE, CR_TERM,
                                   DUE_DATE, EMP_CODE_APRV, BILL_DATE, PARENT_TRAN_ID, CHG_BY, CHG_ON)
         VALUES (:p_dp, 'DRNPAY', TO_DATE(:p_date, 'YYYY-MM-DD'), :p_fe, :p_supp, :p_acct, :p_cctr, TO_DATE(:p_eff, 'YYYY-MM-DD'), :p_vser,
                 :p_vno, {$num(':p_amt')}, :p_curr, {$num(':p_exch')}, :p_rem, :p_site, :p_bill, 'D', 'N', TO_DATE(:p_date, 'YYYY-MM-DD'),
                 :p_cr, TO_DATE(:p_due, 'YYYY-MM-DD'), :p_by, TO_DATE(:p_billdt, 'YYYY-MM-DD'), :p_parent, :p_by, SYSDATE)",
        $nb
    );
    foreach ($lots as $l) {
        $kb = [
            ':p_dp' => $dp, ':p_vno' => $qc ? $tranId : trim((string)$vouch['TRAN_ID']), ':p_item' => trim((string)$l['ITEM_CODE']),
            ':p_class' => trim((string)$l['TAX_CLASS']) ?: null, ':p_chap' => trim((string)$l['TAX_CHAP']) ?: null,
            ':p_env' => trim((string)$l['TAX_ENV']) ?: null,
            ':p_drcr' => (string)round((float)$l['NET_AMT'] - (float)$l['TAX_AMT'], 2), ':p_tax' => eppPoNumText($l['TAX_AMT']) ?: '0',
            ':p_net' => eppPoNumText($l['NET_AMT']) ?: '0',
            ':p_acct' => $supp['ACCT_CODE_AP'] ?? null, ':p_cctr' => $supp['CCTR_CODE_AP'] ?? null,
        ];
        eppTaskExec(
            "INSERT INTO BCS_DRCR_PAY_DET (TRAN_ID, VOUCH_NO, ITEM_CODE, TAX_CLASS, TAX_CHAP, TAX_ENV, DRCR_AMT, TAX_AMT, NET_AMT, ACCT_CODE, CCTR_CODE)
             VALUES (:p_dp, :p_vno, :p_item, :p_class, :p_chap, :p_env, {$num(':p_drcr')}, {$num(':p_tax')}, {$num(':p_net')}, :p_acct, :p_cctr)",
            $kb
        );
    }

    // GL posting (P-RET).
    $p2 = $qc ? $total : (string)round(array_sum(array_map(fn($l) => (float)$l['QTY'] * (float)$l['RATE'] + (float)$l['TAX_AMT'], $lots)), 2);
    $amounts = implode(', ', array_map(fn($i) => "v{$i}", range(6, 20)));
    $sumAmounts = implode(' + ', array_map(fn($i) => "NVL(v{$i}, 0)", range(6, 20)));
    $declare = implode(' ', array_map(fn($i) => "v{$i} NUMBER;", range(6, 20)));
    $res = eppPurPlsql(
        "DECLARE {$declare} vparam NUMBER; vgen NUMBER; vp2 NUMBER := {$num(':p_p2')}; vdate DATE := TO_DATE(:p_date, 'YYYY-MM-DD');
         BEGIN
           bcs_gentran.getInv_Param_Val('P-RET', :p_id, :p_site, :p_ser, :p_type, {$amounts}, vparam);
           :o_param := TO_CHAR(vparam);
           IF vparam = -1 THEN
             RETURN;
           END IF;
           bcs_gentran.gentran('P-RET', :p_id, vdate, :p_site, :p_ser, :p_year, :p_prd, NULL, NULL, :p_curr, :p_type,
                               NULL, :p_user, vp2 - ({$sumAmounts}), vp2, NULL, NULL, NULL, {$amounts}, vgen);
           :o_gen := TO_CHAR(vgen);
         END;",
        [
            ':p_id' => $tranId, ':p_date' => $dateIso, ':p_site' => $site, ':p_ser' => trim((string)($po['ITEM_SER'] ?? '')),
            ':p_type' => trim((string)($po['PORD_TYPE'] ?? '')), ':p_year' => $year, ':p_prd' => trim((string)$ret['PRD_CODE']),
            ':p_curr' => $curr, ':p_user' => $by, ':p_p2' => $p2,
        ],
        [':o_param', ':o_gen']
    );
    if ((string)$res[':o_param'] === '-1') {
        eppPrtFail("Unable to read the GL posting values for this return.");
    }
    $gen = (string)$res[':o_gen'];
    if ($gen !== '1') {
        eppPrtFail($gen === '-1' ? "GL posting failed: debit and credit don't tally (P-RET)." : "GL posting failed.");
    }
}
