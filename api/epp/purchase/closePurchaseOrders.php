<?php
/*
 * Close PO: close the ticked orders (order and its lines STATUS 'C').
 * Request:  POST { orders: [PURC_ORDER, ...], date }   (date: the list's date, to send the list back)
 * Response: as getPoClose.php ?date=
 *
 * Each order must still be one of your open orders for this company, with no amendment in progress;
 * otherwise nothing is closed.
 */

require_once __DIR__ . "/poCloseCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppPclAccess($empCode);
    $site = eppPoSite();
    $date = eppPoDate($data['date'] ?? '') ?: date('Y-m-d');
    $orders = array_values(array_unique(array_filter(array_map(
        fn($x) => mb_strtoupper(trim((string)$x)),
        is_array($data['orders'] ?? null) ? $data['orders'] : []
    ))));
    if (!$orders) {
        apiResponse(false, "Please tick the purchase orders to close.", null, 400);
    }
    if (count($orders) > 500) {
        apiResponse(false, "Please close at most 500 orders at a time.", null, 400);
    }

    $problems = [];
    foreach ($orders as $po) {
        // Lock the order (waits for anyone changing it) so it can't change while it is closed.
        $row = multiRec(
            "SELECT P.PURC_ORDER FROM BCS_PURCHASE_ORDER P WHERE P.PURC_ORDER = :p_po AND " . EPP_PCL_OPEN . " FOR UPDATE",
            [':p_po' => $po, ':p_site' => $site, ':p_emp' => $empCode]
        );
        if (!$row) {
            $problems[] = "{$po} is no longer one of your open orders";
            continue;
        }
        $amd = multiRec("SELECT MIN(AMD_NO) AS A FROM BCS_PO_AMND WHERE PURC_ORDER = :p_po AND STATUS IN ('N', 'T')", [':p_po' => $po]);
        if (trim((string)($amd[0]['A'] ?? '')) !== '') {
            $problems[] = "{$po} has amendment " . trim((string)$amd[0]['A']) . " in progress";
        }
    }
    if ($problems) {
        oci_rollback($sql___func___con);
        apiResponse(false, "Nothing was closed: " . implode('; ', $problems) . ".", null, 409);
    }

    foreach ($orders as $po) {
        $b = [':p_po' => $po, ':p_emp' => $empCode];
        eppTaskExec(
            "UPDATE BCS_PURCHASE_ORDER SET STATUS = 'C', STATUS_DATE = SYSDATE, CHG_ON = SYSDATE, CHG_BY = :p_emp
              WHERE PURC_ORDER = :p_po",
            $b
        );
        $d = [':p_po' => $po];
        eppTaskExec("UPDATE BCS_PO_DETAILS SET STATUS = 'C' WHERE PURC_ORDER = :p_po", $d);
    }
    oci_commit($sql___func___con);

    $n = count($orders);
    apiResponse(true, $n === 1 ? "Purchase order {$orders[0]} closed." : "{$n} purchase orders closed.", [
        'today' => date('Y-m-d'),
        'date' => $date,
        'orders' => eppPclOrders($site, $empCode, $date),
    ]);
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("closePurchaseOrders: " . $e->getMessage());
    apiResponse(false, "Unable to close the orders. Please try again.", null, 500);
}
