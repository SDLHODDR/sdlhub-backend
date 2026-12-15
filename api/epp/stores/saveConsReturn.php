<?php
/*
 * Consumption Return: saves a new return, or a New one, with its lots; optionally sends it for authorization.
 * Request:  POST { tranId?, itemCode, tranDate, remarks, lots: [{ key, quantity }], send? }
 * Response: the return, as getConsReturn.php's { ret, lines }; field errors { itemCode, tranDate, remarks, lots, <key> }
 *
 * A new return's number comes from utility_proc.get_tranId(site, year, 'RC'). The item can't change once saved. The lots
 * must be of one consumption order (the return's CONS_ORDER) and replace the return's lines. send: also raises the "co_isret_conf" task (the old Send For Authorization, which sent what
 * was last saved, not what was on the screen).
 */

require_once __DIR__ . "/consReturnCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppCrtAccess($empCode, true);
    $site = eppAdiSite();
    [$year, $fr, $to] = eppAdiYear();
    $id = mb_strtoupper(trim((string)($data['tranId'] ?? '')));
    $item = mb_strtoupper(trim((string)($data['itemCode'] ?? '')));
    $date = eppAdiDate($data['tranDate'] ?? '');
    $remarks = mb_strtoupper(eppAdiText($data['remarks'] ?? ''));
    $send = !empty($data['send']);

    $old = $id !== '' ? eppCrtEditable($id, $site) : null;
    if ($old) {
        $b = [':p_id' => $id];
        eppTaskExec("UPDATE BCS_CONS_ISSUE SET TRAN_ID = TRAN_ID WHERE TRAN_ID = :p_id", $b); // two users changing it at once
        $old = eppCrtEditable($id, $site);
        $item = trim((string)$old['ITEM_CODE']) ?: $item;
    } elseif ($year === '') {
        apiResponse(false, "Please choose the EPP year first.", null, 400);
    }

    $errors = [];
    if ($item === '') {
        $errors['itemCode'] = "Please select the item.";
    }
    if ($date === '') {
        $errors['tranDate'] = "Please enter the date.";
    } elseif (($fr !== '' && $date < $fr) || ($to !== '' && $date > $to)) {
        $errors['tranDate'] = "The date must be in the chosen year.";
    } elseif ($date > date('Y-m-d')) {
        $errors['tranDate'] = "The date can't be in the future.";
    }
    if ($remarks === '') {
        $errors['remarks'] = "Please enter the remarks.";
    } elseif (mb_strlen($remarks) > EPP_CRT_REMARKS_MAX) {
        $errors['remarks'] = "Remarks can be at most " . EPP_CRT_REMARKS_MAX . " characters.";
    }

    $wanted = [];
    foreach (is_array($data['lots'] ?? null) ? $data['lots'] : [] as $l) {
        if (is_array($l) && trim((string)($l['key'] ?? '')) !== '') {
            $wanted[trim((string)$l['key'])] = trim((string)($l['quantity'] ?? ''));
        }
    }
    if (!$wanted) {
        $errors['lots'] = "Please tick the lots to return.";
    }
    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }

    // The issued lots, read after locking their orders: what other returns have can't change until this is saved.
    eppCrtLockOrders(array_map(fn($k) => explode('|', (string)$k)[0], array_keys($wanted)), $item);
    $issued = eppCrtIssued($site, $item, $id);
    $lines = [];
    foreach ($wanted as $key => $raw) {
        $key = (string)$key;
        $from = $issued[$key] ?? null;
        if (!$from) {
            $errors['lots'] = "A ticked lot isn't among the item's issued lots any more. Please open the return again.";
            continue;
        }
        $qty = eppAdiQty($raw);
        if ($qty === '') {
            $errors[$key] = "Please enter a quantity above 0 (up to 3 decimals).";
        } elseif ((float)$qty > (float)$from['maxReturn']) {
            $errors[$key] = "At most {$from['maxReturn']} can be returned.";
        } elseif ($date < $from['issuedOn']) {
            $errors[$key] = "Issued on " . date('d-M-Y', strtotime($from['issuedOn'])) . ", after the return's date.";
        }
        $lines[] = $from + ['qty' => $qty];
    }
    $orders = array_unique(array_column($lines, 'consOrder'));
    if (!$errors && count($orders) > 1) {
        $errors['lots'] = "A return is for one consumption order. Please make a return for each of " . implode(', ', $orders) . ".";
    }
    if ($errors) {
        apiResponse(false, $errors['lots'] ?? "Please check the return quantities.", null, 400, $errors);
    }

    $si = multiRec(
        "SELECT S.UNIT, S.LOC_CODE_APRV, I.DESCR FROM BCS_SITE_ITEMS S JOIN BCS_ITEM I ON I.ITEM_CODE = S.ITEM_CODE
          WHERE S.ITEM_CODE = :p_item AND S.SITE_CODE = :p_site",
        [':p_item' => $item, ':p_site' => $site]
    )[0] ?? null;
    if (!$si) {
        apiResponse(false, "{$item} isn't an item of this company.", null, 400);
    }

    $by = mb_substr(mb_strtoupper($empCode), 0, 10);
    $order = $lines[0]['consOrder'];
    $ser = $lines[0]['itemSer'];
    $net = 0.0;
    foreach ($lines as $l) {
        $net += round((float)$l['qty'] * (float)$l['rate'], 2);
    }
    $netText = number_format($net, 2, '.', '');
    if ($old) {
        $b = [':p_no' => $order, ':p_dt' => $date, ':p_rem' => $remarks, ':p_ser' => $ser, ':p_net' => $netText, ':p_by' => $by, ':p_id' => $id];
        eppTaskExec(
            "UPDATE BCS_CONS_ISSUE SET CONS_ORDER = :p_no, ISSUE_DATE = TO_DATE(:p_dt, 'YYYY-MM-DD'), REMARKS = :p_rem, ITEM_SER = :p_ser,
                    NET_AMT = " . eppItemNumSql(':p_net') . ", CHG_ON = SYSDATE, CHG_BY = :p_by
              WHERE TRAN_ID = :p_id AND TRAN_TYPE = 'R'",
            $b
        );
        $b = [':p_id' => $id];
        eppTaskExec("DELETE FROM BCS_CONS_ISSUE_DETAILS WHERE TRAN_ID = :p_id", $b);
    } else {
        $n = multiRec("SELECT utility_proc.get_tranId(:p_site, :p_yr, :p_ser) AS NO FROM DUAL",
            [':p_site' => $site, ':p_yr' => $year, ':p_ser' => EPP_CRT_SERIES]);
        $id = trim((string)($n[0]['NO'] ?? ''));
        if ($id === '') {
            error_log("saveConsReturn: utility_proc.get_tranId('{$site}', '{$year}', '" . EPP_CRT_SERIES . "') returned no number");
            oci_rollback($sql___func___con);
            apiResponse(false, "Unable to generate the return number for {$site} (transaction series " . EPP_CRT_SERIES . "). "
                . "Please check its number series set-up.", null, 500);
        }
        $emp = multiRec("SELECT DEPT_CODE FROM BCS_EMPLOYEE WHERE EMP_CODE = :p_emp", [':p_emp' => $empCode]);
        $b = [
            ':p_id' => $id, ':p_no' => $order, ':p_site' => $site, ':p_ser' => $ser, ':p_dt' => $date, ':p_emp' => $by, ':p_rem' => $remarks,
            ':p_dept' => trim((string)($emp[0]['DEPT_CODE'] ?? '')), ':p_net' => $netText, ':p_by' => $by,
        ];
        eppTaskExec(
            "INSERT INTO BCS_CONS_ISSUE (TRAN_ID, CONS_ORDER, SITE_CODE, ITEM_SER, LOC_CODE, TRAN_TYPE, ISSUE_DATE, EMP_CODE,
                                         REMARKS, CONF_DATE, DEPT_CODE, NET_AMT, CONFIRMED, TASK_ID, CHG_ON, CHG_BY)
             VALUES (:p_id, :p_no, :p_site, :p_ser, NULL, 'R', TO_DATE(:p_dt, 'YYYY-MM-DD'), :p_emp,
                     :p_rem, NULL, :p_dept, " . eppItemNumSql(':p_net') . ", 'N', NULL, SYSDATE, :p_by)",
            $b
        );
    }
    foreach ($lines as $l) {
        $b = [
            ':p_id' => $id, ':p_item' => $item, ':p_loc' => trim((string)$si['LOC_CODE_APRV']),
            ':p_lot' => $l['lot'], ':p_bin' => $l['bin'], ':p_qty' => $l['qty'], ':p_rate' => $l['rate'],
            ':p_amt' => number_format(round((float)$l['qty'] * (float)$l['rate'], 2), 2, '.', ''),
            ':p_unit' => trim((string)$si['UNIT']),
        ];
        $amt = eppItemNumSql(':p_amt');
        eppTaskExec(
            "INSERT INTO BCS_CONS_ISSUE_DETAILS (TRAN_ID, ITEM_CODE, LOC_CODE, LOT_NO, BIN_NO, QUANTITY, RATE,
                                                 NET_AMT, AMOUNT, UNIT)
             VALUES (:p_id, :p_item, :p_loc, :p_lot, :p_bin, " . eppItemNumSql(':p_qty') . ", " . eppCrtBindSql(':p_rate') . ",
                     {$amt}, {$amt}, :p_unit)",
            $b
        );
    }
    $msg = "Consumption return {$id} " . ($old ? "updated." : "saved.");

    if ($send) {
        $taskId = eppTaskRaise(EPP_CRT_TASK, $id, $item . ' - ' . trim((string)$si['DESCR']), $empCode);
        if ($taskId === null) {
            oci_rollback($sql___func___con);
            apiResponse(false, "The \"" . EPP_CRT_TASK . "\" task isn't set up (BCS_TASK_MASTER). Please contact the administrator.", null, 400);
        }
        $b = [':p_task' => $taskId, ':p_id' => $id];
        eppTaskExec("UPDATE BCS_CONS_ISSUE SET CONFIRMED = 'T', TASK_ID = TO_NUMBER(:p_task) WHERE TRAN_ID = :p_id", $b);
        $msg = "Consumption return {$id} sent for authorization.";
    }
    oci_commit($sql___func___con);

    apiResponse(true, $msg, eppCrtLoad($id));
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("saveConsReturn: " . $e->getMessage());
    apiResponse(false, "Unable to save the consumption return. Please try again.", null, 500);
}
