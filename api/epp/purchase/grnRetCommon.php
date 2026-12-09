<?php
/*
 * EPP > Purchase > Transaction > GRN Return (old grn_return.php; saved by grn_return_sv.php saveData / delItemDet /
 * sendAuth / auth). Returns a whole receipt (GRN) whose purchase voucher isn't made yet; a receipt with its voucher
 * made is returned by Purchase Return (pretCommon.php) instead, with a debit note.
 *
 *   BCS_PO_RECEIPT (TRAN_SER 'P-RET')  the return, as Purchase Return's: TRAN_ID (utility_proc.get_tranId(site, year,
 *                                      'GN')), TRAN_DATE, PURC_ORDER, TRAN_ID_REF (the GRN), SUPP_CODE / DC_NO / DC_DATE /
 *                                      TRAN_TYPE / CURR_CODE / EXCH_RATE / ITEM_SER / ANAL_CODE (the GRN's), REMARKS,
 *                                      AMOUNT / TAX / NET_AMT, STATUS N new / T pending / O authorized.
 *   BCS_PO_RECEIPT_DETAILS             every lot of the GRN, its full quantity, copied on save; TAX_AMT by
 *                                      utility_proc.get_tax('P-RET').
 *
 * Authorizing (task "grn_return"), as the old page: each lot moves from the approved to the rejected location
 * (store_bin_proc.trf_item_stock), the order line's DLV_QTY goes down, and grn_rcptoret(GRN, return) reverses the
 * GRN's posting.
 *
 * Not carried over from the old page:
 * - only receipts without a voucher, and not already on another return, can be picked (the old page listed every
 *   receipt, and its authorization silently did nothing for one with a voucher); authorizing re-checks it;
 * - the lots are copied from the chosen receipt only (the old page took the order's lots of the same items from every
 *   receipt), with the receipt's GL account; changing the receipt replaces them (the old page asked first, so does this);
 * - the date must be in the chosen year and not before the receipt date;
 * - sending checks the stock at the approved location covers the quantities;
 * - deleting an item removes only that lot's tax rows; rejecting keeps them (the old page deleted every tax row).
 */

require_once __DIR__ . "/pretCommon.php";

const EPP_GRT_PROC = 'grn_return.php';
const EPP_GRT_TASK = 'grn_return';

function eppGrtAccess(string $empCode, bool $needEdit = false): string
{
    return eppItemAccess($empCode, EPP_GRT_PROC, 'GRN Return', EPP_GRT_TASK, $needEdit);
}

/* A receipt that can be returned here: authorized, of the site, no voucher, not on another return (but $keep). */
const EPP_GRT_GRN_OK = "G.TRAN_SER = 'P-RCP' AND G.STATUS = 'C' AND G.SITE_CODE = :p_site
            AND G.INVOICE_NO IS NULL AND NVL(G.VOUCH_CREATED, 'N') <> 'Y'
            AND NOT EXISTS (SELECT 1 FROM BCS_PO_RECEIPT X WHERE X.TRAN_SER = 'P-RET' AND X.TRAN_ID_REF = G.TRAN_ID
                             AND X.TRAN_ID <> NVL(:p_keep, '-'))";

/* A GRN return: a P-RET (not QC-failed) against a receipt without a voucher. */
const EPP_GRT_IS_GRN_RET = "P.TRAN_SER = 'P-RET' AND NVL(P.RECIEPT_TYPE, '-') <> 'Q'
            AND EXISTS (SELECT 1 FROM BCS_PO_RECEIPT G WHERE G.TRAN_ID = P.TRAN_ID_REF AND G.INVOICE_NO IS NULL)";

/* ---------------------------------------------------------------- pickers */

/** Orders with a receipt that can be returned: [{value, label}]. $keepPo / $keepRet: the return's own. */
function eppGrtOrders(string $site, string $keepPo = '', string $keepRet = ''): array
{
    return eppPoOptions(
        "SELECT DISTINCT G.PURC_ORDER AS V, G.PURC_ORDER || ' - ' || G.SUPP_CODE || ' - ' || B.SUPP_NAME AS D
           FROM BCS_PO_RECEIPT G JOIN BCS_SUPPLIER B ON B.SUPP_CODE = G.SUPP_CODE
          WHERE (" . EPP_GRT_GRN_OK . ") OR (G.PURC_ORDER = :p_kpo AND G.SITE_CODE = :p_site)
          ORDER BY 1 DESC",
        [':p_site' => $site, ':p_keep' => $keepRet === '' ? null : $keepRet, ':p_kpo' => $keepPo === '' ? null : $keepPo]
    );
}

