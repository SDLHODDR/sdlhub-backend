<?php
/*
 * Work Order: Create Work Order (pending, with its "pnd_wo" task).
 * Request:  POST { type, bomCode, operation, date, quantity }
 * Response: the order, as getWorkOrder.php's { order, bom, lines }
 */

require_once __DIR__ . "/workOrderCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    $type = eppWoType($data['type'] ?? '');
    eppWoAccess($empCode, $type, true);
    $site = eppAdiSite();
    [$bom, $opr, $date, $qty] = eppWoCheck($data, $site, $type);
    $lines = eppWoMaterials(eppWoBomLines($bom['bomCode'], $opr, $date), $bom['bomCode'], $qty, $bom['batchQty'], $site, $date);
    if (!$lines) {
        apiResponse(false, "The BOM has no materials from this operation on that date.", null, 400);
    }

    [$year] = eppAdiYear();
    $no = trim((string)(multiRec("SELECT utility_proc.get_tranId(:p_site, :p_yr, 'WO') AS NO FROM DUAL", [':p_site' => $site, ':p_yr' => $year])[0]['NO'] ?? ''));
    if ($no === '') {
        error_log("createWorkOrder: utility_proc.get_tranId('{$site}', '{$year}', 'WO') returned no order number");
        apiResponse(false, "Unable to generate the work order number for {$site} (transaction series WO). Please check its number series set-up.", null, 500);
    }

    $num = fn($b) => eppItemNumSql($b);
    $by = mb_substr(mb_strtoupper($empCode), 0, 10);
    $b = [
        ':p_no' => $no, ':p_type' => $type, ':p_item' => $bom['itemCode'], ':p_site' => $site, ':p_qty' => $qty, ':p_date' => $date,
        ':p_bom' => $bom['bomCode'], ':p_days' => (string)$bom['days'], ':p_batch' => $bom['batchQty'], ':p_opr' => $opr, ':p_by' => $by,
    ];
    eppTaskExec(
        "INSERT INTO BCS_WORK_ORDER (WORK_ORDER, ORDER_TYPE, ITEM_CODE, SITE_CODE, QUANTITY, ORD_DATE, BOM_CODE, DUE_DATE, STATUS, STATUS_DATE,
                                     CHG_ON, CHG_BY, COMMENTS, CURRENT_BATCH_QTY, LAST_OPERATION)
         VALUES (:p_no, :p_type, :p_item, :p_site, {$num(':p_qty')}, TO_DATE(:p_date, 'YYYY-MM-DD'), :p_bom,
                 TRUNC(TO_DATE(:p_date, 'YYYY-MM-DD') + {$num(':p_days')}), 'T', SYSDATE, SYSDATE, :p_by, 'Auto Generated WO', {$num(':p_batch')}, {$num(':p_opr')})",
        $b
    );
    foreach ($lines as $l) {
        $b = [
            ':p_no' => $no, ':p_opr' => $l['operation'], ':p_item' => $l['itemCode'], ':p_site' => $site, ':p_qty' => $l['required'],
            ':p_unit' => $l['unit'] === '' ? null : $l['unit'], ':p_by' => $by,
        ];
        eppTaskExec(
            "INSERT INTO BCS_WORK_ORDER_DETAILS (WORK_ORDER, OPERATION, ITEM_CODE, SITE_CODE, QUANTITY, UNIT, ALLOC_QTY, CHG_ON, CHG_BY)
             VALUES (:p_no, {$num(':p_opr')}, :p_item, :p_site, {$num(':p_qty')}, :p_unit, 0, SYSDATE, :p_by)",
            $b
        );
    }
    $taskId = eppTaskRaise(EPP_WO_TASK, $no, "{$bom['bomCode']} - {$bom['descr']}", $empCode);
    if ($taskId === null) {
        eppAdiFail("The \"" . EPP_WO_TASK . "\" task isn't set up (BCS_TASK_MASTER).");
    }
    eppWoTaskMore($taskId, $bom['itemSer']);
    oci_commit($sql___func___con);

    apiResponse(true, "Work order {$no} created and sent for authorization.", eppWoLoad($no));
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("createWorkOrder: " . $e->getMessage());
    apiResponse(false, "Unable to create the work order. Please try again.", null, 500);
}
