<?php
/*
 * EPP > Stores > Transaction > Material Gatepass (P-Ret) (old material_gpass.php / material_gpass_sv.php and the print
 * reports/pdfReport/material_gpass.php): the gatepass for rejected material sent back to its supplier.
 *
 *   BCS_REJMAT_GPASS      the gatepass: MPASS_NO (utility_proc.get_tranId(site, year, 'MT')), ASON_DATE, SUPP_CODE, SITE_CODE,
 *                         TRANS_NAME, NOOF_BOXES, LR_NO, LR_DATE, LORRY_NO, REMARKS, STATUS N new / T sent for authorization /
 *                         A authorized, AUTH_ON / AUTH_BY, CHG_ON / CHG_BY (who made it).
 *   BCS_REJMAT_GPASS_DET  its lots: RET_TRAN_ID (the purchase return, BCS_PO_RECEIPT TRAN_SER 'P-RET'), RCP_TRAN_ID (the receipt
 *                         it was against), ITEM_CODE, LOT_NO, BATCH_NO, QTY_REJECTED (what was left to send), QTY_RETURN.
 *
 * Flow, as the old page: pick the supplier; the lots of its authorized purchase returns (since 01-Apr-2023) are listed with
 * the quantity left to send and the stock at the rejected location; enter the quantities. Send For Authorization allocates
 * the stock (store_bin_proc.alloct_stock_bal, 'M-XFR', location REJC) and raises the "mat_gpass" task. Authorizing issues the
 * stock (upd_stock_bal) and adds the quantity to the return line's REALISED_QTY.
 *
 * Not carried over from the old page:
 * - rejecting left the stock allocated (sending again allocated it twice): now it is released;
 * - sending never noticed a failed allocation (it checked another variable);
 * - the stock was always taken from the bin of the lot's latest row: now from the bins that have it;
 * - once lots were saved, others of the supplier couldn't be added; a sent or authorized gatepass could be changed;
 * - the limits were only checked in the browser, and not across other open gatepasses or two lines of the same lot;
 * - the batch number was always saved empty.
 */

require_once __DIR__ . "/lotBins.php"; // eppLotStock; with adjIssueCommon: eppAdi* (site, year, dates, quantities, fail)

const EPP_MGP_PROC = 'material_gpass.php';
const EPP_MGP_SCREEN = 'Material Gatepass (P-Ret)';
const EPP_MGP_TASK = 'mat_gpass';
const EPP_MGP_SERIES = 'MT';
const EPP_MGP_REF = 'M-XFR';
const EPP_MGP_LOC = 'REJC';
/** Purchase returns before this date aren't listed (as the old page). */
const EPP_MGP_FROM = '2023-04-01';
const EPP_MGP_STATUS = ['N' => 'New', 'T' => 'Pending Authorization', 'A' => 'Authorized'];
const EPP_MGP_SIZES = ['transName' => 100, 'boxes' => 5, 'lrNo' => 25, 'lorryNo' => 20, 'remarks' => 300];

/** 'edit' for users with the screen, 'view' for authorizers of the task; stops otherwise. */
function eppMgpAccess(string $empCode, bool $needEdit = false): string
{
    return eppItemAccess($empCode, EPP_MGP_PROC, EPP_MGP_SCREEN, EPP_MGP_TASK, $needEdit);
}

function eppMgpNumSql(string $col): string
{
    return "TO_CHAR({$col}, 'TM9', 'NLS_NUMERIC_CHARACTERS=''.,''')";
}

/** Suppliers with purchase returns still to send back: [{value, label}]. */
function eppMgpSuppliers(string $site): array
{
    return array_map(fn($r) => [
        'value' => trim((string)$r['SUPP_CODE']),
        'label' => trim((string)$r['SUPP_CODE']) . ' - ' . trim((string)$r['SUPP_NAME']) . ' (' . trim((string)$r['CITY']) . ')',
    ], multiRec(
        "SELECT S.SUPP_CODE, S.SUPP_NAME, S.CITY
           FROM BCS_SUPPLIER S
          WHERE S.SUPP_CODE IN (
                SELECT A.SUPP_CODE FROM BCS_PO_RECEIPT A JOIN BCS_PO_RECEIPT_DETAILS B ON B.TRAN_ID = A.TRAN_ID
                 WHERE A.SITE_CODE = :p_site AND A.CONFIRMED = 'Y' AND A.TRAN_SER = 'P-RET'
                   AND A.TRAN_DATE >= TO_DATE(:p_from, 'YYYY-MM-DD') AND B.QUANTITY > NVL(B.REALISED_QTY, 0))
          ORDER BY S.SUPP_NAME, S.SUPP_CODE",
        [':p_site' => $site, ':p_from' => EPP_MGP_FROM]
    ) ?: []);
}