/** The order's receipts that can be returned: [{value, label, date}]. */
function eppGrtGrns(string $poNo, string $site, string $keepRet = ''): array
{
    return array_map(fn($r) => [
        'value' => trim((string)$r['TRAN_ID']),
        'label' => trim((string)$r['TRAN_ID']) . ' (' . date('d-M-Y', strtotime((string)$r['DT'])) . ')',
        'date'  => (string)$r['DT'],
    ], multiRec(
        "SELECT G.TRAN_ID, TO_CHAR(G.TRAN_DATE, 'YYYY-MM-DD') AS DT FROM BCS_PO_RECEIPT G
          WHERE G.PURC_ORDER = :p_po AND " . EPP_GRT_GRN_OK . "
          ORDER BY G.TRAN_ID DESC",
        [':p_po' => $poNo, ':p_site' => $site, ':p_keep' => $keepRet === '' ? null : $keepRet]
    ) ?: []);
}

/** The site's GRN returns of the year for the picker: [{value, label}]. */
function eppGrtList(string $site): array
{
    [, $fr, $to] = eppPoYear();
    if ($fr === '' || $to === '') {
        return [];
    }
    return eppPoOptions(
        "SELECT P.TRAN_ID AS V, P.TRAN_ID || ' - ' || P.PURC_ORDER || ', ' || S.SUPP_CODE || ' - ' || S.SUPP_NAME AS D
           FROM BCS_PO_RECEIPT P JOIN BCS_SUPPLIER S ON S.SUPP_CODE = P.SUPP_CODE
          WHERE " . EPP_GRT_IS_GRN_RET . " AND P.SITE_CODE = :p_site
            AND P.TRAN_DATE BETWEEN TO_DATE(:p_fr, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD')
          ORDER BY P.TRAN_ID DESC",
        [':p_site' => $site, ':p_fr' => $fr, ':p_to' => $to]
    );
}

/** The site's GRN returns of a month: as eppPrtMonth. */
function eppGrtMonth(string $site, string $month): array
{
    return array_map(fn($r) => [
        'tranId'     => trim((string)$r['TRAN_ID']),
        'date'       => (string)$r['DT'],
        'poNo'       => trim((string)$r['PURC_ORDER']),
        'grnNo'      => trim((string)$r['TRAN_ID_REF']),
        'supplier'   => trim((string)$r['SUPP_NAME']),
        'remarks'    => trim((string)$r['REMARKS']),
        'total'      => eppPoNumText($r['NET_AMT']),
        'status'     => trim((string)$r['STATUS']),
        'statusText' => EPP_PRT_STATUS[trim((string)$r['STATUS'])] ?? trim((string)$r['STATUS']),
    ], multiRec(
        "SELECT P.TRAN_ID, TO_CHAR(P.TRAN_DATE, 'YYYY-MM-DD') AS DT, P.PURC_ORDER, P.TRAN_ID_REF, S.SUPP_NAME, P.REMARKS,
                TO_CHAR(NVL(P.NET_AMT, 0)) AS NET_AMT, P.STATUS
           FROM BCS_PO_RECEIPT P LEFT JOIN BCS_SUPPLIER S ON S.SUPP_CODE = P.SUPP_CODE
          WHERE " . EPP_GRT_IS_GRN_RET . " AND P.SITE_CODE = :p_site AND TO_CHAR(P.TRAN_DATE, 'YYYY-MM') = :p_mon
          ORDER BY P.TRAN_DATE DESC, P.TRAN_ID DESC",
        [':p_site' => $site, ':p_mon' => $month]
    ) ?: []);
}

/* ---------------------------------------------------------------- the return */

/** The return (Purchase Return's row) if it is a GRN return, else null. */
function eppGrtRow(string $tranId): ?array
{
    $r = eppPrtRow($tranId);
    if (!$r || trim((string)$r['RECIEPT_TYPE']) === 'Q' || trim((string)$r['INVOICE_NO']) !== '') {
        return null;
    }
    return $r;
}

/** The return, New, of this site (else stops). */
function eppGrtEditable(string $tranId, string $site): array
{
    $r = $tranId === '' ? null : eppGrtRow($tranId);
    if (!$r || trim((string)$r['SITE_CODE']) !== $site) {
        apiResponse(false, "GRN return {$tranId} wasn't found for the chosen company.", null, 404);
    }
    if ($r['STATUS'] !== 'N') {
        $what = EPP_PRT_STATUS[$r['STATUS']] ?? $r['STATUS'];
        apiResponse(false, "This return is {$what}; it can't be changed.", null, 409);
    }
    return $r;
}

/** Replaces the return's lots with every lot of its GRN (full quantity) and their tax. Returns the item that failed, or null. */
function eppGrtCopyLots(string $tranId, string $grnNo, string $poNo, string $dateIso, string $empCode): ?string
{
    $num = fn($x) => eppItemNumSql($x);
    $b = [':p_id' => $tranId];
    eppTaskExec("DELETE FROM BCS_TAX_TRAN WHERE TRAN_ID = :p_id", $b);
    $b = [':p_id' => $tranId];
    eppTaskExec("DELETE FROM BCS_PO_RECEIPT_DETAILS WHERE TRAN_ID = :p_id", $b);
    $lots = multiRec(
        "SELECT D.ITEM_CODE, TO_CHAR(D.QUANTITY) AS QTY, TO_CHAR(D.RATE) AS RATE, TO_CHAR(D.RATE_CLG) AS CLG,
                NVL(D.LOT_NO, D.BATCH_NO) AS LOT, D.BATCH_NO, D.UNIT, TO_CHAR(D.MFG_DATE, 'YYYY-MM-DD') AS MFG,
                TO_CHAR(D.EXPIRY_DATE, 'YYYY-MM-DD') AS EXP, D.TAX_CLASS, D.TAX_CHAP, D.TAX_ENV, TO_CHAR(D.NO_ART) AS NO_ART,
                TO_CHAR(D.ADDITIONAL_COST) AS FRT, D.REMARKS, D.ACCT_CODE_DR, D.CCTR_CODE_DR
           FROM BCS_PO_RECEIPT_DETAILS D
          WHERE D.TRAN_ID = :p_g AND NVL(D.QUANTITY, 0) > 0
          ORDER BY D.ID",
        [':p_g' => $grnNo]
    ) ?: [];
    foreach ($lots as $l) {
        $item = trim((string)$l['ITEM_CODE']);
        $qty = eppPoNumText($l['QTY']);
        $rate = eppPoNumText($l['RATE']) ?: '0';
        $ib = [
            ':p_id' => $tranId, ':p_item' => $item, ':p_po' => $poNo, ':p_qty' => $qty, ':p_rate' => $rate,
            ':p_clg' => eppPoNumText($l['CLG']) ?: null, ':p_amt' => (string)round((float)$qty * (float)$rate, 2),
            ':p_lot' => trim((string)$l['LOT']) ?: null, ':p_batch' => $l['BATCH_NO'], ':p_unit' => $l['UNIT'],
            ':p_mfg' => (string)$l['MFG'] ?: null, ':p_exp' => (string)$l['EXP'] ?: null,
            ':p_class' => $l['TAX_CLASS'], ':p_chap' => $l['TAX_CHAP'], ':p_env' => $l['TAX_ENV'],
            ':p_art' => eppPoNumText($l['NO_ART']) ?: null, ':p_frt' => eppPoNumText($l['FRT']) ?: null, ':p_rem' => $l['REMARKS'],
            ':p_acct' => $l['ACCT_CODE_DR'], ':p_cctr' => $l['CCTR_CODE_DR'], ':o_id' => '',
        ];
        eppTaskExec(
            "INSERT INTO BCS_PO_RECEIPT_DETAILS (TRAN_ID, ITEM_CODE, PURC_ORDER, QUANTITY, RATE, RATE_CLG, AMOUNT, TAX_AMT, NET_AMT, LOT_NO,
                                                 BATCH_NO, UNIT, MFG_DATE, EXPIRY_DATE, TAX_CLASS, TAX_CHAP, TAX_ENV, NO_ART,
                                                 ADDITIONAL_COST, REMARKS, ACCT_CODE_DR, CCTR_CODE_DR, STATUS)
             VALUES (:p_id, :p_item, :p_po, {$num(':p_qty')}, {$num(':p_rate')}, {$num(':p_clg')}, {$num(':p_amt')}, 0, 0, :p_lot,
                     :p_batch, :p_unit, TO_DATE(:p_mfg, 'YYYY-MM-DD'), TO_DATE(:p_exp, 'YYYY-MM-DD'), :p_class, :p_chap, :p_env,
                     {$num(':p_art')}, {$num(':p_frt')}, :p_rem, :p_acct, :p_cctr, 'N')
             RETURNING TO_CHAR(ID) INTO :o_id",
            $ib,
            [':o_id']
        );
        $detId = (string)$ib[':o_id'];
        $rate3 = number_format((float)$rate, 3, '.', '');
        $res = eppPurPlsql(
            "DECLARE vtax NUMBER; vamt NUMBER; vedit VARCHAR2(10); vret NUMBER;
             BEGIN
               utility_proc.get_tax(:p_id, TO_DATE(:p_date, 'YYYY-MM-DD'), :p_item, 'P-RET', :p_chap, :p_class, :p_env,
                                    {$num(':p_qty')}, {$num(':p_rate')}, {$num(':p_clg')}, :p_user, :p_det, vtax, vamt, vedit, vret);
               :o_ret := TO_CHAR(vret);
               :o_tax := TO_CHAR(NVL(vtax, 0), 'TM9', 'NLS_NUMERIC_CHARACTERS=''.,''');
             END;",
            [
                ':p_id' => $tranId, ':p_date' => $dateIso, ':p_item' => $item, ':p_chap' => $l['TAX_CHAP'],
                ':p_class' => $l['TAX_CLASS'], ':p_env' => $l['TAX_ENV'], ':p_qty' => $qty, ':p_rate' => $rate3,
                ':p_clg' => $rate, ':p_user' => mb_substr(mb_strtoupper($empCode), 0, 10), ':p_det' => $detId,
            ],
            [':o_ret', ':o_tax']
        );
        if ((string)$res[':o_ret'] === '-1') {
            return $item;
        }
        $tax = eppPoNumText($res[':o_tax']) ?: '0';
        $ub = [':p_tax' => $tax, ':p_net' => (string)round((float)$qty * (float)$rate3 + (float)$tax, 2), ':p_det' => $detId];
        eppTaskExec("UPDATE BCS_PO_RECEIPT_DETAILS SET TAX_AMT = {$num(':p_tax')}, NET_AMT = {$num(':p_net')} WHERE ID = TO_NUMBER(:p_det)", $ub);
    }
    eppPrtUpdateTotals($tranId);
    return null;
}

