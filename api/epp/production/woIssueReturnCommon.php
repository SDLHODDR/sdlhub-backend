<?php
/*
 * EPP > Production > Transaction > WO Issue Return (old work_order_issue_return.php / work_order_sv.php saveReturn, saveReturnDet,
 * sendAuthRet, authRet): takes materials issued to a released work order back into stock, by lot and bin.
 *
 *   BCS_WORK_ORDER_ISSUE  shared with Work Order Issue (same 'WI' number series). A return: TRAN_TYPE 'R', OPERATION 1, TRAN_DATE the day
 *                         it was made, STATUS N new / T sent / A authorized, CONFIRMED N / Y, TASK_ID its "mat_wo_ret" task.
 *   BCS_WO_ISSUE_DETAILS  its lines: QUANTITY negative (the receipt's costing adds up QUANTITY x RATE), CONF_QTY positive, RATE the issue's.
 *
 * Flow, as the old page: choose a released work order that isn't fully received, enter the remark, tick the lots issued to it and enter
 * the quantity returned: at most what was issued less the other returns. Send For Authorization raises "mat_wo_ret" (no stock is
 * allocated). Authorizing posts the accounts (bcs_gentran.gentran 'W-IRTN': WIP to the inventory accounts), puts the stock in
 * (upd_stock_bal_recp 'W-IRTN') and takes the value off the rate of the order's lot in WIP; rejecting sets it back to New. The "iss_wo"
 * task isn't opened again ("No need to open" in the old code): issuing more then needs an adhoc request.
 *
 * Changed from the old page:
 * - only authorized issues can be returned (the old page also listed issues still waiting);
 * - the maximum is checked on the server too, on save and again on authorizing; a return can't be changed after it was sent;
 * - the stock goes back where it was issued from: the approved location, but the rejected one for the item of a reprocess order
 *   (the old page received that into approved stock);
 * - materials whose value the issue keeps out of the WIP rate (BOM EFF_COST 'N') don't lower it when they come back;
 * - the rejected task was saved as authorized ('C').
 */

require_once __DIR__ . "/woIssueCommon.php";

const EPP_WR_PROC = 'work_order_issue_return.php';
const EPP_WR_SCREEN = 'WO Issue Return';
const EPP_WR_AUTH = 'mat_wo_ret';
const EPP_WR_REF = 'W-IRTN';

/** 'edit' for users with the screen, 'view' for authorizers of the task; stops otherwise. */
function eppWrAccess(string $empCode, bool $needEdit = false): string
{
    return eppItemAccess($empCode, EPP_WR_PROC, EPP_WR_SCREEN, EPP_WR_AUTH, $needEdit);
}

/** The site's orders materials can be returned from: released, not fully received, with an authorized issue. $no: only this one. */
function eppWrOrders(string $site, string $no = ''): array
{
    return array_map(fn($r) => [
        'value' => eppWoTrim($r['WORK_ORDER']),
        'label' => eppWoTrim($r['WORK_ORDER']) . ' - ' . eppWoTrim($r['BOM_CODE']) . ' - ' . eppWoTrim($r['DESCR']),
    ], multiRec(
        "SELECT W.WORK_ORDER, W.BOM_CODE, (SELECT MAX(B.DESCR) FROM BCS_BOM B WHERE B.BOM_CODE = W.BOM_CODE) AS DESCR
           FROM BCS_WORK_ORDER W
          WHERE W.SITE_CODE = :p_site AND W.STATUS = 'R'" . ($no !== '' ? " AND W.WORK_ORDER = :p_no" : '') . "
            AND EXISTS (SELECT 1 FROM BCS_WORK_ORDER_ISSUE I WHERE I.WORK_ORDER = W.WORK_ORDER AND I.TRAN_TYPE = 'I' AND I.CONFIRMED = 'Y')
            AND W.QUANTITY <> (SELECT NVL(SUM(R.QUANTITY), 0) FROM BCS_WO_RECEIPT R WHERE R.WORK_ORDER = W.WORK_ORDER)
          ORDER BY W.WORK_ORDER DESC",
        [':p_site' => $site] + ($no !== '' ? [':p_no' => $no] : [])
    ) ?: []);
}

/** A return's row (TRAN_TYPE 'R'), or null. */
function eppWrById(string $id): ?array
{
    $r = eppWiById($id);
    return $r && eppWoTrim($r['TRAN_TYPE']) === 'R' ? $r : null;
}

/**
 * What was issued to the order, by item + lot + bin: key => { itemCode, descr, unit, lot, bin, loc, rate, mfgDate, expDate, issued,
 * returned (the other returns, sent or not), max }. A lot issued at different rates returns at their average.
 */
