<?php
/*
 * EPP > Production > Transaction > Close Work Order (old close_work_order.php / work_order_sv.php?closeWorkOrder): closes
 * released work orders that were never issued.
 *
 * As the old page: the company's released (STATUS R) work orders ordered from the year's first day to the chosen date and
 * without any issue (BCS_WORK_ORDER_ISSUE); the ticked ones get STATUS X (Closed) and their open "iss_wo" tasks close with
 * the remark "WO Closed".
 *
 * Changed from the old page: each order is checked again when closing (still released, of the company, in the dates, not
 * issued), and the closed tasks are written to the task log.
 */

require_once __DIR__ . "/workOrderCommon.php"; // eppItemAccess, eppTaskExec, eppTaskLog, eppAdi*, eppWo* helpers

const EPP_CWO_PROC = 'close_work_order.php';
const EPP_CWO_SCREEN = 'Close Work Order';

function eppCwoAccess(string $empCode, bool $needEdit = false): string
{
    return eppItemAccess($empCode, EPP_CWO_PROC, EPP_CWO_SCREEN, null, $needEdit);
}

/** The orders that can be closed: [{workOrder, ordDate, bomCode, itemCode, itemName}]; $only limits to those numbers. */
function eppCwoOrders(string $site, string $fr, string $date, array $only = []): array
{
    $b = [':p_site' => $site, ':p_fr' => $fr, ':p_to' => $date];
    $in = '';
    if ($only) {
        $keys = [];
        foreach (array_values($only) as $i => $no) {
            $keys[] = ":p_w{$i}";
            $b[":p_w{$i}"] = $no;
        }
        $in = " AND A.WORK_ORDER IN (" . implode(', ', $keys) . ")";
    }
    return array_map(fn($r) => [
        'workOrder' => eppWoTrim($r['WORK_ORDER']),
        'ordDate'   => $r['ORD_ISO'],
        'orderType' => eppWoTrim($r['ORDER_TYPE']),
        'bomCode'   => eppWoTrim($r['BOM_CODE']),
        'itemCode'  => eppWoTrim($r['ITEM_CODE']),
        'itemName'  => eppWoTrim($r['ITEM_CODE']) . (eppWoTrim($r['DESCR']) !== '' ? ' - ' . eppWoTrim($r['DESCR']) : ''),
    ], multiRec(
        "SELECT A.WORK_ORDER, TO_CHAR(A.ORD_DATE, 'YYYY-MM-DD') AS ORD_ISO, A.ORDER_TYPE, A.BOM_CODE, A.ITEM_CODE, I.DESCR
           FROM BCS_WORK_ORDER A LEFT JOIN BCS_ITEM I ON I.ITEM_CODE = A.ITEM_CODE
          WHERE A.STATUS = 'R' AND A.SITE_CODE = :p_site
            AND A.ORD_DATE BETWEEN TO_DATE(:p_fr, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD') + (86399 / 86400)
            AND NOT EXISTS (SELECT 1 FROM BCS_WORK_ORDER_ISSUE S WHERE S.WORK_ORDER = A.WORK_ORDER){$in}
          ORDER BY A.ORD_DATE, A.WORK_ORDER",
        $b
    ) ?: []);
}

/** The chosen date: YYYY-MM-DD in the chosen year, else stops. */
function eppCwoDate($raw): string
{
    [, $fr, $to] = eppAdiYear();
    $d = eppAdiDate($raw);
    if ($d === '') {
        apiResponse(false, "Please enter the order date.", null, 400, ['date' => "Please enter the order date."]);
    }
    if ($d < $fr || $d > $to) {
        $m = "The date must be in the chosen year (" . date('d-M-Y', strtotime($fr)) . " to " . date('d-M-Y', strtotime($to)) . ").";
        apiResponse(false, $m, null, 400, ['date' => $m]);
    }
    return $d;
}
