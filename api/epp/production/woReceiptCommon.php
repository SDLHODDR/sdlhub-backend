<?php
/*
 * EPP > Production > Transaction > Work Order Receipt (old work_order_receipt.php / work_order_receipt_sv.php): receives what a
 * work order made (its item, or a by-product of its BOM) out of WIP into stock.
 *
 *   BCS_WO_RECEIPT  TRAN_ID (utility_proc.get_tranId(site, year, 'WR')), TRAN_DATE, DATE_START, SITE_CODE, WORK_ORDER, ITEM_CODE,
 *                   LOC_CODE (inspection when QC is needed, else approved), LOC_CODE_APRV, LOT_NO, QUANTITY, RATE, AMOUNT, UNIT,
 *                   REMARKS (the BOM), MFG_DATE, TRAN_TYPE F item / B by-product, QC_REQD, QC_REF (its QC order), TASK_ID (the
 *                   "rec_wo" task), CONFIRMED N new / T sent / Y received, CONF_BY, CONF_ON, FINAL_RCP Y on the final receipt.
 *
 * Flow, as the old page. Authorizing the last issue of an order raises "rec_wo" for its item and for each by-product (TRAN_CODE
 * the order, UDF_2 the item). From it: date, lot and quantity, the rate worked out (Save refuses a rate of 0):
 *   - the item: value of the materials issued (without the BOM's EFF_COST 'N' lines and their alternates) / the order's quantity;
 *   - a by-product: the average issue rate of those EFF_COST 'N' lines.
 * Save stops while the BMR has observations open, and for the item while a by-product isn't received. A new receipt's lot follows
 * WO_AUTO_LOT_NO (BCS_FINENT_PARAMS) and the site item (stock, QC, generate lot). Send For Authorization raises "conf_rec_wo"
 * (TRAN_CODE the receipt). From that task, Partial Receipt (the item only) or Final Receipt:
 *   - the lot: the QC order number when QC is needed and the lot isn't generated (auto lot on);
 *   - the stock: the item from the order's WIP lot to the receipt's lot (trf_item_stock 'W-RCP'), a by-product straight in
 *     (upd_stock_bal_recp); expiry from the shelf life (OPL: made on the first issue's date);
 *   - the item's receipt adds its quantity to the work order's QUANTITY (as the old page; the user chose to keep it);
 *   - a QC order (type M) and its "qc_order" task when QC is needed; the first receipt closes the order's IPQC tasks;
 *   - the accounts (bcs_gentran 'W-RCP': the item series' WIP account to the item's inventory account, quantity x rate);
 *   - Final also closes the "rec_wo" task, marks FINAL_RCP, and closes the work order once no receipt task of it is open.
 *
 * Changed from the old page:
 * - a receipt can be changed only while New; the conf task's receipt is checked against the task (the old one looked it up by date);
 * - the rate counts authorized issues only; the receipt's location is the received item's (the old one took the order's item's);
 * - Send asks for the lot unless the QC order gives it; the QC order and the stock get the lot the receipt ends with;
 * - Final closes the work order when the last receipt task closes (the old by-product final closed it before the item was received,
 *   and the item's final then never closed its own task);
 * - contract work orders (type S) can't be received here yet (their issues can't be authorized in the Hub either).
 */

require_once __DIR__ . "/woIssueCommon.php"; // eppWiPost and the work order helpers
require_once __DIR__ . "/../vendor/vendorCommon.php"; // eppVndSizes

const EPP_WRC_PROC = 'work_order_receipt.php';
const EPP_WRC_SCREEN = 'Work Order Receipt';
const EPP_WRC_TASK = 'rec_wo';
const EPP_WRC_CONF = 'conf_rec_wo';
const EPP_WRC_STATUS = ['N' => 'New', 'T' => 'Pending Receipt', 'Y' => 'Received'];

function eppWrcAccess(string $empCode, bool $needEdit = false): string
{
    $menu = multiRec(
        "SELECT 1 AS OK FROM BCS_USER_RIGHTS B
           JOIN BCS_PROFILE_MENU C ON C.PROFILE_ID = B.PROFILE_ID AND C.STATUS = 'A'
           JOIN BCS_SUBMENU F ON F.ID = C.SUB_MENU_ID AND F.STATUS = 'A'
          WHERE TRIM(B.USER_CODE) = :p_emp_code AND NVL(B.STATUS, 'A') = 'A' AND LOWER(TRIM(F.PROC)) LIKE :p_proc AND ROWNUM = 1",
        [':p_emp_code' => $empCode, ':p_proc' => EPP_WRC_PROC . '%']
    );
    if ($menu) {
        return 'edit';
    }
    if (!$needEdit) {
        foreach ([EPP_WRC_TASK, EPP_WRC_CONF] as $g) {
            $m = eppTaskMaster($g);
            if ($m && eppTaskHasProfile((string)$m['ID'], $empCode)) {
                return 'view';
            }
        }
    }
    apiResponse(false, $needEdit ? "You can't change the " . EPP_WRC_SCREEN . "." : "You don't have access to the " . EPP_WRC_SCREEN . ".", null, 403);
}