function eppWrIssued(string $no, string $site, string $exceptId): array
{
    $last = fn($col) => "(SELECT TO_CHAR(MAX(B.{$col}) KEEP (DENSE_RANK LAST ORDER BY B.ASON_DATE), 'YYYY-MM-DD') FROM BCS_STOCK_BALANCE B
                           WHERE B.ITEM_CODE = X.ITEM_CODE AND B.LOT_NO = X.LOT_NO AND B.SITE_CODE = :p_site)";
    $rows = multiRec(
        "SELECT X.ITEM_CODE, X.LOT_NO, X.BIN, X.LOC, " . eppWoNum('X.QTY') . " AS QTY, " . eppWoNum('X.RATE') . " AS RATE, " . eppWoNum('X.BACK') . " AS BACK,
                (SELECT MAX(M.DESCR) FROM BCS_ITEM M WHERE M.ITEM_CODE = X.ITEM_CODE) AS DESCR,
                (SELECT MAX(S.UNIT) FROM BCS_SITE_ITEMS S WHERE S.ITEM_CODE = X.ITEM_CODE AND S.SITE_CODE = :p_site) AS UNIT,
                {$last('MFG_DATE')} AS MFG, {$last('EXP_DATE')} AS EXPD
           FROM (SELECT D.ITEM_CODE, D.LOT_NO, NVL(D.BIN_NO, 'NA') AS BIN,
                        MAX(CASE WHEN I.TRAN_TYPE = 'I' THEN D.LOC_CODE END) AS LOC,
                        SUM(CASE WHEN I.TRAN_TYPE = 'I' THEN D.CONF_QTY ELSE 0 END) AS QTY,
                        SUM(CASE WHEN I.TRAN_TYPE = 'R' THEN ABS(D.CONF_QTY) ELSE 0 END) AS BACK,
                        CASE WHEN MIN(CASE WHEN I.TRAN_TYPE = 'I' THEN NVL(D.RATE, 0) END) = MAX(CASE WHEN I.TRAN_TYPE = 'I' THEN NVL(D.RATE, 0) END)
                             THEN MIN(CASE WHEN I.TRAN_TYPE = 'I' THEN NVL(D.RATE, 0) END)
                             ELSE ROUND(SUM(CASE WHEN I.TRAN_TYPE = 'I' THEN D.CONF_QTY * NVL(D.RATE, 0) ELSE 0 END)
                                        / NULLIF(SUM(CASE WHEN I.TRAN_TYPE = 'I' THEN D.CONF_QTY ELSE 0 END), 0), 3) END AS RATE
                   FROM BCS_WO_ISSUE_DETAILS D JOIN BCS_WORK_ORDER_ISSUE I ON I.TRAN_ID = D.TRAN_ID
                  WHERE I.WORK_ORDER = :p_no
                    AND ((I.TRAN_TYPE = 'I' AND I.CONFIRMED = 'Y') OR (I.TRAN_TYPE = 'R' AND I.TRAN_ID <> NVL(:p_id, '-')))
                  GROUP BY D.ITEM_CODE, D.LOT_NO, NVL(D.BIN_NO, 'NA')) X
          WHERE X.QTY > 0
          ORDER BY X.ITEM_CODE, X.LOT_NO, X.BIN",
        [':p_no' => $no, ':p_site' => $site, ':p_id' => $exceptId === '' ? null : $exceptId]
    ) ?: [];
    $out = [];
    foreach ($rows as $r) {
        $item = eppWoTrim($r['ITEM_CODE']);
        $qty = round((float)eppPoNumText($r['QTY']), 3);
        $back = round((float)eppPoNumText($r['BACK']), 3);
        $out[eppWiKey($item, eppWoTrim($r['LOT_NO']), eppWoTrim($r['BIN']))] = [
            'itemCode' => $item, 'descr' => eppWoTrim($r['DESCR']), 'unit' => eppWoTrim($r['UNIT']), 'lot' => eppWoTrim($r['LOT_NO']), 'bin' => eppWoTrim($r['BIN']),
            'loc' => eppWoTrim($r['LOC']), 'rate' => eppPoNumText($r['RATE']) ?: '0', 'mfgDate' => (string)($r['MFG'] ?? ''), 'expDate' => (string)($r['EXPD'] ?? ''),
            'issued' => eppWoQ3((string)$qty), 'returned' => eppWoQ3((string)$back), 'max' => eppWoQ3((string)max(0.0, round($qty - $back, 3))),
        ];
    }
    return $out;
}