/** Per item: [quantity on the return, stock at the approved location (null: couldn't be read)]. */
function eppGrtStockCheck(string $tranId, string $site): array
{
    $out = [];
    foreach (multiRec(
        "SELECT ITEM_CODE, TO_CHAR(SUM(QUANTITY)) AS QTY FROM BCS_PO_RECEIPT_DETAILS WHERE TRAN_ID = :p_id GROUP BY ITEM_CODE",
        [':p_id' => $tranId]
    ) ?: [] as $x) {
        $item = trim((string)$x['ITEM_CODE']);
        $out[$item] = [eppPoNumText($x['QTY']), eppPrtStock($item, $site)];
    }
    return $out;
}

/** { ret, lines, grns } or null. Lines carry `stock` (the item's, at the approved location) while New. */
function eppGrtLoad(string $tranId, string $site): ?array
{
    $r = eppGrtRow($tranId);
    if (!$r) {
        return null;
    }
    $editable = $r['STATUS'] === 'N';
    $lines = eppPrtLines($r);
    if ($editable) {
        $stock = [];
        foreach ($lines as &$l) {
            $stock[$l['itemCode']] ??= eppPrtStock($l['itemCode'], $site) ?? '';
            $l['stock'] = $stock[$l['itemCode']];
        }
        unset($l);
    }
    $tranId = trim((string)$r['TRAN_ID']);
    return [
        'ret' => [
            'tranId'     => $tranId,
            'tranDate'   => (string)$r['TRAN_ISO'],
            'poNo'       => trim((string)$r['PURC_ORDER']),
            'grnNo'      => trim((string)$r['TRAN_ID_REF']),
            'grnDate'    => (string)$r['GRN_ISO'],
            'suppName'   => trim((string)$r['SUPP_NAME']),
            'site'       => trim((string)$r['SITE_CODE']),
            'remarks'    => trim((string)$r['REMARKS']),
            'status'     => $r['STATUS'],
            'statusText' => EPP_PRT_STATUS[$r['STATUS']] ?? $r['STATUS'],
            'amount'     => eppPoNumText($r['AMOUNT']),
            'taxAmt'     => eppPoNumText($r['TAX']),
            'total'      => eppPoNumText($r['NET_AMT']),
        ],
        'lines' => $lines,
        'grns'  => $editable ? eppGrtGrns(trim((string)$r['PURC_ORDER']), $site, $tranId) : [],
    ];
}

