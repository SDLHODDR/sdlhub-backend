<?php
/*
 * Work Order Issue: Save, or Send For Authorization (saves, allocates the stock and raises the "mat_wo" task).
 * Request:  POST { taskId (the "iss_wo" task), date, remarks, lots: [{ key: "item|lot|bin", quantity }], send? }
 * Response: the issue, as getWoIssue.php?task=
 * Errors:   date, remarks, lots, item_<code>, lot_<key>
 */

require_once __DIR__ . "/woIssueCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppWiAccess($empCode, false, EPP_WI_TASK);
    $site = eppAdiSite();
    $taskId = trim((string)($data['taskId'] ?? ''));
    $send = !empty($data['send']);
    [$task, $wo, $opr] = eppWiFromTask($taskId, $empCode, true);
    $no = eppWoTrim($wo['WORK_ORDER']);

    // One user at a time on the order's issues (held until the end of this save).
    $b = [':p_no' => $no];
    eppTaskExec("UPDATE BCS_WORK_ORDER SET WORK_ORDER = WORK_ORDER WHERE WORK_ORDER = :p_no", $b);
    $issue = eppWiOpenIssue($no, $opr);
    if ($issue && eppWiStatus($issue) !== 'N') {
        apiResponse(false, "Issue " . eppWoTrim($issue['TRAN_ID']) . " of this operation is already sent for authorization.", null, 409);
    }

    $date = eppAdiDate($data['date'] ?? '');
    $remarks = mb_strtoupper(eppAdiText($data['remarks'] ?? ''));
    $errors = array_filter(['date' => eppWiDateError($date, 'issue date')]);
    if ($remarks === '') {
        $errors['remarks'] = "Please enter the remarks.";
    } elseif (mb_strlen($remarks) > eppWiRemarksMax()) {
        $errors['remarks'] = "The remarks can be at most " . eppWiRemarksMax() . " characters.";
    }
    $lines = [];
    if (!isset($errors['date'])) {
        $want = [];
        foreach (is_array($data['lots'] ?? null) ? $data['lots'] : [] as $l) {
            $want[(string)($l['key'] ?? '')] = trim((string)($l['quantity'] ?? ''));
        }
        $locs = array_column(eppWiNeeds($wo, $opr, eppWoTrim($issue['TRAN_ID'] ?? '')), 'loc', 'itemCode');
        foreach ($want ? eppWiItems($wo, $opr, $issue, $date) : [] as $m) {
            $total = 0.0;
            foreach ($m['lots'] as $s) {
                if (!isset($want[$s['key']])) {
                    continue;
                }
                $qty = eppAdiQty($want[$s['key']]);
                unset($want[$s['key']]);
                if ($qty === '') {
                    $errors["lot_{$s['key']}"] = "Please enter a quantity above 0 (up to 3 decimals).";
                } elseif ((float)$qty > (float)$s['stock'] + 0.0005) {
                    $errors["lot_{$s['key']}"] = "Quantity greater than lot quantity ({$s['stock']}).";
                } else {
                    $total += (float)$qty;
                    $lines[] = ['itemCode' => $m['itemCode'], 'lot' => $s['lot'], 'bin' => $s['bin'], 'quantity' => eppWoQ3($qty), 'rate' => $s['rate'],
                        'loc' => $locs[$m['itemCode']] ?? ''];
                }
            }
            if (round($total, 3) > (float)$m['maxQty']) {
                $errors["item_{$m['itemCode']}"] = "Issue quantity greater than item quantity: at most {$m['maxQty']} {$m['unit']}.";
            }
        }
        foreach (array_keys($want) as $key) {
            $errors["lot_{$key}"] = "This lot has no stock on the date any more. Please click Get Data again.";
        }
        if (!$lines && !$errors) {
            $errors['lots'] = "Please tick the lots to issue.";
        }
    }
    if ($errors) {
        oci_rollback($sql___func___con);
        apiResponse(false, reset($errors), null, 400, $errors);
    }

    $by = mb_substr(mb_strtoupper($empCode), 0, 10);
    if ($issue) {
        $id = eppWoTrim($issue['TRAN_ID']);
        $b = [':p_dt' => $date, ':p_rem' => $remarks, ':p_task' => $taskId, ':p_by' => $by, ':p_id' => $id];
        eppTaskExec(
            "UPDATE BCS_WORK_ORDER_ISSUE SET TRAN_DATE = TO_DATE(:p_dt, 'YYYY-MM-DD'), REMARKS = :p_rem, TASK_ID = TO_NUMBER(:p_task), CHG_ON = SYSDATE, CHG_BY = :p_by
              WHERE TRAN_ID = :p_id",
            $b
        );
    } else {
        $id = eppWiInsert(['date' => $date, 'wo' => $wo, 'opr' => $opr, 'remarks' => $remarks, 'type' => 'I', 'taskId' => $taskId], $site, $empCode);
    }
    eppWiSaveLines($id, $site, $lines);

    $msg = "Issue {$id} saved.";
    if ($send) {
        eppWiStock('alloc', $id, $site, $date, $lines);
        $type = eppWoTrim($wo['ORDER_TYPE']);
        $item = eppWoTrim($wo['ITEM_CODE']);
        $m = multiRec(
            "SELECT I.DESCR, (SELECT MAX(S.ITEM_SER) FROM BCS_SITE_ITEMS S WHERE S.ITEM_CODE = I.ITEM_CODE AND S.SITE_CODE = :p_site) AS SER FROM BCS_ITEM I WHERE I.ITEM_CODE = :p_item",
            [':p_item' => $item, ':p_site' => $site]
        )[0] ?? [];
        $newTask = eppWiRaise(EPP_WI_AUTH, $id, eppWoTrim($m['DESCR'] ?? '') . ',' . ($type === 'R' ? '(REPROCESS)' : '') . " OPERATION : {$opr}",
            $type === 'S' ? 'CONTRACT' : eppWoTrim($m['SER'] ?? ''), $taskId, $empCode);
        $b = [':p_opr' => $opr, ':p_id' => $newTask];
        eppTaskExec("UPDATE BCS_USER_TASKS SET UDF_1 = :p_opr WHERE ID = TO_NUMBER(:p_id)", $b);
        $b = [':p_id' => $id];
        eppTaskExec("UPDATE BCS_WORK_ORDER_ISSUE SET STATUS = 'T' WHERE TRAN_ID = :p_id", $b);
        $msg = "Issue {$id} sent for authorization.";
    }
    oci_commit($sql___func___con);

    apiResponse(true, $msg, eppWiView($wo, $opr, eppWiById($id), $task));
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("saveWoIssue: " . $e->getMessage());
    apiResponse(false, "Unable to save the issue. Please try again.", null, 500);
}
