<?php
/*
 * Purchase Return: add a lot to return.
 * Request:  POST { tranId, itemCode, lotNo, quantity }
 * Response: as getPoReturn.php's { ret, lines, grns, lots }
 * The quantity can't go over what is left of the GRN lot (received - returned) or the stock at the approved location.
 * Rate / tax / batch / dates come from the GRN lot; tax by utility_proc.get_tax('P-RET').
 */

require_once __DIR__ . "/pretCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppPrtAccess($empCode, true);
    $site = eppPoSite();
    $tranId = mb_strtoupper(trim((string)($data['tranId'] ?? '')));
    $r = eppPrtEditable($tranId, $site);
    $item = mb_strtoupper(trim((string)($data['itemCode'] ?? '')));
    $lotNo = trim((string)($data['lotNo'] ?? ''));
    $qty = eppPoNum($data['quantity'] ?? '', 3, true);
    $grnNo = trim((string)$r['TRAN_ID_REF']);

    $lot = null;
    foreach (eppPrtGrnLots($grnNo, $tranId) as $l) {
        if ($l['itemCode'] === $item && $l['lotNo'] === $lotNo) {
            $lot = $l;
        }
    }
    $errors = [];
    if ($item === '') {
        $errors['itemCode'] = "Please select the item.";
    } elseif ($lotNo === '') {
        $errors['lotNo'] = "Please select the lot.";
    } elseif (!$lot) {
        $errors['lotNo'] = "Lot {$lotNo} of {$item} isn't on receipt {$grnNo}, or is already on this return.";
    }
    if ($qty === '') {
        $errors['quantity'] = "Please enter a quantity above 0 (up to 3 decimals).";
    } elseif ($lot) {
        $left = round((float)$lot['rcvQty'] - (float)$lot['retQty'], 3);
        $stock = eppPrtStock($item, $site);
        if ((float)$qty > $left + 0.0005) {
            $errors['quantity'] = "At most {$left} can be returned (received {$lot['rcvQty']}, already returned {$lot['retQty']}).";
        } elseif ($stock !== null && (float)$qty > (float)$stock + 0.0005) {
            $errors['quantity'] = "The stock at the approved location is only {$stock}.";
        }
    }
    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }

    $det = multiRec(
        "SELECT D.*, TO_CHAR(D.RATE) AS RATE_T, TO_CHAR(D.MFG_DATE, 'YYYY-MM-DD') AS MFG, TO_CHAR(D.EXPIRY_DATE, 'YYYY-MM-DD') AS EXP,
                TO_CHAR(D.NO_ART) AS NO_ART_T, TO_CHAR(D.ADDITIONAL_COST) AS FRT
           FROM BCS_PO_RECEIPT_DETAILS D
          WHERE D.TRAN_ID = :p_g AND D.ITEM_CODE = :p_item AND NVL(D.LOT_NO, D.BATCH_NO) = :p_lot AND ROWNUM = 1",
        [':p_g' => $grnNo, ':p_item' => $item, ':p_lot' => $lotNo]
    )[0];
    $clg = multiRec(
        "SELECT TO_CHAR(A.RATE) AS R FROM BCS_PRICE_LIST_DETAILS A JOIN BCS_PRICE_LIST B ON B.PRICE_LIST = A.PRICE_LIST
          WHERE TRUNC(SYSDATE) BETWEEN A.EFF_FROM AND A.EFF_TO AND A.ITEM_CODE = :p_item AND :p_lot BETWEEN A.LOT_NO_FROM AND A.LOT_NO_TO
            AND A.PRICE_LIST = (SELECT PRICE_LIST_CLG FROM BCS_PURCHASE_ORDER WHERE PURC_ORDER = :p_po) AND ROWNUM = 1",
        [':p_item' => $item, ':p_lot' => $lotNo, ':p_po' => trim((string)$r['PURC_ORDER'])]
    )[0]['R'] ?? null;
    $rate = number_format((float)$det['RATE_T'], 3, '.', '');
    $num = fn($x) => eppItemNumSql($x);

    eppPrtLock($tranId);
    $b = [
        ':p_id' => $tranId, ':p_item' => $item, ':p_po' => trim((string)$r['PURC_ORDER']), ':p_qty' => $qty,
        ':p_rate' => eppPoNumText($det['RATE_T']), ':p_clg' => $clg === null ? null : eppPoNumText($clg), ':p_lot' => $lotNo,
        ':p_batch' => $det['BATCH_NO'], ':p_mfg' => (string)$det['MFG'] ?: null, ':p_exp' => (string)$det['EXP'] ?: null,
        ':p_class' => $det['TAX_CLASS'], ':p_chap' => $det['TAX_CHAP'], ':p_env' => $det['TAX_ENV'],
        ':p_art' => eppPoNumText($det['NO_ART_T']) ?: null, ':p_frt' => eppPoNumText($det['FRT']) ?: null, ':p_rem' => $det['REMARKS'],
        ':p_unit' => $det['UNIT'], ':o_id' => '',
    ];
    eppTaskExec(
        "INSERT INTO BCS_PO_RECEIPT_DETAILS (TRAN_ID, ITEM_CODE, PURC_ORDER, QUANTITY, RATE, RATE_CLG, TAX_AMT, NET_AMT, LOT_NO, BATCH_NO,
                                             MFG_DATE, EXPIRY_DATE, TAX_CLASS, TAX_CHAP, TAX_ENV, NO_ART, ADDITIONAL_COST, REMARKS, UNIT)
         VALUES (:p_id, :p_item, :p_po, {$num(':p_qty')}, {$num(':p_rate')}, {$num(':p_clg')}, 0, 0, :p_lot, :p_batch,
                 TO_DATE(:p_mfg, 'YYYY-MM-DD'), TO_DATE(:p_exp, 'YYYY-MM-DD'), :p_class, :p_chap, :p_env, {$num(':p_art')}, {$num(':p_frt')},
                 :p_rem, :p_unit)
         RETURNING TO_CHAR(ID) INTO :o_id",
        $b,
        [':o_id']
    );
    $detId = (string)$b[':o_id'];
    $res = eppPurPlsql(
        "DECLARE vtax NUMBER; vamt NUMBER; vedit VARCHAR2(10); vret NUMBER;
         BEGIN
           utility_proc.get_tax(:p_id, TO_DATE(:p_date, 'YYYY-MM-DD'), :p_item, 'P-RET', :p_chap, :p_class, :p_env,
                                {$num(':p_qty')}, {$num(':p_rate')}, {$num(':p_clg')}, :p_user, :p_det, vtax, vamt, vedit, vret);
           :o_ret := TO_CHAR(vret);
           :o_tax := TO_CHAR(NVL(vtax, 0), 'TM9', 'NLS_NUMERIC_CHARACTERS=''.,''');
         END;",
        [
            ':p_id' => $tranId, ':p_date' => (string)$r['TRAN_ISO'], ':p_item' => $item, ':p_chap' => $det['TAX_CHAP'],
            ':p_class' => $det['TAX_CLASS'], ':p_env' => $det['TAX_ENV'], ':p_qty' => $qty, ':p_rate' => $rate,
            ':p_clg' => eppPoNumText($det['RATE_T']), ':p_user' => mb_substr(mb_strtoupper($empCode), 0, 10), ':p_det' => $detId,
        ],
        [':o_ret', ':o_tax']
    );
    if ((string)$res[':o_ret'] === '-1') {
        oci_rollback($sql___func___con);
        apiResponse(false, "Unable to work out the tax for {$item}. Nothing was saved.", null, 400);
    }
    $tax = eppPoNumText($res[':o_tax']) ?: '0';
    $ub = [':p_tax' => $tax, ':p_net' => (string)round((float)$qty * (float)$rate + (float)$tax, 2), ':p_det' => $detId];
    eppTaskExec("UPDATE BCS_PO_RECEIPT_DETAILS SET TAX_AMT = {$num(':p_tax')}, NET_AMT = {$num(':p_net')} WHERE ID = TO_NUMBER(:p_det)", $ub);
    eppPrtUpdateTotals($tranId);
    oci_commit($sql___func___con);

    apiResponse(true, "Item {$item} (lot {$lotNo}) added.", eppPrtLoad($tranId, $site));
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("savePoReturnLine: " . $e->getMessage());
    apiResponse(false, "Unable to add the item. Please try again.", null, 500);
}
