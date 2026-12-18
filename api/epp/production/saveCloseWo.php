<?php
/*
 * Close Work Order: closes the ticked orders.
 * Request:  POST { date: YYYY-MM-DD, workOrders: [..] }
 * Response: { date, orders } (the list again)
 */

require_once __DIR__ . "/closeWoCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppCwoAccess($empCode, true);
    $site = eppAdiSite();
    [, $fr] = eppAdiYear();
    $date = eppCwoDate($data['date'] ?? '');
    $picked = array_values(array_unique(array_filter(array_map(
        fn($v) => mb_strtoupper(trim((string)$v)),
        is_array($data['workOrders'] ?? null) ? $data['workOrders'] : []
    ), fn($v) => $v !== '')));
    if (!$picked) {
        apiResponse(false, "Please tick the work orders to close.", null, 400, ['workOrders' => "Please tick the work orders to close."]);
    }
    if (count($picked) > 500) {
        apiResponse(false, "Please close at most 500 work orders at a time.", null, 400);
    }
    $ok = array_column(eppCwoOrders($site, $fr, $date, $picked), 'workOrder');
    $gone = array_diff($picked, $ok);
    if ($gone) {
        apiResponse(false, "These can't be closed any more (issued, closed or changed): " . implode(', ', $gone) . ". Please Get Data again.", null, 409);
    }

    $by = eppItemBy($empCode, 'BCS_WORK_ORDER', 'CHG_BY');
    $taskBy = mb_substr(mb_strtoupper($empCode), 0, 20);
    $ip = mb_substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 100);
    foreach ($ok as $no) {
        $b = [':p_by' => $by, ':p_no' => $no];
        eppTaskExec(
            "UPDATE BCS_WORK_ORDER SET STATUS_DATE = SYSDATE, STATUS = 'X', CHG_ON = SYSDATE, CHG_BY = :p_by WHERE WORK_ORDER = :p_no AND STATUS = 'R'",
            $b
        );
        foreach (multiRec(
            "SELECT TO_CHAR(U.ID) AS ID, TO_CHAR(U.TASK_ID) AS T FROM BCS_USER_TASKS U JOIN BCS_TASK_MASTER M ON M.ID = U.TASK_ID
              WHERE M.TASK_GRP = 'iss_wo' AND U.TRAN_CODE = :p_no AND U.STATUS = 'O'",
            [':p_no' => $no]
        ) ?: [] as $t) {
            $b = [':p_ip' => $ip, ':p_by' => $taskBy, ':p_id' => $t['ID']];
            if (eppTaskExec(
                "UPDATE BCS_USER_TASKS SET STATUS = 'C', IP_ADDR = :p_ip, AUTH_ON = SYSDATE, AUTH_BY = :p_by, REMARKS = 'WO Closed'
                  WHERE ID = TO_NUMBER(:p_id) AND STATUS = 'O'",
                $b
            )) {
                eppTaskLog($t['ID'], $t['T'], $no, $site, 'C', 'WO Closed', $empCode);
            }
        }
    }

    oci_commit($sql___func___con);
    apiResponse(true, count($ok) . " work order(s) closed.", ['date' => $date, 'orders' => eppCwoOrders($site, $fr, $date)]);
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("saveCloseWo: " . $e->getMessage());
    apiResponse(false, "Unable to close the work orders. Please try again.", null, 500);
}
