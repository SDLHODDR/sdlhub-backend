<?php
/*
 * Stock Transfer - Site: an item's lots / bins to transfer (the old Transfer Details popup).
 * Request:  POST { id, itemCode, lots: [{ lot, bin, quantity, binTo }] }   (quantity '' / 0: not transferred)
 * Response: the transfer, as getStockTrf.php's { adj, lines }
 *
 * Replaces the item's lines. Each quantity can't be above the bin's stock on the transfer's date; the bin to must be a
 * stock bin (NA: none); the rate is the lot's, the location the item's approved one at the site from. The header's
 * amount is the lines' total. No lots: the item is taken out of the transfer.
 */

require_once __DIR__ . "/stockTrfCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppStfAccess($empCode, true);
    $site = eppAdiSite();
    $id = mb_strtoupper(trim((string)($data['id'] ?? '')));
    $a = eppStfEditable($id, $site);
    $item = mb_strtoupper(trim((string)($data['itemCode'] ?? '')));
    if ($item === '') {
        apiResponse(false, "Please select the item.", null, 400, ['itemCode' => "Please select the item."]);
    }
    [$unit, $loc] = eppStfSiteItem($site, trim((string)$a['SITE_CODE_TO']), $item);

    $stock = [];
    foreach (eppAdiItemLots((string)$a['DT_ISO'], $item, $site, $loc) as $r) {
        $stock[$r['lot'] . '|' . $r['bin']] = $r;
    }
    $bins = array_column(eppAdrBins(), 'value');

    $picked = [];
    $errors = [];
    foreach ((is_array($data['lots'] ?? null) ? $data['lots'] : []) as $r) {
        $lot = trim((string)($r['lot'] ?? ''));
        $bin = trim((string)($r['bin'] ?? '')) ?: 'NA';
        $binTo = trim((string)($r['binTo'] ?? '')) ?: 'NA';
        $raw = trim((string)($r['quantity'] ?? ''));
        if ($raw === '' || (float)$raw == 0.0) {
            continue;
        }
        $key = $lot . '|' . $bin;
        if (!isset($stock[$key])) {
            $errors[$key] = "Lot {$lot} (bin {$bin}) has no stock on the transfer's date.";
        } elseif (($qty = eppAdiQty($raw)) === '') {
            $errors[$key] = "Please enter a quantity above 0 (up to 3 decimals).";
        } elseif ((float)$qty > (float)$stock[$key]['balance']) {
            $errors[$key] = "Lot {$lot} (bin {$bin}) has only {$stock[$key]['balance']} in stock.";
        } elseif (!in_array($binTo, $bins, true)) {
            $errors[$key] = "Please select a bin to from the list.";
        } else {
            $picked[$key] = $stock[$key] + ['quantity' => $qty, 'binTo' => $binTo];
        }
    }
    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }

    eppStfLock($id);
    $b = [':p_id' => $id, ':p_item' => $item];
    eppTaskExec("DELETE FROM BCS_STOCK_TRANSFER_DET WHERE TRAN_ID = :p_id AND ITEM_CODE = :p_item", $b);
    $num = fn($x) => eppItemNumSql($x);
    foreach ($picked as $p) {
        $b = [
            ':p_id' => $id, ':p_item' => $item, ':p_unit' => $unit, ':p_lot' => $p['lot'], ':p_bin' => $p['bin'],
            ':p_qty' => $p['quantity'], ':p_rate' => $p['rate'], ':p_loc' => $loc === '' ? null : $loc, ':p_binto' => $p['binTo'],
        ];
        eppTaskExec(
            "INSERT INTO BCS_STOCK_TRANSFER_DET (TRAN_ID, ITEM_CODE, UNIT, LOT_NO, BIN_NO, QUANTITY, RATE, LOC_CODE, NET_AMT, BIN_NO_TO)
             VALUES (:p_id, :p_item, :p_unit, :p_lot, :p_bin, {$num(':p_qty')}, {$num(':p_rate')}, :p_loc,
                     ROUND({$num(':p_qty')} * {$num(':p_rate')}, 2), :p_binto)",
            $b
        );
    }
    eppStfTotal($id);
    oci_commit($sql___func___con);

    $msg = $picked ? "{$item}: " . count($picked) . " lot(s) saved." : "{$item} taken out of the transfer.";
    apiResponse(true, $msg, eppStfLoad($id));
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("saveStockTrfLots: " . $e->getMessage());
    apiResponse(false, "Unable to save the item's lots. Please try again.", null, 500);
}
