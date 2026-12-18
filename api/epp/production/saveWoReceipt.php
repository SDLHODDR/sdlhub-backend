<?php
/*
 * Work Order Receipt: the changes, from its tasks.
 * Request:  POST { action: "save", task, date, lotNo, quantity }   the "rec_wo" task's receipt (new or New)
 *           POST { action: "send", task }                          Send For Authorization (raises "conf_rec_wo")
 *           POST { action: "receive", task, final: bool }          the "conf_rec_wo" task's Partial / Final Receipt
 * Response: the task's view, as getWoReceipt.php?task= ({ view })
 * Errors:   date, lotNo, quantity
 */

require_once __DIR__ . "/woReceiptCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppWrcAccess($empCode);
    $site = eppAdiSite();
    $action = (string)($data['action'] ?? '');
    $taskId = trim((string)($data['task'] ?? ''));
    $by = mb_substr(mb_strtoupper($empCode), 0, 10);
    $num = fn($b) => eppItemNumSql($b);

    [$task, $wo, $item, $rcp] = eppWrcFromTask($taskId, $empCode);
    $view = eppWrcView($wo, $item, $rcp, $task);
    $no = eppWoTrim($wo['WORK_ORDER']);
    if (eppWoTrim($wo['SITE_CODE']) !== $site) {
        apiResponse(false, "This work order belongs to " . eppWoTrim($wo['SITE_CODE']) . ". Please choose that company.", null, 400);
    }
    $need = $action === 'receive' ? 'confirm' : 'edit';
    if ($view['can'] !== $need) {
        $st = $rcp ? (EPP_WRC_STATUS[eppWoTrim($rcp['ST'])] ?? '') : '';
        apiResponse(false, $task['status'] !== 'O' ? "This task is already closed." : (!$task['canDecide'] ? "You can't act on this task."
            : "This receipt is {$st} and can't be " . ($need === 'edit' ? 'changed' : 'received') . " here."), null, 409);
    }
    if ($view['blocked'] !== '') {
        apiResponse(false, $view['blocked'] . '.', null, 400);
    }
    $message = '';

    if ($action === 'save') {
        $date = eppAdiDate($data['date'] ?? '');
        $qty = eppAdiQty($data['quantity'] ?? '');
        $lotIn = mb_strtoupper(eppAdiText($data['lotNo'] ?? ''));
        [$year, $fr, $to] = eppAdiYear();
        $si = eppWrcSiteItem($item, $site);
        $errors = [];
        if ($date === '') {
            $errors['date'] = "Please enter the date.";
        } elseif (($fr !== '' && $date < $fr) || ($to !== '' && $date > $to)) {
            $errors['date'] = "The date must be in the chosen year.";
        } elseif ($date < (string)$wo['ORD_ISO']) {
            $errors['date'] = "The date can't be before the work order's date.";
        }
        if ($qty === '') {
            $errors['quantity'] = "Please enter a quantity above 0 (up to 3 decimals).";
        } elseif (strtoupper(eppWoTrim($si['UNIT'])) === 'NOS' && floor((float)$qty) != (float)$qty) {
            $errors['quantity'] = "The quantity of a NOS item must be a whole number.";
        }
        if (mb_strlen($lotIn) > eppWrcLotMax()) {
            $errors['lotNo'] = "The lot number can be at most " . eppWrcLotMax() . " characters.";
        }
        if ($errors) {
            apiResponse(false, reset($errors), null, 400, $errors);
        }
        $rate = $view['rate'];
        if ((float)$rate <= 0) {
            apiResponse(false, "Rate 0, Invalid Receipt.", null, 400);
        }
        $amount = number_format((float)$qty * (float)$rate, 2, '.', '');
        $bom = eppWoTrim($wo['BOM_CODE']);

        if ($rcp) {
            $b = [':p_date' => $date, ':p_lot' => $lotIn === '' ? null : $lotIn, ':p_qty' => $qty, ':p_rate' => $rate, ':p_amt' => $amount, ':p_bom' => $bom,
                  ':p_unit' => eppWoTrim($si['UNIT']) ?: null, ':p_by' => $by, ':p_id' => eppWoTrim($rcp['TRAN_ID'])];
            eppTaskExec(
                "UPDATE BCS_WO_RECEIPT SET TRAN_DATE = TO_DATE(:p_date, 'YYYY-MM-DD'), DATE_START = TO_DATE(:p_date, 'YYYY-MM-DD'), LOT_NO = :p_lot,
                        QUANTITY = {$num(':p_qty')}, RATE = {$num(':p_rate')}, AMOUNT = {$num(':p_amt')}, REMARKS = :p_bom, UNIT = :p_unit,
                        MFG_DATE = TO_DATE(:p_date, 'YYYY-MM-DD'), CHG_ON = SYSDATE, CHG_BY = :p_by
                  WHERE TRAN_ID = :p_id AND NVL(CONFIRMED, 'N') = 'N'",
                $b
            );
        } else {
            // The lot of a new receipt, as the old page (WO_AUTO_LOT_NO and the site item); else the one typed.
            $kind = eppWrcLocKind($si);
            $lot = '';
            $auto = eppWrcAutoLot($site) === 'Y';
            if (!$auto || ($kind === 'APRV')) {
                $lot = eppWoTrim(multiRec("SELECT utility_proc.get_wo_lot_no(:p_site, TO_DATE(:p_date, 'YYYY-MM-DD')) AS L FROM DUAL",
                    [':p_site' => $site, ':p_date' => $date])[0]['L'] ?? '');
            } elseif ($kind === 'INSP' && $si['GEN'] === 'Y') {
                $prefix = eppWoTrim(multiRec("SELECT DOC_PREFIX FROM BCS_ACCT_PERIOD WHERE TO_DATE(:p_date, 'YYYY-MM-DD') BETWEEN FR_DATE AND TO_DATE AND ROWNUM = 1",
                    [':p_date' => $date])[0]['DOC_PREFIX'] ?? '');
                $res = eppPurPlsql(
                    "DECLARE l_lot VARCHAR2(30); l_mfg DATE; l_exp DATE;
                     BEGIN utility_proc.get_prod_lot_no(TO_DATE(:p_date, 'YYYY-MM-DD'), :p_no, :p_site, :p_pre, l_lot, l_mfg, l_exp); :o_lot := l_lot; END;",
                    [':p_date' => $date, ':p_no' => $no, ':p_site' => $site, ':p_pre' => $prefix],
                    [':o_lot']
                );
                $lot = eppWoTrim($res[':o_lot'] ?? '');
                $b = [':p_site' => $site, ':p_item' => $item];
                eppTaskExec("UPDATE BCS_SITE_ITEMS SET LAST_LOT_SEQ = NVL(LAST_LOT_SEQ, 0) + 1 WHERE SITE_CODE = :p_site AND ITEM_CODE = :p_item", $b);
            }
            if ($lot === '') {
                $lot = $lotIn;
            }
            $tran = eppWoTrim(multiRec("SELECT utility_proc.get_tranId(:p_site, :p_yr, 'WR') AS T FROM DUAL", [':p_site' => $site, ':p_yr' => $year])[0]['T'] ?? '');
            if ($tran === '') {
                eppAdiFail("Unable to make the receipt number (series WR of {$site}, year {$year}).");
            }
            $b = [
                ':p_id' => $tran, ':p_date' => $date, ':p_site' => $site, ':p_no' => $no, ':p_item' => $item,
                ':p_loc' => eppWrcLoc($si, $kind) ?: null, ':p_lot' => $lot === '' ? null : mb_strtoupper($lot), ':p_qty' => $qty, ':p_rate' => $rate,
                ':p_unit' => eppWoTrim($si['UNIT']) ?: null, ':p_bom' => $bom, ':p_aprv' => eppWrcLoc($si, 'APRV') ?: null, ':p_by' => $by,
                ':p_amt' => $amount, ':p_type' => $view['order']['byProduct'] !== '' ? 'B' : 'F', ':p_qc' => $si['QC'], ':p_task' => $task['id'],
            ];
            eppTaskExec(
                "INSERT INTO BCS_WO_RECEIPT (TRAN_ID, TRAN_DATE, SITE_CODE, WORK_ORDER, DATE_START, ITEM_CODE, LOC_CODE, LOT_NO, QUANTITY, RATE, UNIT,
                                             REMARKS, LOC_CODE_APRV, CHG_ON, CHG_BY, CONFIRMED, AMOUNT, MFG_DATE, TRAN_TYPE, QC_REQD, TASK_ID)
                 VALUES (:p_id, TO_DATE(:p_date, 'YYYY-MM-DD'), :p_site, :p_no, TO_DATE(:p_date, 'YYYY-MM-DD'), :p_item, :p_loc, :p_lot,
                         {$num(':p_qty')}, {$num(':p_rate')}, :p_unit, :p_bom, :p_aprv, SYSDATE, :p_by, 'N', {$num(':p_amt')},
                         TO_DATE(:p_date, 'YYYY-MM-DD'), :p_type, :p_qc, TO_NUMBER(:p_task))",
                $b
            );
        }
        $message = "Saved.";
    } elseif ($action === 'send') {
        if (!$rcp) {
            apiResponse(false, "Please save the receipt first.", null, 400);
        }
        $si = eppWrcSiteItem($item, $site);
        if (eppWoTrim($rcp['LOT_NO']) === '' && !eppWrcLotFromQc($si, $site)) {
            apiResponse(false, "Please Enter Lot No.", null, 400, ['lotNo' => "Please enter the lot number, then Save."]);
        }
        $tranId = eppWoTrim($rcp['TRAN_ID']);
        $b = [':p_id' => $tranId];
        eppTaskExec("UPDATE BCS_WO_RECEIPT SET CONFIRMED = 'T' WHERE TRAN_ID = :p_id AND NVL(CONFIRMED, 'N') = 'N'", $b);
        $m = eppTaskMaster(EPP_WRC_CONF);
        if (!$m) {
            eppAdiFail("The \"" . EPP_WRC_CONF . "\" task isn't set up (BCS_TASK_MASTER).");
        }
        eppWoTaskAdd($m, $tranId, "{$item} - " . eppWoTrim($si['DESCR']), (string)$rcp['DT'], eppWoTrim($si['ITEM_SER']), $site, $empCode,
            ['ref' => $task['id'], 'udf2' => $item]);
        $message = "Sent for authorization.";
    } elseif ($action === 'receive') {
        eppWrcReceive($task, $wo, $rcp, !empty($data['final']), $empCode);
        $message = !empty($data['final']) ? "Final receipt done." : "Partial receipt done.";
    } else {
        apiResponse(false, "Invalid action.", null, 400);
    }

    oci_commit($sql___func___con);
    [$task, $wo, $item, $rcp] = eppWrcFromTask($taskId, $empCode);
    apiResponse(true, $message, ['view' => eppWrcView($wo, $item, $rcp, $task), 'task' => $task]);
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("saveWoReceipt: " . $e->getMessage());
    apiResponse(false, "Unable to save the work order receipt. Please try again.", null, 500);
}