/* ---------------------------------------------------------------- authorization */

function eppGrtCheckDecide(string $tranId): void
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
}

/**
 * The "grn_return" task was decided (tasks/decideEppTask.php, inside its transaction). Reject: back to New.
 * Authorize: see the top of this file.
 */
function eppGrtDecided(string $tranId, string $decision, string $empCode): void
{
    $by = mb_substr(mb_strtoupper($empCode), 0, 10);
    if ($decision !== 'C') {
        $b = [':p_id' => $tranId];
        eppTaskExec("UPDATE BCS_PO_RECEIPT SET STATUS = 'N' WHERE TRAN_ID = :p_id AND STATUS = 'T'", $b);
        return;
    }
    $site = eppTaskSite();
    eppPrtLock($tranId);
    $r = eppPrtRow($tranId);
    $grnNo = trim((string)($r['TRAN_ID_REF'] ?? ''));
    if (!$r || $r['GRN_ISO'] === null || (string)$r['GRN_ISO'] === '') {
        eppPrtFail("The receipt of this return wasn't found.");
    }
    if (trim((string)$r['INVOICE_NO']) !== '' || $r['VOUCH_CREATED'] === 'Y') {
        eppPrtFail("The purchase voucher of receipt {$grnNo} has been made; please return it by Purchase Return instead.");
    }
    $b = [':p_id' => $tranId, ':p_by' => $by];
    eppTaskExec(
        "UPDATE BCS_PO_RECEIPT SET STATUS = 'O', CONFIRMED = 'Y', CONF_DATE = SYSDATE, EMP_CODE_APRV = :p_by
          WHERE TRAN_ID = :p_id AND STATUS = 'T'",
        $b
    );
    $dateIso = (string)$r['TRAN_ISO'];
    $poNo = trim((string)$r['PURC_ORDER']);
    $num = fn($x) => eppItemNumSql($x);
    foreach (multiRec(
        "SELECT ITEM_CODE, TO_CHAR(QUANTITY) AS QTY, TO_CHAR(RATE) AS RATE, NVL(LOT_NO, BATCH_NO) AS LOT,
                TO_CHAR(MFG_DATE, 'YYYY-MM-DD') AS MFG, TO_CHAR(EXPIRY_DATE, 'YYYY-MM-DD') AS EXP
           FROM BCS_PO_RECEIPT_DETAILS WHERE TRAN_ID = :p_id ORDER BY ID",
        [':p_id' => $tranId]
    ) ?: [] as $l) {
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
    // Reverses the GRN's posting (as the old page).
    $res = eppPurPlsql(
        "DECLARE vval NUMBER; vstr VARCHAR2(4000);
         BEGIN
           grn_rcptoret(:p_grn, :p_id, vval, vstr);
           :o_val := TO_CHAR(vval);
           :o_str := SUBSTR(vstr, 1, 50);
         END;",
        [':p_grn' => $grnNo, ':p_id' => $tranId],
        [':o_val', ':o_str']
    );
    if ((string)$res[':o_val'] === '-1') {
        $why = trim((string)$res[':o_str']);
        eppPrtFail("Unable to reverse receipt {$grnNo}" . ($why !== '' ? " ({$why})" : '') . ".");
    }
}