function eppWrcLotMax(): int
{
    $n = eppVndSizes(['BCS_WO_RECEIPT'])['BCS_WO_RECEIPT']['LOT_NO'] ?? 0;
    return is_int($n) && $n > 0 ? $n : 15;
}

/** The site item's settings for a receipt, or stops. */
function eppWrcSiteItem(string $item, string $site): array
{
    $r = multiRec(
        "SELECT A.ITEM_CODE, B.DESCR, A.ITEM_SER, A.UNIT, NVL(A.STK_OPT, 'N') AS STK, NVL(A.QC_REQD, 'N') AS QC, NVL(A.GENERATE_LOT_NO, 'N') AS GEN,
                " . eppWoNum('NVL(A.QC_LEAD_TIME, 0)') . " AS LEAD, " . eppWoNum('NVL(A.QTY_SAMPLE, B.QTY_SAMPLE)') . " AS SAMPLE,
                A.LOC_CODE_APRV, A.LOC_CODE_INSP, A.LOC_CODE_APRB, NVL(B.TRACK_SHELF_LIFE, 'N') AS TSL, " . eppWoNum('NVL(B.SHELF_LIFE, 0)') . " AS SHELF
           FROM BCS_SITE_ITEMS A JOIN BCS_ITEM B ON B.ITEM_CODE = A.ITEM_CODE
          WHERE A.ITEM_CODE = :p_item AND A.SITE_CODE = :p_site",
        [':p_item' => $item, ':p_site' => $site]
    )[0] ?? null;
    if (!$r) {
        eppAdiFail("{$item} isn't an item of {$site}.");
    }
    return $r;
}

/** WO_AUTO_LOT_NO of the site's finance entity: 'Y' or ''. */
function eppWrcAutoLot(string $site): string
{
    return eppWoTrim(multiRec(
        "SELECT MAX(P.PARAM_VALUE) AS V FROM BCS_FINENT_PARAMS P JOIN BCS_SITE S ON S.FIN_ENTITY = P.FIN_ENTITY
          WHERE S.SITE_CODE = :p_site AND P.PARAM_NAME = 'WO_AUTO_LOT_NO' AND P.STATUS = 'A'",
        [':p_site' => $site]
    )[0]['V'] ?? '') === 'Y' ? 'Y' : '';
}

/** Where a receipt goes: 'INSP' (QC needed), 'APRV', or '' (no stock kept). */
function eppWrcLocKind(array $si): string
{
    if ($si['STK'] !== 'Y') {
        return '';
    }
    return $si['QC'] === 'Y' ? 'INSP' : 'APRV';
}

function eppWrcLoc(array $si, string $kind): string
{
    return eppWoTrim(['INSP' => $si['LOC_CODE_INSP'] ?? '', 'APRV' => $si['LOC_CODE_APRV'] ?? '', 'WIP' => $si['LOC_CODE_APRB'] ?? ''][$kind] ?? '');
}

/** Whether the lot is given at the receipt (the QC order number): auto lot, stock, QC, lot not generated. */
function eppWrcLotFromQc(array $si, string $site): bool
{
    return eppWrcAutoLot($site) === 'Y' && $si['STK'] === 'Y' && $si['QC'] === 'Y' && $si['GEN'] !== 'Y';
}

/** The BOM's EFF_COST 'N' lines (item, operation), with their alternates, as SQL for "(item, operation) IN (...)". */
function eppWrcNoCostSql(): string
{
    return "SELECT ITEM_CODE, OPERATION FROM BCS_BOMDET WHERE BOM_CODE = :p_bom AND EFF_COST = 'N'
            UNION
            SELECT A.ITEM_CODE_ALT, D.OPERATION FROM BCS_BOM_ALT A JOIN BCS_BOMDET D ON D.BOM_CODE = A.BOM_CODE AND D.ITEM_CODE = A.ITEM_CODE
             WHERE A.BOM_CODE = :p_bom AND D.EFF_COST = 'N'";
}

