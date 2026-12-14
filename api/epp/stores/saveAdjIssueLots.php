<?php
/*
 * Adjustment Issue: an item's lots / bins to issue (the old Issue Item Details popup).
 * Request:  POST { id, itemCode, lots: [{ lot, bin, quantity }] }   (quantity '' / 0: not issued)
 * Response: the adjustment, as getAdjIssue.php's { adj, lines }
 *
 * Replaces the item's lines (the old popup added them again). Each quantity can't be above the bin's stock on the
 * adjustment's date; the rate, manufacturing and expiry dates are the lot's (BCS_STOCK_BALANCE), the location
 * the site item's approved one. No lots: the item is taken out of the adjustment.
 */

require_once __DIR__ . "/adjIssueCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppAdiAccess($empCode, true);
    $site = eppAdiSite();
    $id = mb_strtoupper(trim((string)($data['id'] ?? '')));
    $a = eppAdiEditable($id, $site);
    $item = mb_strtoupper(trim((string)($data['itemCode'] ?? '')));
    if ($item === '') {
        apiResponse(false, "Please select the item.", null, 400, ['itemCode' => "Please select the item."]);
    }
    [$unit, $loc] = eppAdiSiteItem($a, $item);

    $stock = [];
    foreach (eppAdiItemLots((string)$a['DT_ISO'], $item, $site, $loc) as $r) {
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
        if (!isset($stock[$key])) {
            $errors[$key] = "Lot {$lot} (bin {$bin}) has no stock on the adjustment's date.";
        } elseif (($qty = eppAdiQty($raw)) === '') {
            $errors[$key] = "Please enter a quantity above 0 (up to 3 decimals).";
        } elseif ((float)$qty > (float)$stock[$key]['balance']) {
            $errors[$key] = "Lot {$lot} (bin {$bin}) has only {$stock[$key]['balance']} in stock.";
        } else {
            $picked[$key] = $stock[$key] + ['quantity' => $qty];
        }
    }
    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }

    eppAdiLock($id);
    $b = [':p_id' => $id, ':p_item' => $item];
    eppTaskExec("DELETE FROM BCS_ADJ_ISSU_RECP_DETAILS WHERE TRAN_ID = :p_id AND ITEM_CODE = :p_item", $b);
    $num = fn($x) => eppItemNumSql($x);
    foreach ($picked as $p) {
        $b = [
            ':p_id' => $id, ':p_item' => $item, ':p_unit' => $unit, ':p_lot' => $p['lot'], ':p_bin' => $p['bin'],
            ':p_qty' => $p['quantity'], ':p_rate' => $p['rate'], ':p_loc' => $loc === '' ? null : $loc,
            ':p_mfg' => $p['mfgDate'] === '' ? null : $p['mfgDate'], ':p_exp' => $p['expDate'] === '' ? null : $p['expDate'],
        ];
        eppTaskExec(
            "INSERT INTO BCS_ADJ_ISSU_RECP_DETAILS (TRAN_ID, ITEM_CODE, UNIT, LOT_NO, BIN_NO, QUANTITY, RATE, LOC_CODE, GROSS_RATE,
                                                    AMOUNT, MFG_DATE, EXP_DATE)
             VALUES (:p_id, :p_item, :p_unit, :p_lot, :p_bin, {$num(':p_qty')}, {$num(':p_rate')}, :p_loc, NULL,
                     {$num(':p_qty')} * {$num(':p_rate')}, TO_DATE(:p_mfg, 'YYYY-MM-DD'), TO_DATE(:p_exp, 'YYYY-MM-DD'))",
            $b
        );
    }
    oci_commit($sql___func___con);

    $msg = $picked ? "{$item}: " . count($picked) . " lot(s) saved." : "{$item} taken out of the adjustment.";
    apiResponse(true, $msg, eppAdiLoad($id));
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("saveAdjIssueLots: " . $e->getMessage());
    apiResponse(false, "Unable to save the item's lots. Please try again.", null, 500);
}
