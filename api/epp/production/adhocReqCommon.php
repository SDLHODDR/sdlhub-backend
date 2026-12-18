<?php
/*
 * EPP > Production > Transaction > Adhoc Issue Request (old adhoc_issue_req.php / adhoc_issue_req_sv.php): extra materials asked
 * for a released work order, beyond its BOM.
 *
 *   BCS_WO_ADHOC_REQ          ID (trigger), WORK_ORDER, ORD_DATE (= REL_DATE, today), COMMENTS (remark), STATUS N new /
 *                             T pending authorization / Y authorized, STATUS_DATE, TASK_ID (the "adhoc_req" task).
 *   BCS_WO_ADHOC_REQ_DETAILS  its items (ADHOC_REQ_ID): WORK_ORDER, OPERATION (one of the order's), ITEM_CODE, UNIT (the site
 *                             item's), QUANTITY. The adhoc issue page (old work_order_issue_adhoc.php) issues them per operation,
 *                             and the Work Order Issue authorization counts them by ADHOC_REQ_ID.
 *
 * Flow, as the old page: the work order and a remark (dated today), then its items per operation; Send For Authorization raises
 * the "adhoc_req" task. Authorizing sets it Y and raises one "adhoc_iss_wo" task per operation (TRAN_CODE the request, UDF_1 the
 * operation); rejecting sets it back to New.
 *
 * Changed from the old page:
 * - deleting an item deletes only that line of this request (the old one deleted the item from every request);
 * - a request can be changed only while New, and its work order only before it has items;
 * - the same item can't be added twice to an operation; quantities are checked (above 0; whole numbers for NOS);
 * - the item popup's remark isn't asked (the old page never saved it);
 * - the picker lists the company's requests of the chosen year (the old one listed every request).
 */

require_once __DIR__ . "/workOrderCommon.php";
require_once __DIR__ . "/../vendor/vendorCommon.php"; // eppVndSizes

const EPP_AR_PROC = 'adhoc_issue_req.php';
const EPP_AR_SCREEN = 'Adhoc Issue Request';
const EPP_AR_TASK = 'adhoc_req';
const EPP_AR_ISSUE = 'adhoc_iss_wo';
const EPP_AR_STATUS = ['N' => 'New', 'T' => 'Pending Authorization', 'Y' => 'Authorized'];

function eppArAccess(string $empCode, bool $needEdit = false): string
{
    return eppItemAccess($empCode, EPP_AR_PROC, EPP_AR_SCREEN, EPP_AR_TASK, $needEdit);
}

function eppArRemarksMax(): int
{
    $n = eppVndSizes(['BCS_WO_ADHOC_REQ'])['BCS_WO_ADHOC_REQ']['COMMENTS'] ?? 0;
    return is_int($n) && $n > 0 ? $n : 100;
}

/** Released work orders of the site with an issue and not fully received (and $current): [{value, label}]. */
function eppArOrders(string $site, string $current = ''): array
{
    $b = [':p_site' => $site];
    if ($current !== '') {
        $b[':p_cur'] = $current;
    }
    return array_map(fn($r) => [
        'value' => eppWoTrim($r['WORK_ORDER']),
        'label' => eppWoTrim($r['WORK_ORDER']) . ' - ' . eppWoTrim($r['BOM_CODE']) . ' - ' . eppWoTrim($r['DESCR']),
    ], multiRec(
        "SELECT A.WORK_ORDER, A.BOM_CODE, C.DESCR
           FROM BCS_WORK_ORDER A JOIN BCS_BOM C ON C.BOM_CODE = A.BOM_CODE
          WHERE A.SITE_CODE = :p_site
            AND ((A.STATUS = 'R' AND EXISTS (SELECT 1 FROM BCS_WORK_ORDER_ISSUE B WHERE B.WORK_ORDER = A.WORK_ORDER)
                  AND A.QUANTITY <> (SELECT NVL(SUM(R.QUANTITY), 0) FROM BCS_WO_RECEIPT R WHERE R.WORK_ORDER = A.WORK_ORDER))"
            . ($current !== '' ? " OR A.WORK_ORDER = :p_cur" : '') . ")
          ORDER BY A.WORK_ORDER DESC",
        $b
    ) ?: []);
}

/** The order's operations: ['1', '2', ...]. */
function eppArOperations(string $no): array
{
    return array_map(fn($r) => eppPoNumText($r['OPR']), multiRec(
        "SELECT DISTINCT " . eppWoNum('OPERATION') . " AS OPR, OPERATION FROM BCS_WORK_ORDER_DETAILS WHERE WORK_ORDER = :p_no ORDER BY OPERATION",
        [':p_no' => $no]
    ) ?: []);
}

/** Active items of the site matching $q (code or description), first 50; or the one $code: [{value, label, unit}]. */
function eppArItems(string $site, string $q, string $code = ''): array
{
    $b = [':p_site' => $site];
    $where = '';
    if ($code !== '') {
        $where = " AND A.ITEM_CODE = :p_code";
        $b[':p_code'] = $code;
    } elseif ($q !== '') {
        $where = " AND (UPPER(A.ITEM_CODE) LIKE :p_q OR UPPER(B.DESCR) LIKE :p_q)";
        $b[':p_q'] = '%' . mb_strtoupper($q) . '%';
    }
    return array_map(fn($r) => [
        'value' => eppWoTrim($r['ITEM_CODE']), 'label' => eppWoTrim($r['ITEM_CODE']) . ' - ' . eppWoTrim($r['DESCR']), 'unit' => eppWoTrim($r['UNIT']),
    ], multiRec(
        "SELECT * FROM (
            SELECT A.ITEM_CODE, B.DESCR, MAX(A.UNIT) AS UNIT
              FROM BCS_SITE_ITEMS A JOIN BCS_ITEM B ON B.ITEM_CODE = A.ITEM_CODE
             WHERE A.SITE_CODE = :p_site AND A.STATUS = 'A'{$where}
             GROUP BY A.ITEM_CODE, B.DESCR
             ORDER BY B.DESCR, A.ITEM_CODE
         ) WHERE ROWNUM <= 50",
        $b
    ) ?: []);
}