/** The receipt rate (3 decimals): the item's issue value / the order's quantity, or a by-product's average issue rate. */
function eppWrcRate(array $wo, bool $byProduct): string
{
    $b = [':p_no' => eppWoTrim($wo['WORK_ORDER']), ':p_bom' => eppWoTrim($wo['BOM_CODE'])];
    $from = "FROM BCS_WO_ISSUE_DETAILS A JOIN BCS_WORK_ORDER_ISSUE B ON B.TRAN_ID = A.TRAN_ID
             WHERE B.WORK_ORDER = :p_no AND B.CONFIRMED = 'Y' AND (A.ITEM_CODE, B.OPERATION) " . ($byProduct ? 'IN' : 'NOT IN') . " (" . eppWrcNoCostSql() . ")";
    if ($byProduct) {
        $v = multiRec("SELECT " . eppWoNum('ROUND(AVG(A.RATE), 3)') . " AS R {$from}", $b)[0]['R'] ?? null;
        return number_format((float)eppPoNumText($v), 3, '.', '');
    }
    $amt = (float)eppPoNumText(multiRec("SELECT " . eppWoNum('ROUND(NVL(SUM(A.CONF_QTY * A.RATE), 0), 3)') . " AS A {$from}", $b)[0]['A'] ?? 0);
    $qty = (float)eppPoNumText($wo['QTY']);
    return number_format($qty > 0 ? $amt / $qty : 0, 3, '.', '');
}

/** Quantity of the item already received on the order (other receipts than $except). */
function eppWrcReceived(string $no, string $item, string $except = ''): string
{
    return eppPoNumText(multiRec(
        "SELECT " . eppWoNum('NVL(SUM(QUANTITY), 0)') . " AS Q FROM BCS_WO_RECEIPT
          WHERE WORK_ORDER = :p_no AND ITEM_CODE = :p_item AND TRAN_ID <> NVL(:p_ex, 'SDL')",
        [':p_no' => $no, ':p_item' => $item, ':p_ex' => $except === '' ? null : $except]
    )[0]['Q'] ?? '0') ?: '0';
}

function eppWrcRow(string $where, array $b): ?array
{
    return multiRec(
        "SELECT R.TRAN_ID, TO_CHAR(R.TRAN_DATE, 'YYYY-MM-DD') AS DT, R.WORK_ORDER, R.ITEM_CODE, R.SITE_CODE, R.LOT_NO, " . eppWoNum('R.QUANTITY') . " AS QTY,
                " . eppWoNum('R.RATE') . " AS RATE, " . eppWoNum('R.AMOUNT') . " AS AMT, R.UNIT, NVL(R.CONFIRMED, 'N') AS ST, R.TRAN_TYPE, R.QC_REF,
                R.FINAL_RCP, TO_CHAR(R.TASK_ID) AS TASK_ID
           FROM BCS_WO_RECEIPT R WHERE {$where}",
        $b
    )[0] ?? null;
}

/** The open receipt (New or sent) of the order's item, or null. */
function eppWrcOpenReceipt(string $no, string $item): ?array
{
    return eppWrcRow("R.WORK_ORDER = :p_no AND R.ITEM_CODE = :p_item AND NVL(R.CONFIRMED, 'N') <> 'Y' AND ROWNUM = 1", [':p_no' => $no, ':p_item' => $item]);
}

function eppWrcById(string $tranId): ?array
{
    return $tranId === '' ? null : eppWrcRow("R.TRAN_ID = :p_id", [':p_id' => $tranId]);
}

/** Whether $item is a by-product of the order's BOM. */
function eppWrcIsByProduct(array $wo, string $item): bool
{
    return (bool)multiRec(
        "SELECT 1 AS OK FROM BCS_BOM_BY WHERE BOM_CODE = :p_bom AND ITEM_CODE = :p_item AND ROWNUM = 1",
        [':p_bom' => eppWoTrim($wo['BOM_CODE']), ':p_item' => $item]
    );
}

/** The open "rec_wo" tasks of the order for other items than $item (by-products not received yet). */
function eppWrcOthersOpen(string $no, string $item): array
{
    $m = eppTaskMaster(EPP_WRC_TASK);
    return $m ? array_map(fn($r) => eppWoTrim($r['UDF_2']), multiRec(
        "SELECT UDF_2 FROM BCS_USER_TASKS WHERE TASK_ID = :p_tid AND TRAN_CODE = :p_no AND STATUS = 'O' AND NVL(UDF_2, '-') <> :p_item",
        [':p_tid' => (string)$m['ID'], ':p_no' => $no, ':p_item' => $item]
    ) ?: []) : [];
}

/** Why the receipt can't be saved now ('' when it can). */
function eppWrcBlocked(array $wo, string $item, bool $byProduct): string
{
    if (eppWoTrim($wo['ORDER_TYPE']) === 'S') {
        return "Contract work orders can't be received in the Hub yet. Please use the old EPP.";
    }
    $no = eppWoTrim($wo['WORK_ORDER']);
    if (multiRec("SELECT 1 AS OK FROM BCS_WO_PROCESS_SUMMARY WHERE WORK_ORDER = :p_no AND NVL(STATUS, '-') <> 'C' AND ROWNUM = 1", [':p_no' => $no])) {
        return "BMR Observations Incomplete";
    }
    if (!$byProduct && ($others = eppWrcOthersOpen($no, $item))) {
        return "By Product Receipt Not Done (" . implode(', ', $others) . ")";
    }
    return '';
}