/**
 * What the screen shows: { canEdit, order: { workOrder, itemName }, ret|null: { returnNo, date, remarks, status, statusText },
 * items: [{ itemCode, descr, unit, lots: [{ key, lot, bin, mfgDate, expDate, rate, issued, returned, max, quantity }] }] }.
 * Not editable: only the return's own lots.
 */
function eppWrView(array $wo, ?array $ret, bool $edit): array
{
    $site = eppWoTrim($wo['SITE_CODE']);
    $st = $ret ? eppWiStatus($ret) : 'N';
    $canEdit = $edit && $st === 'N' && $site === eppTaskSite();
    $id = $ret ? eppWoTrim($ret['TRAN_ID']) : '';
    $own = [];
    foreach ($id !== '' ? eppWiLines($id, $site) : [] as $l) {
        $own[eppWiKey($l['itemCode'], $l['lot'], $l['bin'])] = $l;
    }
    $issued = eppWrIssued(eppWoTrim($wo['WORK_ORDER']), $site, $id);
    $name = fn($code) => eppWoTrim(multiRec("SELECT DESCR FROM BCS_ITEM WHERE ITEM_CODE = :p_i", [':p_i' => $code])[0]['DESCR'] ?? '');
    foreach ($own as $key => $l) {
        // A lot saved by the old page from an issue that isn't authorized: shown, but nothing of it can be returned.
        $issued[$key] ??= ['itemCode' => $l['itemCode'], 'descr' => $name($l['itemCode']), 'unit' => '', 'lot' => $l['lot'], 'bin' => $l['bin'],
            'rate' => $l['rate'], 'mfgDate' => $l['mfgDate'], 'expDate' => $l['expDate'], 'issued' => '0.000', 'returned' => '0.000', 'max' => '0.000'];
    }
    ksort($issued, SORT_STRING);
    $items = [];
    foreach ($issued as $key => $l) {
        if (!$canEdit && !isset($own[$key])) {
            continue;
        }
        $items[$l['itemCode']] ??= ['itemCode' => $l['itemCode'], 'descr' => $l['descr'], 'unit' => $l['unit'], 'lots' => []];
        $items[$l['itemCode']]['lots'][] = [
            'key' => (string)$key, 'lot' => $l['lot'], 'bin' => $l['bin'], 'mfgDate' => $l['mfgDate'], 'expDate' => $l['expDate'], 'rate' => $l['rate'],
            'issued' => $l['issued'], 'returned' => $l['returned'], 'max' => $l['max'], 'quantity' => $own[$key]['quantity'] ?? '',
        ];
    }
    $item = eppWoTrim($wo['ITEM_CODE']);
    return [
        'canEdit' => $canEdit,
        'order'   => ['workOrder' => eppWoTrim($wo['WORK_ORDER']), 'itemName' => "{$item} - " . $name($item)],
        'ret'     => $ret ? ['returnNo' => $id, 'date' => (string)$ret['DT'], 'remarks' => eppWoTrim($ret['REMARKS']), 'status' => $st, 'statusText' => EPP_WI_STATUS[$st]] : null,
        'items'   => array_values($items),
    ];
}

/* ---------- the "mat_wo_ret" task ---------- */

/** Stops unless the return can be decided now. Returns { ret, wo, lines } for eppWrDecided. */
function eppWrCheckDecide(string $id, string $decision): array
{
    $r = eppWrById($id);
    $wo = $r ? eppWoRow(eppWoTrim($r['WORK_ORDER'])) : null;
    if (!$r || !$wo) {
        apiResponse(false, "This return or its work order no longer exists.", null, 404);
    }
    $st = eppWiStatus($r);
    if ($st !== 'T') {
        apiResponse(false, "This return is " . EPP_WI_STATUS[$st] . ", not pending authorization.", null, 409);
    }
    $site = eppWoTrim($r['SITE_CODE']);
    if ($site !== eppTaskSite()) {
        apiResponse(false, "This return belongs to {$site}. Please choose that company to authorize it.", null, 400);
    }
    $lines = eppWiLines($id, $site);
    if ($decision === 'C' && !$lines) {
        apiResponse(false, "This return has no materials.", null, 400);
    }
    return ['ret' => $r, 'wo' => $wo, 'lines' => $lines];
}