function eppArRow(string $id): ?array
{
    if (!ctype_digit($id)) {
        return null;
    }
    return multiRec(
        "SELECT TO_CHAR(R.ID) AS ID, R.WORK_ORDER, TO_CHAR(R.ORD_DATE, 'YYYY-MM-DD') AS ORD_ISO, R.COMMENTS, NVL(R.STATUS, 'N') AS STATUS,
                W.SITE_CODE, W.ITEM_CODE, W.BOM_CODE, (SELECT MAX(B.DESCR) FROM BCS_BOM B WHERE B.BOM_CODE = W.BOM_CODE) AS BOM_DESCR
           FROM BCS_WO_ADHOC_REQ R LEFT JOIN BCS_WORK_ORDER W ON W.WORK_ORDER = R.WORK_ORDER
          WHERE R.ID = TO_NUMBER(:p_id)",
        [':p_id' => $id]
    )[0] ?? null;
}

/** Its items: [{ id, operation, itemCode, descr, unit, quantity }], by operation. */
function eppArLines(string $id): array
{
    return array_map(fn($r) => [
        'id' => (string)$r['ID'], 'operation' => eppPoNumText($r['OPR']), 'itemCode' => eppWoTrim($r['ITEM_CODE']),
        'descr' => eppWoTrim($r['DESCR']), 'unit' => eppWoTrim($r['UNIT']), 'quantity' => eppWoQ3($r['QTY']) ?? '',
    ], multiRec(
        "SELECT TO_CHAR(D.ID) AS ID, " . eppWoNum('D.OPERATION') . " AS OPR, D.ITEM_CODE, D.UNIT, " . eppWoNum('D.QUANTITY') . " AS QTY,
                (SELECT MAX(I.DESCR) FROM BCS_ITEM I WHERE I.ITEM_CODE = D.ITEM_CODE) AS DESCR
           FROM BCS_WO_ADHOC_REQ_DETAILS D WHERE D.ADHOC_REQ_ID = TO_NUMBER(:p_id) ORDER BY D.OPERATION, D.ID",
        [':p_id' => $id]
    ) ?: []);
}

function eppArLoad(string $id): ?array
{
    $r = eppArRow($id);
    if (!$r) {
        return null;
    }
    $st = eppWoTrim($r['STATUS']);
    return [
        'request' => [
            'id'         => (string)$r['ID'],
            'site'       => eppWoTrim($r['SITE_CODE']),
            'workOrder'  => eppWoTrim($r['WORK_ORDER']),
            'orderLabel' => eppWoTrim($r['WORK_ORDER']) . ' - ' . eppWoTrim($r['BOM_CODE']) . ' - ' . eppWoTrim($r['BOM_DESCR']),
            'date'       => (string)$r['ORD_ISO'],
            'remarks'    => eppWoTrim($r['COMMENTS']),
            'status'     => $st,
            'statusText' => EPP_AR_STATUS[$st] ?? $st,
        ],
        'operations' => eppArOperations(eppWoTrim($r['WORK_ORDER'])),
        'lines'      => eppArLines($id),
    ];
}