/** The task with the order and item it is for: [task, order row, item, receipt|null]; stops when it isn't one the user may see. */
function eppWrcFromTask(string $taskId, string $empCode): array
{
    $task = eppTaskLoad($taskId, $empCode);
    if (!$task || !in_array($task['group'], [EPP_WRC_TASK, EPP_WRC_CONF], true)) {
        apiResponse(false, "This work order receipt task wasn't found.", null, 404);
    }
    $item = eppWoTrim(multiRec("SELECT UDF_2 FROM BCS_USER_TASKS WHERE ID = TO_NUMBER(:p_id)", [':p_id' => $taskId])[0]['UDF_2'] ?? '');
    if ($task['group'] === EPP_WRC_CONF) {
        $rcp = eppWrcById($task['tranCode']);
        if (!$rcp) {
            apiResponse(false, "This task's receipt wasn't found.", null, 404);
        }
        $wo = eppWoRow(eppWoTrim($rcp['WORK_ORDER']));
        $item = eppWoTrim($rcp['ITEM_CODE']);
    } else {
        $wo = eppWoRow($task['tranCode']);
        $rcp = $wo && $item !== '' ? eppWrcOpenReceipt(eppWoTrim($wo['WORK_ORDER']), $item) : null;
    }
    if (!$wo || $item === '') {
        apiResponse(false, "This task's work order or item wasn't found.", null, 404);
    }
    return [$task, $wo, $item, $rcp];
}

/** The page's view of the order's item and its receipt. $task: the task it was opened from (null from the screen). */
function eppWrcView(array $wo, string $item, ?array $rcp, ?array $task): array
{
    $no = eppWoTrim($wo['WORK_ORDER']);
    $site = eppWoTrim($wo['SITE_CODE']);
    $byProduct = eppWrcIsByProduct($wo, $item);
    $descr = eppWoTrim(multiRec("SELECT DESCR FROM BCS_ITEM WHERE ITEM_CODE = :p_i", [':p_i' => $item])[0]['DESCR'] ?? '');
    $woItem = eppWoTrim($wo['ITEM_CODE']);
    $unit = eppWoTrim(multiRec("SELECT UNIT FROM BCS_SITE_ITEMS WHERE ITEM_CODE = :p_i AND SITE_CODE = :p_s", [':p_i' => $woItem, ':p_s' => $site])[0]['UNIT'] ?? '');
    $st = $rcp ? eppWoTrim($rcp['ST']) : 'N';
    $group = $task['group'] ?? '';
    $mine = $task && $task['canDecide'] && $task['status'] === 'O' && $site === eppTaskSite();
    $blocked = eppWrcBlocked($wo, $item, $byProduct);
    $can = '';
    if ($mine && $group === EPP_WRC_TASK && $st === 'N') {
        $can = 'edit';
    } elseif ($mine && $group === EPP_WRC_CONF && $st === 'T') {
        $can = 'confirm';
    }
    $received = eppWrcReceived($no, $item, $rcp ? eppWoTrim($rcp['TRAN_ID']) : '');
    $si = multiRec("SELECT NVL(STK_OPT, 'N') AS STK, NVL(QC_REQD, 'N') AS QC, NVL(GENERATE_LOT_NO, 'N') AS GEN FROM BCS_SITE_ITEMS WHERE ITEM_CODE = :p_i AND SITE_CODE = :p_s",
        [':p_i' => $item, ':p_s' => $site])[0] ?? ['STK' => 'N', 'QC' => 'N', 'GEN' => 'N'];
    return [
        'can'     => $can,
        'taskId'  => $task['id'] ?? '',
        'blocked' => $can === 'edit' ? $blocked : (eppWoTrim($wo['ORDER_TYPE']) === 'S' && $can === 'confirm' ? $blocked : ''),
        'order'   => [
            'workOrder' => $no,
            'ordDate'   => (string)$wo['ORD_ISO'],
            'bomCode'   => eppWoTrim($wo['BOM_CODE']),
            'quantity'  => eppWoQ3($wo['QTY']) ?? '0.000',
            'unit'      => $unit,
            'itemName'  => $woItem . ' - ' . eppWoTrim(multiRec("SELECT DESCR FROM BCS_ITEM WHERE ITEM_CODE = :p_i", [':p_i' => $woItem])[0]['DESCR'] ?? ''),
            'byProduct' => $byProduct ? "{$item} - {$descr}" : '',
            'received'  => eppWoQ3($received) ?? '0.000',
            'toReceive' => eppWoQ3((string)((float)eppPoNumText($wo['QTY']) - (float)$received)) ?? '0.000',
        ],
        'receipt' => $rcp ? [
            'tranId'     => eppWoTrim($rcp['TRAN_ID']),
            'date'       => (string)$rcp['DT'],
            'lotNo'      => eppWoTrim($rcp['LOT_NO']),
            'rate'       => number_format((float)eppPoNumText($rcp['RATE']), 3, '.', ''),
            'quantity'   => eppWoQ3($rcp['QTY']) ?? '',
            'amount'     => number_format((float)eppPoNumText($rcp['AMT']), 2, '.', ''),
            'qcRef'      => eppWoTrim($rcp['QC_REF']),
            'final'      => eppWoTrim($rcp['FINAL_RCP']) === 'Y',
            'status'     => $st,
            'statusText' => EPP_WRC_STATUS[$st] ?? $st,
        ] : null,
        'rate'    => $can === 'edit' || !$rcp ? eppWrcRate($wo, $byProduct) : number_format((float)eppPoNumText($rcp['RATE']), 3, '.', ''),
        'lotFromQc' => $si['STK'] === 'Y' && $si['QC'] === 'Y' && $si['GEN'] !== 'Y' && eppWrcAutoLot($site) === 'Y',
    ];
}

