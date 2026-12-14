<?php
/*
 * Destruction Stock: an item's lots / bins to destroy (the old Stock Destruction Details popup).
 * Request:  POST { id, itemCode, lots: [{ lot, bin, quantity, actQty, reason }] }   (quantity '' / 0: not destroyed)
 * Response: the destruction, as getDestruct.php's { adj, lines }
 *
 * Replaces the item's lines in this destruction only (the old popup deleted the item's lines from every destruction).
 * The quantity and actual quantity can't be above the bin's stock on the destruction's date; a bin with stock movements
 * after the date can't be picked (as the old popup). The rate, MRP, dates and balance are the lot's; the locations are
 * the site item's approved (from) and loss (to). No lots: the item is taken out of the destruction.
 */

require_once __DIR__ . "/destructCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppSdsAccess($empCode, true);
    $site = eppAdiSite();
    $id = mb_strtoupper(trim((string)($data['id'] ?? '')));
    $a = eppSdsEditable($id, $site);
    $item = mb_strtoupper(trim((string)($data['itemCode'] ?? '')));
    if ($item === '') {
        apiResponse(false, "Please select the item.", null, 400, ['itemCode' => "Please select the item."]);
    }
    [$unit, $from, $to] = eppSdsSiteItem($a, $item);
    if ($to === '') {
        apiResponse(false, "{$item} has no loss location in this company's site items. Please set it up first.", null, 400);
    }

    $stock = [];
    foreach (eppSdsItemLots((string)$a['DT_ISO'], $item, $site, $from) as $r) {
        $stock[$r['lot'] . '|' . $r['bin']] = $r;
    }

    $picked = [];
    $errors = [];
    foreach ((is_array($data['lots'] ?? null) ? $data['lots'] : []) as $r) {
        $lot = trim((string)($r['lot'] ?? ''));
        $bin = trim((string)($r['bin'] ?? '')) ?: 'NA';
        $raw = trim((string)($r['quantity'] ?? ''));
        if ($raw === '' || (float)$raw == 0.0) {
            continue;
        }
        $key = $lot . '|' . $bin;
        $s = $stock[$key] ?? null;
        $rawAct = trim((string)($r['actQty'] ?? ''));
        $act = $rawAct === '' || (float)$rawAct == 0.0 ? '' : eppAdiQty($rawAct);
        $reason = mb_strtoupper(eppAdiText($r['reason'] ?? ''));
        if (!$s) {
            $errors[$key] = "Lot {$lot} (bin {$bin}) has no stock on the destruction's date.";
        } elseif ($s['locked']) {
            $errors[$key] = "Lot {$lot} (bin {$bin}) has stock movements after the destruction's date.";
        } elseif (($qty = eppAdiQty($raw)) === '') {
            $errors[$key] = "Please enter a quantity above 0 (up to 3 decimals).";
        } elseif ((float)$qty > (float)$s['balance']) {
            $errors[$key] = "Lot {$lot} (bin {$bin}) has only {$s['balance']} in stock.";
        } elseif ($rawAct !== '' && (float)$rawAct != 0.0 && $act === '') {
            $errors[$key] = "Please enter an actual quantity of 0 or more (up to 3 decimals).";
        } elseif ($act !== '' && (float)$act > (float)$s['balance']) {
            $errors[$key] = "The actual quantity of lot {$lot} (bin {$bin}) can't be above its stock {$s['balance']}.";
        } elseif (mb_strlen($reason) > EPP_SDS_REASON_MAX) {
            $errors[$key] = "The reason can be at most " . EPP_SDS_REASON_MAX . " characters.";
        } else {
            $picked[$key] = $s + ['quantity' => $qty, 'actQty' => $act, 'reason' => $reason];
        }
    }
    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }

    eppSdsLock($id);
    $b = [':p_id' => $id, ':p_item' => $item];
    eppTaskExec("DELETE FROM BCS_STOCK_DESTRUCT_DETAILS WHERE TRAN_ID = :p_id AND ITEM_CODE = :p_item", $b);
    $num = fn($x) => eppItemNumSql($x);
    foreach ($picked as $p) {
        $b = [
            ':p_id' => $id, ':p_item' => $item, ':p_unit' => $unit, ':p_from' => $from === '' ? null : $from, ':p_to' => $to,
            ':p_lot' => $p['lot'], ':p_bin' => $p['bin'], ':p_qty' => $p['quantity'], ':p_act' => $p['actQty'] === '' ? null : $p['actQty'],
            ':p_rate' => $p['rate'], ':p_mrp' => $p['mrp'], ':p_reason' => $p['reason'] === '' ? null : $p['reason'],
            ':p_bal' => $p['balance'],
            ':p_mfg' => $p['mfgDate'] === '' ? null : $p['mfgDate'], ':p_exp' => $p['expDate'] === '' ? null : $p['expDate'],
        ];
        eppTaskExec(
            "INSERT INTO BCS_STOCK_DESTRUCT_DETAILS (TRAN_ID, ITEM_CODE, UNIT, LOC_CODE_FROM, LOC_CODE_TO, LOT_NO, BIN_NO, QUANTITY,
                                                     ACT_QTY, RATE, MRP_RATE, REASON, ASON_BAL, AMOUNT, MFG_DATE, EXP_DATE)
             VALUES (:p_id, :p_item, :p_unit, :p_from, :p_to, :p_lot, :p_bin, {$num(':p_qty')},
                     {$num(':p_act')}, {$num(':p_rate')}, {$num(':p_mrp')}, :p_reason, {$num(':p_bal')},
                     {$num(':p_qty')} * {$num(':p_rate')}, TO_DATE(:p_mfg, 'YYYY-MM-DD'), TO_DATE(:p_exp, 'YYYY-MM-DD'))",
            $b
        );
    }
    oci_commit($sql___func___con);

    $msg = $picked ? "{$item}: " . count($picked) . " lot(s) saved." : "{$item} taken out of the destruction.";
    apiResponse(true, $msg, eppSdsLoad($id));
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("saveDestructLots: " . $e->getMessage());
    apiResponse(false, "Unable to save the item's lots. Please try again.", null, 500);
}