/** The site's gatepasses of the chosen year for the picker, latest first: [{value, label}]. */
function eppMgpList(string $site): array
{
    [, $fr, $to] = eppAdiYear();
    if ($fr === '' || $to === '') {
        return [];
    }
    return array_map(fn($r) => [
        'value' => trim((string)$r['MPASS_NO']),
        'label' => trim((string)$r['SUPP_NAME']) . ' - ' . trim((string)$r['MPASS_NO']),
    ], multiRec(
        "SELECT P.MPASS_NO, S.SUPP_NAME
           FROM BCS_REJMAT_GPASS P JOIN BCS_SUPPLIER S ON S.SUPP_CODE = P.SUPP_CODE
          WHERE P.SITE_CODE = :p_site
            AND P.ASON_DATE BETWEEN TO_DATE(:p_fr, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD')
          ORDER BY P.ID DESC",
        [':p_site' => $site, ':p_fr' => $fr, ':p_to' => $to]
    ) ?: []);
}

/** The site's gatepasses of a month (the list), latest first. */
function eppMgpMonth(string $site, string $month): array
{
    return array_map(fn($r) => [
        'mpassNo'    => trim((string)$r['MPASS_NO']),
        'date'       => (string)$r['DT'],
        'supplier'   => trim((string)$r['SUPP_CODE']) . ' - ' . trim((string)$r['SUPP_NAME']),
        'transName'  => trim((string)$r['TRANS_NAME']),
        'boxes'      => trim((string)$r['NOOF_BOXES']),
        'lrNo'       => trim((string)$r['LR_NO']),
        'lorryNo'    => trim((string)$r['LORRY_NO']),
        'lines'      => (int)$r['LINES'],
        'madeBy'     => trim((string)($r['BY_NAME'] ?? '')),
        'status'     => trim((string)$r['ST']),
        'statusText' => EPP_MGP_STATUS[trim((string)$r['ST'])] ?? trim((string)$r['ST']),
    ], multiRec(
        "SELECT P.MPASS_NO, TO_CHAR(P.ASON_DATE, 'YYYY-MM-DD') AS DT, P.SUPP_CODE, P.TRANS_NAME, P.NOOF_BOXES, P.LR_NO, P.LORRY_NO,
                NVL(TRIM(P.STATUS), 'N') AS ST, NVL(GET_EMP_NAME(P.CHG_BY), P.CHG_BY) AS BY_NAME,
                (SELECT MAX(S.SUPP_NAME) FROM BCS_SUPPLIER S WHERE S.SUPP_CODE = P.SUPP_CODE) AS SUPP_NAME,
                (SELECT COUNT(*) FROM BCS_REJMAT_GPASS_DET D WHERE D.MPASS_NO = P.MPASS_NO) AS LINES
           FROM BCS_REJMAT_GPASS P
          WHERE P.SITE_CODE = :p_site AND TRUNC(P.ASON_DATE, 'MM') = TO_DATE(:p_mon, 'YYYY-MM')
          ORDER BY P.ASON_DATE DESC, P.ID DESC",
        [':p_site' => $site, ':p_mon' => $month]
    ) ?: []);
}

/** The gatepass's header row, or null. */
function eppMgpRow(string $no): ?array
{
    if ($no === '') {
        return null;
    }
    $rows = multiRec(
        "SELECT P.MPASS_NO, P.SITE_CODE, P.SUPP_CODE, P.TRANS_NAME, P.NOOF_BOXES, P.LR_NO, P.LORRY_NO, P.REMARKS,
                NVL(TRIM(P.STATUS), 'N') AS STATUS, TO_CHAR(P.ASON_DATE, 'YYYY-MM-DD') AS DT_ISO,
                TO_CHAR(P.LR_DATE, 'YYYY-MM-DD') AS LR_ISO, NVL(GET_EMP_NAME(P.CHG_BY), P.CHG_BY) AS BY_NAME,
                (SELECT MAX(S.SUPP_NAME) FROM BCS_SUPPLIER S WHERE S.SUPP_CODE = P.SUPP_CODE) AS SUPP_NAME
           FROM BCS_REJMAT_GPASS P
          WHERE P.MPASS_NO = :p_no",
        [':p_no' => $no]
    );
    return $rows[0] ?? null;
}

/** The gatepass if the company's and still New; stops otherwise. */
function eppMgpEditable(string $no, string $site): array
{
    $a = eppMgpRow($no);
    if (!$a || trim((string)$a['SITE_CODE']) !== $site) {
        apiResponse(false, "This gatepass wasn't found for the chosen company.", null, 404);
    }
    if ($a['STATUS'] !== 'N') {
        $what = EPP_MGP_STATUS[$a['STATUS']] ?? $a['STATUS'];
        apiResponse(false, "This gatepass is {$what} and can't be changed.", null, 409);
    }
    return $a;
}

function eppMgpKey(string $ret, string $item, string $lot): string
{
    return implode('|', [$ret, $item, $lot]);
}

/**
 * The supplier's returned lots still to send back (and gatepass $no's own), oldest return first:
 * key => { key, rcpNo, retNo, retDate, itemCode, descr, lot, batch, rejected (return quantity less what was sent), other (on
 * other open gatepasses), balance (the lot's free stock at REJC on the date), maxReturn, quantity (this gatepass's) }.
 */
function eppMgpLots(string $site, string $supp, string $dateIso, string $no = ''): array
{
    $n = fn($c) => eppMgpNumSql($c);
    $rows = multiRec(
        "SELECT Y.*, (SELECT MAX(I.DESCR) FROM BCS_ITEM I WHERE I.ITEM_CODE = Y.ITEM_CODE) AS DESCR,
                {$n("store_bin_proc.get_lot_stock(TO_DATE(:p_date, 'YYYY-MM-DD'), Y.ITEM_CODE, :p_site, Y.LOT, '" . EPP_MGP_LOC . "')")} AS BAL
           FROM (SELECT X.RET_NO, X.RCP_NO, X.RET_DT, X.ITEM_CODE, X.LOT, X.BATCH, {$n('X.QTY')} AS QTY,
                        {$n('NVL(G.OTHER_QTY, 0)')} AS OTHER_QTY, {$n('NVL(G.THIS_QTY, 0)')} AS THIS_QTY
                   FROM (SELECT A.TRAN_ID AS RET_NO, MAX(A.TRAN_ID_REF) AS RCP_NO, TO_CHAR(MAX(A.TRAN_DATE), 'YYYY-MM-DD') AS RET_DT,
                                B.ITEM_CODE, NVL(B.LOT_NO, B.BATCH_NO) AS LOT, MAX(B.BATCH_NO) AS BATCH,
                                SUM(B.QUANTITY - NVL(B.REALISED_QTY, 0)) AS QTY
                           FROM BCS_PO_RECEIPT A JOIN BCS_PO_RECEIPT_DETAILS B ON B.TRAN_ID = A.TRAN_ID
                          WHERE A.SITE_CODE = :p_site AND A.SUPP_CODE = :p_supp AND A.CONFIRMED = 'Y' AND A.TRAN_SER = 'P-RET'
                            AND A.TRAN_DATE >= TO_DATE(:p_from, 'YYYY-MM-DD')
                          GROUP BY A.TRAN_ID, B.ITEM_CODE, NVL(B.LOT_NO, B.BATCH_NO)) X
                   LEFT JOIN (SELECT D.RET_TRAN_ID, D.ITEM_CODE, NVL(D.LOT_NO, D.BATCH_NO) AS LOT,
                                     SUM(CASE WHEN P.MPASS_NO = NVL(:p_no, '#') THEN 0 ELSE D.QTY_RETURN END) AS OTHER_QTY,
                                     SUM(CASE WHEN P.MPASS_NO = NVL(:p_no, '#') THEN D.QTY_RETURN ELSE 0 END) AS THIS_QTY
                                FROM BCS_REJMAT_GPASS_DET D JOIN BCS_REJMAT_GPASS P ON P.MPASS_NO = D.MPASS_NO
                               WHERE P.SITE_CODE = :p_site AND P.SUPP_CODE = :p_supp AND NVL(TRIM(P.STATUS), 'N') IN ('N', 'T')
                               GROUP BY D.RET_TRAN_ID, D.ITEM_CODE, NVL(D.LOT_NO, D.BATCH_NO)) G
                     ON G.RET_TRAN_ID = X.RET_NO AND G.ITEM_CODE = X.ITEM_CODE AND G.LOT = X.LOT
                  WHERE X.QTY > 0) Y
          ORDER BY Y.RET_DT, Y.RET_NO, Y.ITEM_CODE, Y.LOT",
        [':p_date' => $dateIso, ':p_site' => $site, ':p_supp' => $supp, ':p_from' => EPP_MGP_FROM, ':p_no' => $no === '' ? null : $no]
    ) ?: [];
    $out = [];
    foreach ($rows as $r) {
        $ret = trim((string)$r['RET_NO']);
        $item = trim((string)$r['ITEM_CODE']);
        $lot = trim((string)$r['LOT']);
        $key = eppMgpKey($ret, $item, $lot);
        $left = eppPoNumText($r['QTY']) ?: '0';
        $other = eppPoNumText($r['OTHER_QTY']) ?: '0';
        $bal = eppPoNumText($r['BAL']) ?: '0';
        $mine = eppPoNumText($r['THIS_QTY']);
        $out[$key] = [
            'key'       => $key,
            'rcpNo'     => trim((string)$r['RCP_NO']),
            'retNo'     => $ret,
            'retDate'   => (string)$r['RET_DT'],
            'itemCode'  => $item,
            'descr'     => trim((string)$r['DESCR']),
            'lot'       => $lot,
            'batch'     => trim((string)$r['BATCH']),
            'rejected'  => $left,
            'other'     => $other,
            'balance'   => $bal,
            'maxReturn' => number_format(max(0, min(round((float)$left - (float)$other, 3), (float)$bal)), 3, '.', ''),
            'quantity'  => (float)$mine > 0 ? $mine : '',
        ];
    }
    return $out;
}

/** The gatepass's saved lots (raw). */
function eppMgpRawLines(string $no): array
{
    $n = fn($c) => eppMgpNumSql($c);
    return multiRec(
        "SELECT D.RCP_TRAN_ID, D.RET_TRAN_ID, D.ITEM_CODE, NVL(D.LOT_NO, D.BATCH_NO) AS LOT, D.BATCH_NO,
                {$n('D.QTY_REJECTED')} AS REJ, {$n('D.QTY_RETURN')} AS QTY,
                (SELECT MAX(I.DESCR) FROM BCS_ITEM I WHERE I.ITEM_CODE = D.ITEM_CODE) AS DESCR
           FROM BCS_REJMAT_GPASS_DET D
          WHERE D.MPASS_NO = :p_no
          ORDER BY D.ID",
        [':p_no' => $no]
    ) ?: [];
}

/** { pass, lines } for the screen, or null. While New the lines are all the supplier's lots; once sent, only its own. */
function eppMgpLoad(string $no): ?array
{
    $a = eppMgpRow($no);
    if (!$a) {
        return null;
    }
    $site = trim((string)$a['SITE_CODE']);
    $supp = trim((string)$a['SUPP_CODE']);
    if ($a['STATUS'] === 'N') {
        $lines = array_values(eppMgpLots($site, $supp, (string)$a['DT_ISO'], $no));
    } else {
        $lines = [];
        foreach (eppMgpRawLines($no) as $i => $l) {
            $lines[] = [
                'key'       => (string)$i,
                'rcpNo'     => trim((string)$l['RCP_TRAN_ID']),
                'retNo'     => trim((string)$l['RET_TRAN_ID']),
                'retDate'   => '',
                'itemCode'  => trim((string)$l['ITEM_CODE']),
                'descr'     => trim((string)$l['DESCR']),
                'lot'       => trim((string)$l['LOT']),
                'batch'     => trim((string)$l['BATCH_NO']),
                'rejected'  => eppPoNumText($l['REJ']),
                'quantity'  => eppPoNumText($l['QTY']),
            ];
        }
    }
    return [
        'pass' => [
            'mpassNo'    => trim((string)$a['MPASS_NO']),
            'site'       => $site,
            'date'       => (string)$a['DT_ISO'],
            'suppCode'   => $supp,
            'suppName'   => $supp . ' - ' . trim((string)$a['SUPP_NAME']),
            'transName'  => trim((string)$a['TRANS_NAME']),
            'boxes'      => trim((string)$a['NOOF_BOXES']),
            'lrNo'       => trim((string)$a['LR_NO']),
            'lrDate'     => (string)$a['LR_ISO'],
            'lorryNo'    => trim((string)$a['LORRY_NO']),
            'remarks'    => trim((string)$a['REMARKS']),
            'madeBy'     => trim((string)($a['BY_NAME'] ?? '')),
            'status'     => $a['STATUS'],
            'statusText' => EPP_MGP_STATUS[$a['STATUS']] ?? $a['STATUS'],
        ],
        'lines' => $lines,
    ];
}

/** Locks the purchase returns for the rest of the transaction: two gatepasses can't both take the last of a lot. */
function eppMgpLockReturns(array $returns): void
{
    $returns = array_unique($returns);
    sort($returns); // the same order everywhere, so two users can't block each other
    foreach ($returns as $r) {
        $b = [':p_id' => $r];
        eppTaskExec("UPDATE BCS_PO_RECEIPT SET TRAN_ID = TRAN_ID WHERE TRAN_ID = :p_id AND TRAN_SER = 'P-RET'", $b);
    }
}

/** The gatepass's stock at REJC, 'M-XFR': 'alloc' on sending, 'dealloc' on rejecting, 'issue' on authorizing (lotBins.php). */
function eppMgpStock(string $kind, string $no, string $site, string $dateIso): void
{
    foreach (eppMgpRawLines($no) as $l) {
        eppLotStock($kind, EPP_MGP_REF, $no, $site, trim((string)$l['ITEM_CODE']), trim((string)$l['LOT']), EPP_MGP_LOC,
            (float)eppPoNumText($l['QTY']), $dateIso);
    }
}

/** Stops unless the "mat_gpass" task may be decided now: pending, from the gatepass's company. */
function eppMgpCheckDecide(string $no): void
{
    $a = eppMgpRow($no);
    if (!$a) {
        apiResponse(false, "This gatepass no longer exists.", null, 404);
    }
    if ($a['STATUS'] !== 'T') {
        $what = EPP_MGP_STATUS[$a['STATUS']] ?? $a['STATUS'];
        apiResponse(false, "This gatepass is {$what}, not pending authorization.", null, 409);
    }
    $site = trim((string)$a['SITE_CODE']);
    if ($site !== eppTaskSite()) {
        apiResponse(false, "This gatepass belongs to {$site}. Please choose that company to authorize it.", null, 400);
    }
}

/**
 * The "mat_gpass" task was decided. Authorize ('C'): the stock is issued and each quantity added to its purchase return
 * line's REALISED_QTY. Reject ('X'): the stock is released, back to New. Runs inside the caller's transaction.
 */
function eppMgpDecided(string $no, string $decision, string $empCode): void
{
    $a = eppMgpRow($no);
    $site = trim((string)$a['SITE_CODE']);
    $date = (string)$a['DT_ISO'];
    $b = [':p_no' => $no];
    if ($decision !== 'C') {
        if (eppTaskExec("UPDATE BCS_REJMAT_GPASS SET STATUS = 'N' WHERE MPASS_NO = :p_no AND STATUS = 'T'", $b) !== 1) {
            eppAdiFail("This gatepass isn't pending authorization any more.");
        }
        eppMgpStock('dealloc', $no, $site, $date);
        return;
    }
    $b[':p_by'] = mb_substr(mb_strtoupper($empCode), 0, 10);
    // Only one of two authorizers gets past this.
    if (eppTaskExec("UPDATE BCS_REJMAT_GPASS SET STATUS = 'A', AUTH_ON = SYSDATE, AUTH_BY = :p_by WHERE MPASS_NO = :p_no AND STATUS = 'T'", $b) !== 1) {
        eppAdiFail("This gatepass isn't pending authorization any more.");
    }
    $lines = eppMgpRawLines($no);
    if (!$lines) {
        eppAdiFail("This gatepass has no lots.");
    }
    eppMgpLockReturns(array_map(fn($l) => trim((string)$l['RET_TRAN_ID']), $lines));
    foreach ($lines as $l) {
        $ret = trim((string)$l['RET_TRAN_ID']);
        $lot = trim((string)$l['LOT']);
        $left = round((float)eppPoNumText($l['QTY']), 3);
        // A return can have the lot on more than one line: filled one after the other.
        foreach (multiRec(
            "SELECT B.ID, " . eppMgpNumSql('B.QUANTITY - NVL(B.REALISED_QTY, 0)') . " AS QTY
               FROM BCS_PO_RECEIPT_DETAILS B
              WHERE B.TRAN_ID = :p_id AND B.ITEM_CODE = :p_item AND NVL(B.LOT_NO, B.BATCH_NO) = :p_lot AND B.QUANTITY > NVL(B.REALISED_QTY, 0)
              ORDER BY B.ID",
            [':p_id' => $ret, ':p_item' => trim((string)$l['ITEM_CODE']), ':p_lot' => $lot]
        ) ?: [] as $r) {
            $take = min($left, (float)eppPoNumText($r['QTY']));
            if ($take <= 0) {
                break;
            }
            $rb = [':p_qty' => number_format($take, 3, '.', ''), ':p_rid' => (string)$r['ID']];
            eppTaskExec("UPDATE BCS_PO_RECEIPT_DETAILS SET REALISED_QTY = NVL(REALISED_QTY, 0) + " . eppItemNumSql(':p_qty') . " WHERE ID = TO_NUMBER(:p_rid)", $rb);
            $left = round($left - $take, 3);
        }
        if ($left > 0) {
            eppAdiFail("Return {$ret}, lot {$lot}: the quantity is more than what is left to send back.");
        }
    }
    eppMgpStock('issue', $no, $site, $date);
}
