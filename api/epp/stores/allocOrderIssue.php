<?php
/*
 * Allocation Order: issuing an order from its "item_issue" task (old item_issue.php task view / item_issue_sv.php
 * itemAllocation, delOrdIssue, authOrd, closeOrd).
 * Request:  POST { action: "allocate", id, taskId, itemCode, lot, bin, lines: [{ lineId, quantity }] }
 *             gives the item's order lines quantities from a lot / bin (up to what's left on each line and the bin's
 *             stock today less what is allocated on orders)
 *           POST { action: "deletePending", id, taskId, lineId }   drops a line's allocations not yet issued
 *           POST { action: "confirm", id, taskId }                  Confirm Issue (see allocOrderCommon.php)
 *           POST { action: "close", id, taskId, remarks }           Close Order: drops what isn't issued, closes the task
 * Response: the order, as getAllocOrder.php's { order, lines, issues, sfm } + task (the reloaded task) + issueId (confirm)
 *           message: on confirm, with anything SFM reported
 */

require_once __DIR__ . "/allocOrderCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppAloAccess($empCode);
    $action = (string)($data['action'] ?? '');
    $id = trim((string)($data['id'] ?? ''));
    $taskId = trim((string)($data['taskId'] ?? ''));
    $o = eppAloTaskFor($taskId, $empCode, $id);
    $site = trim((string)$o['SITE_CODE']);
    $by = mb_substr(mb_strtoupper($empCode), 0, 10);
    $num = fn($x) => eppItemNumSql($x);
    $issueId = '';
    $extra = '';

    eppAloLock($id);
    if ($action === 'allocate') {
        $item = mb_strtoupper(trim((string)($data['itemCode'] ?? '')));
        $lot = trim((string)($data['lot'] ?? ''));
        $bin = trim((string)($data['bin'] ?? ''));
        [$unit, $loc] = eppAloSiteItem($site, $item);
        $stock = null;
        foreach (eppAloItemStock($site, $item, $loc) as $s) {
            if ($s['lot'] === $lot && $s['bin'] === $bin) {
                $stock = $s;
            }
        }
        if (!$stock) {
            apiResponse(false, "Lot {$lot}, bin {$bin} of {$item} has no stock today.", null, 400, ['_' => "Lot {$lot}, bin {$bin} has no stock today."]);
        }
        $lines = [];
        foreach (eppAloLoad($id)['lines'] as $l) {
            if ($l['itemCode'] === $item) {
                $lines[$l['id']] = $l;
            }
        }
        $errors = [];
        $picked = [];
        $total = 0.0;
        foreach ((array)($data['lines'] ?? []) as $in) {
            $lineId = trim((string)($in['lineId'] ?? ''));
            $raw = trim((string)($in['quantity'] ?? ''));
            if ($raw === '') {
                continue;
            }
            if (!isset($lines[$lineId])) {
                $errors[$lineId] = "This line isn't on the order for {$item}.";
                continue;
            }
            $q = eppAloQty($raw);
            if ($q === '') {
                $errors[$lineId] = "Please enter a quantity above 0 (up to 2 decimals).";
            } elseif ((float)$q > (float)$lines[$lineId]['remaining'] + 0.0001) {
                $errors[$lineId] = "Only {$lines[$lineId]['remaining']} is left to issue on this line.";
            } else {
                $picked[$lineId] = $q;
                $total += (float)$q;
            }
        }
        if (!$errors && !$picked) {
            $errors['_'] = "Please enter the quantity for at least one line.";
        }
        if (!$errors && $total > (float)$stock['net'] + 0.0001) {
            $errors['_'] = "Only {$stock['net']} of lot {$lot}, bin {$bin} is free to allocate.";
        }
        if ($errors) {
            apiResponse(false, reset($errors), null, 400, $errors);
        }
        $rate = eppPurPlsql(
            "BEGIN :o_r := TO_CHAR(get_item_lot_costrate(:p_item, :p_site, :p_lot, :p_loc), 'TM9', 'NLS_NUMERIC_CHARACTERS=''.,'''); END;",
            [':p_item' => $item, ':p_site' => $site, ':p_lot' => $lot, ':p_loc' => $loc ?: null],
            [':o_r']
        );
        $rate = eppPoNumText($rate[':o_r']) ?: '0';
        foreach ($picked as $lineId => $q) {
            $b = [
                ':p_line' => $lineId, ':p_lot' => $lot, ':p_bin' => $bin, ':p_q' => $q, ':p_rate' => $rate,
                ':p_amt' => number_format(round((float)$q * (float)$rate, 2), 2, '.', ''), ':p_loc' => $loc ?: null,
                ':p_unit' => $unit ?: null,
            ];
            eppTaskExec(
                "INSERT INTO BCS_ITEM_ISSUE_DET (ISSUE_ID, ORDER_DET_ID, LOT_NO, BIN_NO, QUANTITY, RATE, AMOUNT, LOC_CODE, UNIT)
                 VALUES (NULL, TO_NUMBER(:p_line), :p_lot, :p_bin, {$num(':p_q')}, {$num(':p_rate')}, {$num(':p_amt')}, :p_loc, :p_unit)",
                $b
            );
        }
        $msg = "Allocated " . count($picked) . " line(s) from lot {$lot}, bin {$bin}.";
    } elseif ($action === 'deletePending') {
        $lineId = trim((string)($data['lineId'] ?? ''));
        $b = [':p_l' => ctype_digit($lineId) ? $lineId : '0', ':p_id' => $id];
        $n = eppTaskExec(
            "DELETE FROM BCS_ITEM_ISSUE_DET WHERE ISSUE_ID IS NULL AND ORDER_DET_ID = TO_NUMBER(:p_l)
                AND ORDER_DET_ID IN (SELECT ID FROM BCS_ITEM_ORDER_DET WHERE ORDER_ID = TO_NUMBER(:p_id))",
            $b
        );
        if ($n < 1) {
            apiResponse(false, "This line has nothing allocated to drop.", null, 409);
        }
        $msg = "Allocation dropped.";
    } elseif ($action === 'confirm') {
        $pending = multiRec(
            "SELECT I.ID, D.ITEM_CODE, D.EMP_CODE, I.LOT_NO, NVL(I.BIN_NO, 'NA') AS BIN_NO, I.LOC_CODE,
                    TO_CHAR(I.QUANTITY, 'TM9', 'NLS_NUMERIC_CHARACTERS=''.,''') AS QTY,
                    TO_CHAR(NVL(I.AMOUNT, 0), 'TM9', 'NLS_NUMERIC_CHARACTERS=''.,''') AS AMT
               FROM BCS_ITEM_ISSUE_DET I JOIN BCS_ITEM_ORDER_DET D ON D.ID = I.ORDER_DET_ID
              WHERE D.ORDER_ID = TO_NUMBER(:p_id) AND I.ISSUE_ID IS NULL
              ORDER BY I.ID",
            [':p_id' => $id]
        ) ?: [];
        if (!$pending) {
            apiResponse(false, "Please allocate lots to the lines first.", null, 400);
        }
        $today = date('Y-m-d');
        $total = 0.0;
        foreach ($pending as $p) {
            $item = trim((string)$p['ITEM_CODE']);
            $lot = trim((string)$p['LOT_NO']);
            $bin = trim((string)$p['BIN_NO']);
            $bind = [':p_date' => $today, ':p_item' => $item, ':p_site' => $site, ':p_lot' => $lot, ':p_bin' => $bin,
                     ':p_qty' => eppPoNumText($p['QTY']), ':p_loc' => trim((string)$p['LOC_CODE']) ?: null, ':p_id' => $id];
            $res = eppPurPlsql(
                "BEGIN :o_k := TO_CHAR(store_bin_proc.alloct_stock_bal(TO_DATE(:p_date, 'YYYY-MM-DD'), :p_item, :p_site, :p_lot,
                     :p_bin, {$num(':p_qty')}, :p_loc, :p_id, '" . EPP_ALO_REF . "')); END;",
                $bind,
                [':o_k']
            );
            $k = trim((string)$res[':o_k']);
            if ($k === '-1') {
                eppAdiFail("Unable to allocate the stock of {$item} (lot {$lot}, bin {$bin}).");
            }
            if ($k === '-8' || $k === '-9') {
                eppAdiFail("The allocated stock of {$item} (lot {$lot}, bin {$bin}) would go negative.");
            }
            $res = eppPurPlsql(
                "BEGIN :o_k := TO_CHAR(store_bin_proc.upd_stock_bal(TO_DATE(:p_date, 'YYYY-MM-DD'), :p_item, :p_site, :p_lot,
                     :p_bin, {$num(':p_qty')}, :p_loc, '" . EPP_ALO_REF . "', :p_id, TO_DATE(:p_date, 'YYYY-MM-DD'))); END;",
                $bind,
                [':o_k']
            );
            $k = trim((string)$res[':o_k']);
            if ($k === '-1') {
                eppAdiFail("Unable to issue the stock of {$item} (lot {$lot}, bin {$bin}).");
            }
            if ($k === '-8' || $k === '-9') {
                eppAdiFail("The stock of {$item} (lot {$lot}, bin {$bin}) would go negative.");
            }
            $total += (float)$p['AMT'];
        }

        $b = [':p_id' => $id, ':p_amt' => number_format($total, 2, '.', ''), ':p_by' => $by, ':p_new' => ''];
        eppTaskExec(
            "INSERT INTO BCS_ITEM_ISSUE (ORDER_ID, ISSUE_DATE, NET_AMT, CONFIRMED, CONF_DATE, CHG_ON, CHG_BY)
             VALUES (TO_NUMBER(:p_id), TRUNC(SYSDATE), {$num(':p_amt')}, 'Y', SYSDATE, SYSDATE, :p_by)
             RETURNING ID INTO :p_new",
            $b,
            [':p_new']
        );
        $issueId = trim((string)$b[':p_new']);
        $b = [':p_iss' => $issueId, ':p_id' => $id];
        eppTaskExec(
            "UPDATE BCS_ITEM_ISSUE_DET SET ISSUE_ID = TO_NUMBER(:p_iss)
              WHERE ISSUE_ID IS NULL AND ORDER_DET_ID IN (SELECT ID FROM BCS_ITEM_ORDER_DET WHERE ORDER_ID = TO_NUMBER(:p_id))",
            $b
        );

        // Outward references: one for the customer, else one per employee of this issue.
        $deptShort = eppAloDeptShort(trim((string)$o['CHG_BY']));
        $remarks = trim((string)$o['REMARKS']);
        $cust = trim((string)$o['CUST_CODE']);
        if ($cust !== '') {
            $c = multiRec("SELECT CUST_NAME, CITY FROM BCS_CUSTOMER WHERE CUST_CODE = :p_c", [':p_c' => $cust])[0] ?? [];
            $ref = eppAloOutwardRef($site, $deptShort, trim((string)($c['CUST_NAME'] ?? '')), trim((string)($c['CITY'] ?? '')), $remarks, $empCode);
            $b = [':p_ref' => $ref, ':p_iss' => $issueId];
            eppTaskExec("UPDATE BCS_ITEM_ISSUE SET REF_NO = :p_ref WHERE ID = TO_NUMBER(:p_iss)", $b);
        } else {
            $emps = multiRec(
                "SELECT DISTINCT D.EMP_CODE, E.EMP_FNAME || ' ' || E.EMP_LNAME AS NM, E.CUR_CITY
                   FROM BCS_ITEM_ISSUE_DET I JOIN BCS_ITEM_ORDER_DET D ON D.ID = I.ORDER_DET_ID
                   LEFT JOIN BCS_EMPLOYEE E ON E.EMP_CODE = D.EMP_CODE
                  WHERE I.ISSUE_ID = TO_NUMBER(:p_iss)
                  ORDER BY D.EMP_CODE",
                [':p_iss' => $issueId]
            ) ?: [];
            foreach ($emps as $e) {
                $emp = trim((string)$e['EMP_CODE']);
                $ref = eppAloOutwardRef($site, $deptShort, trim(preg_replace('/\s+/', ' ', (string)$e['NM'])), trim((string)$e['CUR_CITY']), $remarks, $empCode);
                $b = [':p_ref' => $ref, ':p_iss' => $issueId, ':p_id' => $id, ':p_emp' => $emp];
                eppTaskExec(
                    "UPDATE BCS_ITEM_ISSUE_DET SET REF_NO = :p_ref
                      WHERE ISSUE_ID = TO_NUMBER(:p_iss)
                        AND ORDER_DET_ID IN (SELECT ID FROM BCS_ITEM_ORDER_DET WHERE ORDER_ID = TO_NUMBER(:p_id) AND EMP_CODE = :p_emp)",
                    $b
                );
            }
        }

        // Everything ordered issued: the order and its task close.
        $left = multiRec(
            "SELECT NVL(SUM(D.QUANTITY), 0) - NVL((SELECT SUM(I.QUANTITY) FROM BCS_ITEM_ISSUE_DET I
                                                  JOIN BCS_ITEM_ORDER_DET X ON X.ID = I.ORDER_DET_ID
                                                 WHERE X.ORDER_ID = TO_NUMBER(:p_id) AND I.ISSUE_ID IS NOT NULL), 0) AS L
               FROM BCS_ITEM_ORDER_DET D WHERE D.ORDER_ID = TO_NUMBER(:p_id)",
            [':p_id' => $id]
        );
        $complete = (float)($left[0]['L'] ?? 1) <= 0.0001;
        if ($complete) {
            $b = [':p_id' => $id];
            eppTaskExec("UPDATE BCS_ITEM_ORDER SET STATUS = 'C' WHERE ID = TO_NUMBER(:p_id)", $b);
            eppTaskDecide($taskId, 'C', 'ISSUED', $empCode);
        }
        $msg = "Issue {$issueId} confirmed" . ($complete ? "; the order is fully issued and closed." : "; the rest of the order stays open.");
    } elseif ($action === 'close') {
        $remarks = eppAdiText($data['remarks'] ?? '');
        if ($remarks === '') {
            apiResponse(false, "Please enter why the order is closed.", null, 400, ['remarks' => "Please enter why the order is closed."]);
        }
        $b = [':p_id' => $id];
        eppTaskExec(
            "DELETE FROM BCS_ITEM_ISSUE_DET WHERE ISSUE_ID IS NULL
                AND ORDER_DET_ID IN (SELECT ID FROM BCS_ITEM_ORDER_DET WHERE ORDER_ID = TO_NUMBER(:p_id))",
            $b
        );
        $b = [':p_id' => $id];
        eppTaskExec("UPDATE BCS_ITEM_ORDER SET STATUS = 'C' WHERE ID = TO_NUMBER(:p_id)", $b);
        eppTaskDecide($taskId, 'C', $remarks, $empCode);
        $msg = "Allocation order {$id} closed.";
    } else {
        apiResponse(false, "Invalid action.", null, 400);
    }
    oci_commit($sql___func___con);

    if ($issueId !== '') {
        $extra = eppAloSendSfm($id, $issueId, $empCode);
        if ($extra !== '') {
            $msg .= ' ' . $extra;
        }
    }
    apiResponse(true, $msg, eppAloLoad($id) + ['task' => eppTaskLoad($taskId, $empCode), 'issueId' => $issueId, 'sfmWarning' => $extra]);
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("allocOrderIssue: " . $e->getMessage());
    apiResponse(false, "Unable to save. Please try again.", null, 500);
}