/** The "mat_wo_ret" task was decided (see the top of this file). $c: from eppWrCheckDecide. Runs in the caller's transaction. */
function eppWrDecided(string $id, string $decision, array $c, string $empCode): void
{
    $b = [':p_id' => $id];
    if ($decision !== 'C') {
        eppTaskExec("UPDATE BCS_WORK_ORDER_ISSUE SET STATUS = 'N' WHERE TRAN_ID = :p_id", $b);
        return;
    }
    $wo = $c['wo'];
    $no = eppWoTrim($wo['WORK_ORDER']);
    $site = eppWoTrim($c['ret']['SITE_CODE']);
    $date = (string)$c['ret']['DT'];

    // One user at a time on the order's issues and returns, so the limits below hold.
    $lb = [':p_no' => $no];
    eppTaskExec("UPDATE BCS_WORK_ORDER SET WORK_ORDER = WORK_ORDER WHERE WORK_ORDER = :p_no", $lb);
    $issued = eppWrIssued($no, $site, $id);
    $total = [];
    foreach ($c['lines'] as $l) {
        $key = eppWiKey($l['itemCode'], $l['lot'], $l['bin']);
        $total[$key] = round(($total[$key] ?? 0.0) + (float)$l['quantity'], 3);
        if ($total[$key] > (float)($issued[$key]['max'] ?? 0)) {
            eppAdiFail("{$l['itemCode']} (lot {$l['lot']}, bin {$l['bin']}): only " . ($issued[$key]['max'] ?? '0.000') . " can be returned.");
        }
    }

    eppWiPost($id, $date, $site, eppWoTrim($wo['ITEM_CODE']), $c['lines'], $empCode, EPP_WR_REF);

    $num = fn($bind) => eppItemNumSql($bind);
    foreach ($c['lines'] as $l) {
        $from = $issued[eppWiKey($l['itemCode'], $l['lot'], $l['bin'])];
        // Returns saved by the old page have no location: where it was issued from.
        $loc = $l['loc'] !== '' ? $l['loc'] : $from['loc'];
        $k = eppWoTrim(eppPurPlsql(
            "BEGIN :o_k := TO_CHAR(store_bin_proc.upd_stock_bal_recp(TO_DATE(:p_date, 'YYYY-MM-DD'), :p_item, :p_site, :p_lot, :p_bin, {$num(':p_qty')}, :p_loc,
                 '" . EPP_WR_REF . "', :p_id, {$num(':p_rate')}, TO_DATE(:p_mfg, 'YYYY-MM-DD'), TO_DATE(:p_exp, 'YYYY-MM-DD'))); END;",
            [
                ':p_date' => $date, ':p_item' => $l['itemCode'], ':p_site' => $site, ':p_lot' => $l['lot'], ':p_bin' => $l['bin'], ':p_qty' => $l['quantity'],
                ':p_loc' => $loc === '' ? null : $loc, ':p_id' => $id, ':p_rate' => $l['rate'], ':p_mfg' => $from['mfgDate'] ?: null, ':p_exp' => $from['expDate'] ?: null,
            ],
            [':o_k']
        )[':o_k']);
        if (in_array($k, ['-1', '-8', '-9'], true)) {
            eppAdiFail("Unable to receive the stock of {$l['itemCode']} (lot {$l['lot']}, bin {$l['bin']}).");
        }
    }

    // Out of the order's WIP rate: what the issue had put in, so not the items that were issued as EFF_COST 'N' of the BOM (or their alternates).
    $value = (float)eppPoNumText(multiRec(
        "SELECT " . eppWoNum("ROUND(SUM(A.CONF_QTY * A.RATE), 3)") . " AS V
           FROM BCS_WO_ISSUE_DETAILS A
          WHERE A.TRAN_ID = :p_id
            AND NOT EXISTS (SELECT 1 FROM BCS_WORK_ORDER_ISSUE I JOIN BCS_WO_ISSUE_DETAILS D ON D.TRAN_ID = I.TRAN_ID
                              JOIN BCS_BOMDET N ON N.OPERATION = I.OPERATION
                             WHERE I.WORK_ORDER = :p_no AND I.TRAN_TYPE = 'I' AND I.CONFIRMED = 'Y' AND D.ITEM_CODE = A.ITEM_CODE AND D.LOT_NO = A.LOT_NO
                               AND N.BOM_CODE = :p_bom AND N.EFF_COST = 'N'
                               AND (N.ITEM_CODE = A.ITEM_CODE OR EXISTS (SELECT 1 FROM BCS_BOM_ALT T WHERE T.BOM_CODE = N.BOM_CODE AND T.ITEM_CODE = N.ITEM_CODE
                                                                            AND T.ITEM_CODE_ALT = A.ITEM_CODE)))",
        [':p_id' => $id, ':p_no' => $no, ':p_bom' => eppWoTrim($wo['BOM_CODE'])]
    )[0]['V'] ?? '');
    eppWiWipRate($wo, $value, -1);

    eppTaskExec("UPDATE BCS_WORK_ORDER_ISSUE SET CONFIRMED = 'Y', STATUS = 'A' WHERE TRAN_ID = :p_id", $b);
}