/** The site's requests of the chosen year for the picker, latest first. */
function eppArList(string $site): array
{
    [, $fr, $to] = eppAdiYear();
    if ($fr === '' || $to === '') {
        return [];
    }
    return array_map(fn($r) => [
        'value' => (string)$r['ID'],
        'label' => $r['ID'] . ' - ' . eppWoTrim($r['WORK_ORDER']) . ' - ' . eppWoTrim($r['COMMENTS']),
    ], multiRec(
        "SELECT TO_CHAR(R.ID) AS ID, R.WORK_ORDER, R.COMMENTS
           FROM BCS_WO_ADHOC_REQ R JOIN BCS_WORK_ORDER W ON W.WORK_ORDER = R.WORK_ORDER
          WHERE W.SITE_CODE = :p_site AND R.ORD_DATE BETWEEN TO_DATE(:p_fr, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD')
          ORDER BY R.ID DESC",
        [':p_site' => $site, ':p_fr' => $fr, ':p_to' => $to]
    ) ?: []);
}

/** The site's requests of a month (the table view). */
function eppArMonth(string $site, string $month): array
{
    return array_map(fn($r) => [
        'id'         => (string)$r['ID'],
        'date'       => (string)$r['ORD_ISO'],
        'workOrder'  => eppWoTrim($r['WORK_ORDER']),
        'remarks'    => eppWoTrim($r['COMMENTS']),
        'items'      => (int)$r['ITEMS'],
        'status'     => eppWoTrim($r['STATUS']),
        'statusText' => EPP_AR_STATUS[eppWoTrim($r['STATUS'])] ?? eppWoTrim($r['STATUS']),
    ], multiRec(
        "SELECT TO_CHAR(R.ID) AS ID, TO_CHAR(R.ORD_DATE, 'YYYY-MM-DD') AS ORD_ISO, R.WORK_ORDER, R.COMMENTS, NVL(R.STATUS, 'N') AS STATUS,
                (SELECT COUNT(*) FROM BCS_WO_ADHOC_REQ_DETAILS D WHERE D.ADHOC_REQ_ID = R.ID) AS ITEMS
           FROM BCS_WO_ADHOC_REQ R JOIN BCS_WORK_ORDER W ON W.WORK_ORDER = R.WORK_ORDER
          WHERE W.SITE_CODE = :p_site AND TRUNC(R.ORD_DATE, 'MM') = TO_DATE(:p_mon, 'YYYY-MM')
          ORDER BY R.ORD_DATE DESC, R.ID DESC",
        [':p_site' => $site, ':p_mon' => $month]
    ) ?: []);
}

/** Locks the request for a change; stops unless it is the site's and still New. Returns its row. */
function eppArEditable(string $id, string $site): array
{
    $b = [':p_id' => $id];
    if (!ctype_digit($id) || eppTaskExec("UPDATE BCS_WO_ADHOC_REQ SET STATUS = STATUS WHERE ID = TO_NUMBER(:p_id)", $b) !== 1) {
        apiResponse(false, "This adhoc issue request wasn't found.", null, 404);
    }
    $r = eppArRow($id);
    if (eppWoTrim($r['SITE_CODE']) !== $site) {
        apiResponse(false, "This adhoc issue request wasn't found for the chosen company.", null, 404);
    }
    $st = eppWoTrim($r['STATUS']);
    if ($st !== 'N') {
        apiResponse(false, "This adhoc issue request is " . (EPP_AR_STATUS[$st] ?? $st) . " and can't be changed.", null, 409);
    }
    return $r;
}

/** "adhoc_req" may be decided: pending, from its company, with items. Returns its row. */
function eppArCheckDecide(string $id): array
{
    $r = eppArRow($id);
    if (!$r) {
        apiResponse(false, "This adhoc issue request no longer exists.", null, 404);
    }
    $st = eppWoTrim($r['STATUS']);
    if ($st !== 'T') {
        apiResponse(false, "This adhoc issue request is " . (EPP_AR_STATUS[$st] ?? $st) . ", not pending authorization.", null, 409);
    }
    $site = eppWoTrim($r['SITE_CODE']);
    if ($site !== eppTaskSite()) {
        apiResponse(false, "This adhoc issue request belongs to {$site}. Please choose that company to authorize it.", null, 400);
    }
    return $r;
}

/**
 * "adhoc_req" was decided: authorizing sets the request Y and raises an "adhoc_iss_wo" task per operation of its items;
 * rejecting sets it back to New. Runs in the caller's transaction.
 */
function eppArDecided(array $r, string $decision, array $task, string $empCode): void
{
    $id = (string)$r['ID'];
    $b = [':p_st' => $decision === 'C' ? 'Y' : 'N', ':p_id' => $id];
    eppTaskExec("UPDATE BCS_WO_ADHOC_REQ SET STATUS = :p_st, STATUS_DATE = SYSDATE WHERE ID = TO_NUMBER(:p_id) AND STATUS = 'T'", $b);
    if ($decision !== 'C') {
        return;
    }
    $master = eppTaskMaster(EPP_AR_ISSUE);
    if (!$master) {
        eppAdiFail("The \"" . EPP_AR_ISSUE . "\" task isn't set up (BCS_TASK_MASTER).");
    }
    $no = eppWoTrim($r['WORK_ORDER']);
    $site = eppWoTrim($r['SITE_CODE']);
    $ser = eppWoTrim(multiRec(
        "SELECT MAX(ITEM_SER) AS S FROM BCS_SITE_ITEMS WHERE ITEM_CODE = :p_i AND SITE_CODE = :p_s",
        [':p_i' => eppWoTrim($r['ITEM_CODE']), ':p_s' => $site]
    )[0]['S'] ?? '');
    foreach (array_unique(array_column(eppArLines($id), 'operation')) as $opr) {
        eppWoTaskAdd($master, $id, "WO : {$no} - OPERATION-{$opr}", date('Y-m-d'), $ser, $site, $empCode, ['ref' => $task['id'], 'udf1' => $opr]);
    }
}