/** The site's receipts of the chosen year for the picker, latest first. */
function eppWrcList(string $site): array
{
    [, $fr, $to] = eppAdiYear();
    if ($fr === '' || $to === '') {
        return [];
    }
    return array_map(fn($r) => [
        'value' => eppWoTrim($r['TRAN_ID']),
        'label' => eppWoTrim($r['TRAN_ID']) . ' - ' . eppWoTrim($r['WORK_ORDER']) . ' - ' . eppWoTrim($r['DESCR']),
    ], multiRec(
        "SELECT R.TRAN_ID, R.WORK_ORDER, (SELECT MAX(I.DESCR) FROM BCS_ITEM I WHERE I.ITEM_CODE = R.ITEM_CODE) AS DESCR
           FROM BCS_WO_RECEIPT R
          WHERE R.SITE_CODE = :p_site AND R.TRAN_DATE BETWEEN TO_DATE(:p_fr, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD')
          ORDER BY R.TRAN_ID DESC",
        [':p_site' => $site, ':p_fr' => $fr, ':p_to' => $to]
    ) ?: []);
}

/** The site's receipts of a month (the table view). */
function eppWrcMonth(string $site, string $month): array
{
    return array_map(fn($r) => [
        'tranId'     => eppWoTrim($r['TRAN_ID']),
        'date'       => (string)$r['DT'],
        'workOrder'  => eppWoTrim($r['WORK_ORDER']),
        'item'       => eppWoTrim($r['ITEM_CODE']) . ' - ' . eppWoTrim($r['DESCR']),
        'lotNo'      => eppWoTrim($r['LOT_NO']),
        'quantity'   => eppWoQ3($r['QTY']) ?? '',
        'unit'       => eppWoTrim($r['UNIT']),
        'rate'       => number_format((float)eppPoNumText($r['RATE']), 3, '.', ''),
        'final'      => eppWoTrim($r['FINAL_RCP']) === 'Y',
        'status'     => eppWoTrim($r['ST']),
        'statusText' => EPP_WRC_STATUS[eppWoTrim($r['ST'])] ?? eppWoTrim($r['ST']),
    ], multiRec(
        "SELECT R.TRAN_ID, TO_CHAR(R.TRAN_DATE, 'YYYY-MM-DD') AS DT, R.WORK_ORDER, R.ITEM_CODE, R.LOT_NO, " . eppWoNum('R.QUANTITY') . " AS QTY, R.UNIT,
                " . eppWoNum('R.RATE') . " AS RATE, R.FINAL_RCP, NVL(R.CONFIRMED, 'N') AS ST,
                (SELECT MAX(I.DESCR) FROM BCS_ITEM I WHERE I.ITEM_CODE = R.ITEM_CODE) AS DESCR
           FROM BCS_WO_RECEIPT R
          WHERE R.SITE_CODE = :p_site AND TRUNC(R.TRAN_DATE, 'MM') = TO_DATE(:p_mon, 'YYYY-MM')
          ORDER BY R.TRAN_DATE DESC, R.TRAN_ID DESC",
        [':p_site' => $site, ':p_mon' => $month]
    ) ?: []);
}

/** Closes one open task (status C), as the old taskUpdate('C'). */
function eppWrcCloseTask(string $taskId, string $tranCode, string $site, string $empCode): void
{
    if ($taskId === '' || !ctype_digit($taskId)) {
        return;
    }
    $b = [':p_by' => mb_substr(mb_strtoupper($empCode), 0, 20), ':p_id' => $taskId];
    if (eppTaskExec("UPDATE BCS_USER_TASKS SET STATUS = 'C', AUTH_BY = :p_by, AUTH_ON = SYSDATE WHERE ID = TO_NUMBER(:p_id) AND STATUS = 'O'", $b)) {
        $type = eppWoTrim(multiRec("SELECT TO_CHAR(TASK_ID) AS T FROM BCS_USER_TASKS WHERE ID = TO_NUMBER(:p_id)", [':p_id' => $taskId])[0]['T'] ?? '');
        eppTaskLog($taskId, $type, $tranCode, $site, 'C', null, $empCode);
    }
}

/**
 * Receives a sent receipt (the "conf_rec_wo" task's Partial / Final Receipt); see the top of this file.
 * Runs in the caller's transaction; stops (rolled back) when a step fails.
 */
function eppWrcReceive(array $task, array $wo, array $rcp, bool $final, string $empCode): void
{
    $site = eppWoTrim($rcp['SITE_CODE']);
    $no = eppWoTrim($wo['WORK_ORDER']);
    $item = eppWoTrim($rcp['ITEM_CODE']);
    $tranId = eppWoTrim($rcp['TRAN_ID']);
    $date = (string)$rcp['DT'];
    $qty = eppPoNumText($rcp['QTY']);
    $rate = number_format((float)eppPoNumText($rcp['RATE']), 3, '.', '');
    $byProduct = eppWoTrim($rcp['TRAN_TYPE']) === 'B' || eppWrcIsByProduct($wo, $item);
    $si = eppWrcSiteItem($item, $site);
    $by = mb_substr(mb_strtoupper($empCode), 0, 10);
    $num = fn($b) => eppItemNumSql($b);

    if ($byProduct && !$final) {
        apiResponse(false, "A by-product has no partial receipt. Please use Final Receipt.", null, 400);
    }
    if (!$byProduct && $final && ($others = eppWrcOthersOpen($no, $item))) {
        eppAdiFail("By Product Final Receipt Pending for " . implode(', ', $others) . ".");
    }

    // Made and expiry dates.
    $mfg = $date;
    $exp = '';
    $shelf = (int)(float)eppPoNumText($si['SHELF']);
    if ($si['TSL'] === 'Y' && $shelf > 0) {
        $fe = eppWoTrim(multiRec("SELECT FIN_ENTITY FROM BCS_SITE WHERE SITE_CODE = :p_s", [':p_s' => $site])[0]['FIN_ENTITY'] ?? '');
        if ($fe === 'OPL') {
            $first = (string)(multiRec(
                "SELECT TO_CHAR(MIN(TRAN_DATE), 'YYYY-MM-DD') AS D FROM BCS_WORK_ORDER_ISSUE WHERE WORK_ORDER = :p_no",
                [':p_no' => $no]
            )[0]['D'] ?? '');
            $mfg = $first !== '' ? $first : $date;
        }
        $exp = (string)(multiRec(
            "SELECT TO_CHAR(ADD_MONTHS(TO_DATE(:p_d, 'YYYY-MM-DD'), :p_m), 'YYYY-MM-DD') AS D FROM DUAL",
            [':p_d' => $mfg, ':p_m' => (string)($shelf - 1)]
        )[0]['D'] ?? '');
    }

    // The lot and the QC order number.
    $kind = eppWrcLocKind($si);
    $lot = eppWoTrim($rcp['LOT_NO']);
    $qcNo = '';
    if ($kind === 'INSP') {
        $qcNo = eppWoTrim(multiRec(
            "SELECT utility_proc.get_qc_tranid(:p_site, TO_DATE(:p_date, 'YYYY-MM-DD'), :p_ser) AS QC FROM DUAL",
            [':p_site' => $site, ':p_date' => $date, ':p_ser' => eppWoTrim($si['ITEM_SER'])]
        )[0]['QC'] ?? '');
        if ($qcNo === '') {
            eppAdiFail("Unable to make the QC order number for {$site} (item series " . eppWoTrim($si['ITEM_SER']) . ").");
        }
        if (eppWrcLotFromQc($si, $site)) {
            $lot = mb_strtoupper($qcNo);
            $b = [':p_lot' => $lot, ':p_id' => $tranId];
            eppTaskExec("UPDATE BCS_WO_RECEIPT SET LOT_NO = :p_lot WHERE TRAN_ID = :p_id", $b);
        }
    }
    if ($kind !== '' && $lot === '') {
        eppAdiFail("The receipt has no lot number.");
    }

    // The stock: the item from its WIP lot, a by-product straight in.
    $loc = eppWrcLoc($si, $kind);
    if ($kind !== '' && $loc === '') {
        eppAdiFail("{$item} has no " . ($kind === 'INSP' ? 'inspection' : 'approved') . " location at {$site}.");
    }
    if ($byProduct) {
        if ($kind !== '') {
            $k = eppPurPlsql(
                "BEGIN :o_k := TO_CHAR(store_bin_proc.upd_stock_bal_recp(TO_DATE(:p_date, 'YYYY-MM-DD'), :p_item, :p_site, :p_lot, 'NA', {$num(':p_qty')},
                     :p_loc, 'W-RCP', :p_id, {$num(':p_rate')}, TO_DATE(:p_mfg, 'YYYY-MM-DD'), TO_DATE(:p_exp, 'YYYY-MM-DD'))); END;",
                [':p_date' => $date, ':p_item' => $item, ':p_site' => $site, ':p_lot' => $lot, ':p_qty' => $qty, ':p_loc' => $loc, ':p_id' => $tranId,
                 ':p_rate' => $rate, ':p_mfg' => $mfg, ':p_exp' => $exp === '' ? null : $exp],
                [':o_k']
            )[':o_k'];
            if ((string)$k === '-1') {
                eppAdiFail("Unable to receive the by-product {$item} into stock.");
            }
        }
    } else {
        $wip = eppWrcLoc($si, 'WIP');
        if ($kind !== '' && $wip !== '' && multiRec(
            "SELECT 1 AS OK FROM BCS_STOCK_BALANCE WHERE ITEM_CODE = :p_item AND LOT_NO = :p_no AND LOC_CODE = :p_loc AND ROWNUM = 1",
            [':p_item' => $item, ':p_no' => $no, ':p_loc' => $wip]
        )) {
            $k = eppPurPlsql(
                "BEGIN :o_k := TO_CHAR(store_bin_proc.trf_item_stock(TO_DATE(:p_date, 'YYYY-MM-DD'), :p_item, :p_site, :p_no, :p_lot, 'NA', {$num(':p_qty')}, 0,
                     :p_wip, :p_loc, 'W-RCP', :p_id, {$num(':p_rate')}, TO_DATE(:p_mfg, 'YYYY-MM-DD'), TO_DATE(:p_exp, 'YYYY-MM-DD'))); END;",
                [':p_date' => $date, ':p_item' => $item, ':p_site' => $site, ':p_no' => $no, ':p_lot' => $lot, ':p_qty' => $qty, ':p_wip' => $wip,
                 ':p_loc' => $loc, ':p_id' => $tranId, ':p_rate' => $rate, ':p_mfg' => $mfg, ':p_exp' => $exp === '' ? null : $exp],
                [':o_k']
            )[':o_k'];
            if ((string)$k === '-1') {
                eppAdiFail("Unable to move {$item} from WIP into stock.");
            }
        }
        // As the old page (kept on purpose): the item's receipt adds to the work order's quantity.
        $b = [':p_qty' => $qty, ':p_no' => $no];
        eppTaskExec("UPDATE BCS_WORK_ORDER SET QUANTITY = NVL(QUANTITY, 0) + {$num(':p_qty')} WHERE WORK_ORDER = :p_no", $b);
    }

    // QC order and its task.
    if ($si['QC'] === 'Y' && $qcNo !== '') {
        $qm = $mfg;
        $qe = $exp;
        $inherit = multiRec(
            "SELECT TO_CHAR(S.MFG_DATE, 'YYYY-MM-DD') AS MFG, TO_CHAR(S.EXP_DATE, 'YYYY-MM-DD') AS EXP
               FROM BCS_STOCK_BALANCE S JOIN BCS_BOM B ON B.ITEM_CODE_LOT = S.ITEM_CODE
              WHERE B.BOM_CODE = :p_bom AND S.LOT_NO = :p_lot AND S.SITE_CODE = :p_site AND ROWNUM = 1",
            [':p_bom' => eppWoTrim($wo['BOM_CODE']), ':p_lot' => $lot, ':p_site' => $site]
        )[0] ?? null;
        if ($inherit) {
            $qm = (string)$inherit['MFG'];
            $qe = (string)$inherit['EXP'];
        }
        $b = [
            ':p_qc' => $qcNo, ':p_date' => $date, ':p_site' => $site, ':p_item' => $item, ':p_qty' => $qty,
            ':p_lead' => eppPoNumText($si['LEAD']) ?: '0', ':p_rcp' => $tranId, ':p_lot' => $lot, ':p_insp' => eppWrcLoc($si, 'INSP'),
            ':p_smpl' => eppPoNumText($si['SAMPLE']) ?: '0', ':p_by' => $by, ':p_unit' => eppWoTrim($si['UNIT']) ?: null,
            ':p_exp' => $qe === '' ? null : $qe, ':p_mfg' => $qm === '' ? null : $qm,
        ];
        eppTaskExec(
            "INSERT INTO BCS_QC_ORDER (QORDER_NO, QORDER_TYPE, QORDER_DATE, SITE_CODE, ITEM_CODE, QUANTITY, QTY_PASSED, QTY_REJECTED, START_DATE,
                                       DUE_DATE, PORCP_NO, LOT_NO, LOC_CODE, QTY_SAMPLE, STATUS, STATUS_DATE, CHG_ON, CHG_BY, UNIT_SAMPLE, UNIT,
                                       EXPIRY_DATE, ITEM_CODE_NEW, MFG_DATE)
             VALUES (:p_qc, 'M', TO_DATE(:p_date, 'YYYY-MM-DD'), :p_site, :p_item, {$num(':p_qty')}, 0, 0, TO_DATE(:p_date, 'YYYY-MM-DD'),
                     TO_DATE(:p_date, 'YYYY-MM-DD') + {$num(':p_lead')}, :p_rcp, :p_lot, :p_insp, {$num(':p_smpl')}, 'U', SYSDATE, SYSDATE, :p_by,
                     :p_unit, :p_unit, TO_DATE(:p_exp, 'YYYY-MM-DD'), :p_item, TO_DATE(:p_mfg, 'YYYY-MM-DD'))",
            $b
        );
        $b = [':p_qc' => $qcNo, ':p_id' => $tranId];
        eppTaskExec("UPDATE BCS_WO_RECEIPT SET QC_REF = :p_qc WHERE TRAN_ID = :p_id", $b);
        $qm = eppTaskMaster('qc_order');
        if (!$qm) {
            eppAdiFail("The \"qc_order\" task isn't set up (BCS_TASK_MASTER).");
        }
        eppWoTaskAdd($qm, $qcNo, eppWoTrim($si['DESCR']) . ", LOT:{$lot}", $date, eppWoTrim($si['ITEM_SER']), $site, $empCode, ['ref' => $task['id']]);
    }

    $b = [':p_by' => $by, ':p_id' => $tranId];
    eppTaskExec("UPDATE BCS_WO_RECEIPT SET CONFIRMED = 'Y', CONF_BY = :p_by, CONF_ON = SYSDATE WHERE TRAN_ID = :p_id", $b);

    // The order's first receipt closes its IPQC tasks.
    $ipqc = multiRec("SELECT TO_CHAR(TASK_ID_QC) AS QC, TO_CHAR(TASK_ID_PROD) AS PROD, RCP_TRAN_ID FROM BCS_WO_IPQC WHERE WORK_ORDER = :p_no", [':p_no' => $no])[0] ?? null;
    if ($ipqc && eppWoTrim($ipqc['RCP_TRAN_ID']) === '') {
        $b = [':p_id' => $tranId, ':p_date' => $date, ':p_no' => $no];
        eppTaskExec("UPDATE BCS_WO_IPQC SET RCP_TRAN_ID = :p_id, RCP_DATE = TO_DATE(:p_date, 'YYYY-MM-DD') WHERE WORK_ORDER = :p_no", $b);
        eppWrcCloseTask(eppWoTrim($ipqc['QC']), $no, $site, $empCode);
        eppWrcCloseTask(eppWoTrim($ipqc['PROD']), $no, $site, $empCode);
    }

    eppWrcCloseTask($task['id'], $tranId, $site, $empCode);
    if ($final) {
        $ref = eppWoTrim(multiRec("SELECT TO_CHAR(REF_TASK_ID) AS R FROM BCS_USER_TASKS WHERE ID = TO_NUMBER(:p_id)", [':p_id' => $task['id']])[0]['R'] ?? '');
        eppWrcCloseTask($ref, $no, $site, $empCode);
        $b = [':p_rate' => $rate, ':p_amt' => number_format((float)$rate * (float)$qty, 2, '.', ''), ':p_id' => $tranId];
        eppTaskExec("UPDATE BCS_WO_RECEIPT SET FINAL_RCP = 'Y', RATE = {$num(':p_rate')}, AMOUNT = {$num(':p_amt')} WHERE TRAN_ID = :p_id", $b);
        $m = eppTaskMaster(EPP_WRC_TASK);
        $open = $m ? multiRec(
            "SELECT 1 AS OK FROM BCS_USER_TASKS WHERE TASK_ID = :p_tid AND TRAN_CODE = :p_no AND STATUS = 'O' AND ROWNUM = 1",
            [':p_tid' => (string)$m['ID'], ':p_no' => $no]
        ) : [];
        if (!$open) {
            $b = [':p_no' => $no];
            eppTaskExec("UPDATE BCS_WORK_ORDER SET STATUS = 'C', STATUS_DATE = SYSDATE WHERE WORK_ORDER = :p_no", $b);
        }
    }

    // The accounts: WIP to the item's inventory account.
    eppWiPost($tranId, $date, $site, $item, [['itemCode' => $item, 'quantity' => $qty, 'rate' => $rate]], $empCode, 'W-RCP');
}
