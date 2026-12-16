<?php
/*
 * WO Issue Return: Save, or Send For Authorization (saves and raises the "mat_wo_ret" task).
 * Request:  POST { id ('' = new), workOrder, remarks, lots: [{ key: "item|lot|bin", quantity }], send? }
 * Response: the return, as getWoIssueReturn.php?id=
 * Errors:   workOrder, date, remarks, lots, lot_<key>
 */

require_once __DIR__ . "/woIssueReturnCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppWrAccess($empCode, true);
    $site = eppAdiSite();
    $id = mb_strtoupper(trim((string)($data['id'] ?? '')));
    $send = !empty($data['send']);
    $no = mb_strtoupper(trim((string)($data['workOrder'] ?? '')));
    if ($id !== '') {
        $no = eppWoTrim(eppWrById($id)['WORK_ORDER'] ?? '');
        if ($no === '') {
            apiResponse(false, "Return {$id} wasn't found.", null, 404);
        }
    }
    if ($no === '') {
        apiResponse(false, "Please choose the work order.", null, 400, ['workOrder' => "Please choose the work order."]);
    }

    // One user at a time on the order's issues and returns (held until the end of this save).
    $b = [':p_no' => $no];
    eppTaskExec("UPDATE BCS_WORK_ORDER SET WORK_ORDER = WORK_ORDER WHERE WORK_ORDER = :p_no", $b);
    $stop = function (string $message, int $code, ?array $errors = null) use ($sql___func___con) {
        oci_rollback($sql___func___con);
        apiResponse(false, $message, null, $code, $errors);
    };
    $ret = $id !== '' ? eppWrById($id) : null;
    if ($id !== '' && (!$ret || eppWoTrim($ret['SITE_CODE']) !== $site)) {
        $stop("Return {$id} wasn't found for the chosen company.", 404);
    }
    if ($ret && eppWiStatus($ret) !== 'N') {
        $stop("Return {$id} is " . EPP_WI_STATUS[eppWiStatus($ret)] . " and can't be changed.", 409);
    }
    $wo = eppWrOrders($site, $no) ? eppWoRow($no) : null;
    if (!$wo) {
        $error = "Materials can't be returned from work order {$no}: it isn't released, is fully received or has no authorized issue.";
        $stop($error, 400, ['workOrder' => $error]);
    }

    // As the old page, a return is dated the day it is made.
    $date = $ret ? (string)$ret['DT'] : date('Y-m-d');
    $remarks = mb_strtoupper(eppAdiText($data['remarks'] ?? ''));
    $errors = array_filter(['date' => eppWiDateError($date, 'return date')]);
    if ($remarks === '') {
        $errors['remarks'] = "Please enter the remark.";
    } elseif (mb_strlen($remarks) > eppWiRemarksMax()) {
        $errors['remarks'] = "The remark can be at most " . eppWiRemarksMax() . " characters.";
    }
    $issued = eppWrIssued($no, $site, $id);
    $lines = [];
    foreach (is_array($data['lots'] ?? null) ? $data['lots'] : [] as $l) {
        $key = (string)($l['key'] ?? '');
        $from = $issued[$key] ?? null;
        $qty = eppAdiQty($l['quantity'] ?? '');
        if (!$from) {
            $errors["lot_{$key}"] = "This lot isn't in an authorized issue of the work order. Please untick it.";
        } elseif ($qty === '') {
            $errors["lot_{$key}"] = "Please enter a quantity above 0 (up to 3 decimals).";
        } elseif (round((float)$qty, 3) > (float)$from['max']) {
            $errors["lot_{$key}"] = "Maximum return quantity: {$from['max']}.";
        } else {
            $lines[$key] = ['itemCode' => $from['itemCode'], 'loc' => $from['loc'], 'lot' => $from['lot'], 'bin' => $from['bin'],
                'quantity' => eppWoQ3($qty), 'rate' => $from['rate']];
        }
    }
    if (!$lines && !$errors) {
        $errors['lots'] = "Please tick the lots returned.";
    }
    if ($errors) {
        $stop(reset($errors), 400, $errors);
    }

    if ($ret) {
        $b = [':p_rem' => $remarks, ':p_by' => mb_substr(mb_strtoupper($empCode), 0, 10), ':p_id' => $id];
        eppTaskExec("UPDATE BCS_WORK_ORDER_ISSUE SET REMARKS = :p_rem, CHG_ON = SYSDATE, CHG_BY = :p_by WHERE TRAN_ID = :p_id", $b);
    } else {
        $id = eppWiInsert(['date' => $date, 'wo' => $wo, 'opr' => '1', 'remarks' => $remarks, 'type' => 'R', 'taskId' => null], $site, $empCode);
    }
    eppWiSaveLines($id, $site, array_values($lines), true);

    $msg = "Return {$id} saved.";
    if ($send) {
        $m = multiRec(
            "SELECT I.DESCR, (SELECT MAX(S.ITEM_SER) FROM BCS_SITE_ITEMS S WHERE S.ITEM_CODE = I.ITEM_CODE AND S.SITE_CODE = :p_site) AS SER FROM BCS_ITEM I WHERE I.ITEM_CODE = :p_item",
            [':p_item' => eppWoTrim($wo['ITEM_CODE']), ':p_site' => $site]
        )[0] ?? [];
        $taskId = eppWiRaise(EPP_WR_AUTH, $id, "{$no} - " . eppWoTrim($m['DESCR'] ?? ''), eppWoTrim($m['SER'] ?? ''), null, $empCode);
        $b = [':p_task' => $taskId, ':p_id' => $id];
        eppTaskExec("UPDATE BCS_WORK_ORDER_ISSUE SET STATUS = 'T', TASK_ID = TO_NUMBER(:p_task) WHERE TRAN_ID = :p_id", $b);
        $msg = "Return {$id} sent for authorization.";
    }
    oci_commit($sql___func___con);

    apiResponse(true, $msg, eppWrView($wo, eppWrById($id), true));
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("saveWoIssueReturn: " . $e->getMessage());
    apiResponse(false, "Unable to save the return. Please try again.", null, 500);
}
