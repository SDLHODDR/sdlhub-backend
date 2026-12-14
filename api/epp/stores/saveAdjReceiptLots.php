<?php
/*
 * Adjustment Receipt: an item's lots to receive (the old Receipt Item Details popup).
 * Request:  POST { id, itemCode, lots: [{ lot, bin, quantity }], newLots: [{ lot, bin, rate, mfgDate, expDate, quantity }] }
 *   lots:    the item's existing lots / bins (quantity '' / 0: not received); rate and dates are the lot's latest
 *   newLots: new lots (lot, bin and quantity required; rate above 0; expiry not before manufacturing)
 * Response: the adjustment, as getAdjIssue.php's { adj, lines }
 *
 * Replaces the item's lines (as the old popup). The location is the site item's approved one; no lots: the item is
 * taken out of the receipt.
 */

require_once __DIR__ . "/adjIssueCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

const EPP_ADR_LOT_MAX = 20;

try {
    eppAdiAccess($empCode, true, 'R');
    $site = eppAdiSite();
    $id = mb_strtoupper(trim((string)($data['id'] ?? '')));
    $a = eppAdiEditable($id, $site, 'R');
    $item = mb_strtoupper(trim((string)($data['itemCode'] ?? '')));
    if ($item === '') {
        apiResponse(false, "Please select the item.", null, 400, ['itemCode' => "Please select the item."]);
    }
    [$unit, $loc] = eppAdiSiteItem($a, $item);

    $existing = [];
    foreach (eppAdrItemLots((string)$a['DT_ISO'], $item, $site, $loc) as $r) {
        $existing[$r['lot'] . '|' . $r['bin']] = $r;
    }
    $bins = array_column(eppAdrBins(), 'value');

    $picked = [];
    $errors = [];
    foreach ((is_array($data['lots'] ?? null) ? $data['lots'] : []) as $r) {
        $key = trim((string)($r['lot'] ?? '')) . '|' . (trim((string)($r['bin'] ?? '')) ?: 'NA');
        $raw = trim((string)($r['quantity'] ?? ''));
        if ($raw === '' || (float)$raw == 0.0) {
            continue;
        }
        if (!isset($existing[$key])) {
            $errors[$key] = "This lot isn't one of the item's lots.";
        } elseif (($qty = eppAdiQty($raw)) === '') {
            $errors[$key] = "Please enter a quantity above 0 (up to 3 decimals).";
        } else {
            $picked[$key] = $existing[$key] + ['quantity' => $qty, 'sundry' => null];
        }
    }
    foreach ((is_array($data['newLots'] ?? null) ? $data['newLots'] : []) as $i => $r) {
        $lot = mb_strtoupper(eppAdiText($r['lot'] ?? ''));
        $bin = trim((string)($r['bin'] ?? ''));
        $rawQty = trim((string)($r['quantity'] ?? ''));
        $rawRate = trim((string)($r['rate'] ?? ''));
        $mfg = eppAdiDate($r['mfgDate'] ?? '');
        $exp = eppAdiDate($r['expDate'] ?? '');
        if ($lot === '' && $bin === '' && $rawQty === '' && $rawRate === '') {
            continue; // an empty row
        }
        $k = "new{$i}";
        $key = $lot . '|' . ($bin ?: 'NA');
        if ($lot === '') {
            $errors[$k] = "Please enter the lot number.";
        } elseif (mb_strlen($lot) > EPP_ADR_LOT_MAX) {
            $errors[$k] = "The lot number can be at most " . EPP_ADR_LOT_MAX . " characters.";
        } elseif ($bin === '' || !in_array($bin, $bins, true)) {
            $errors[$k] = "Please select the bin.";
        } elseif (isset($existing[$key])) {
            $errors[$k] = "Lot {$lot} (bin {$bin}) is already one of the item's lots: enter its quantity there.";
        } elseif (isset($picked[$key])) {
            $errors[$k] = "Lot {$lot} (bin {$bin}) is entered twice.";
        } elseif (($qty = eppAdiQty($rawQty)) === '') {
            $errors[$k] = "Please enter a quantity above 0 (up to 3 decimals).";
        } elseif (!preg_match('/^\d{1,12}(\.\d{1,4})?$/', $rawRate) || (float)$rawRate <= 0) {
            $errors[$k] = "Please enter a rate above 0 (up to 4 decimals).";
        } elseif ($mfg !== '' && $exp !== '' && $exp < $mfg) {
            $errors[$k] = "The expiry date can't be before the manufacturing date.";
        } else {
            $picked[$key] = [
                'lot' => $lot, 'bin' => $bin, 'quantity' => $qty, 'rate' => $rawRate, 'mfgDate' => $mfg, 'expDate' => $exp,
                'sundry' => 'N',
            ];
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
            ':p_sundry' => $p['sundry'],
        ];
        eppTaskExec(
            "INSERT INTO BCS_ADJ_ISSU_RECP_DETAILS (TRAN_ID, ITEM_CODE, UNIT, LOT_NO, BIN_NO, QUANTITY, RATE, LOC_CODE, GROSS_RATE,
                                                    AMOUNT, MFG_DATE, EXP_DATE, SUNDRY_TYPE)
             VALUES (:p_id, :p_item, :p_unit, :p_lot, :p_bin, {$num(':p_qty')}, {$num(':p_rate')}, :p_loc, {$num(':p_rate')},
                     {$num(':p_qty')} * {$num(':p_rate')}, TO_DATE(:p_mfg, 'YYYY-MM-DD'), TO_DATE(:p_exp, 'YYYY-MM-DD'), :p_sundry)",
            $b
        );
    }
    oci_commit($sql___func___con);

    $msg = $picked ? "{$item}: " . count($picked) . " lot(s) saved." : "{$item} taken out of the receipt.";
    apiResponse(true, $msg, eppAdiLoad($id, 'R'));
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("saveAdjReceiptLots: " . $e->getMessage());
    apiResponse(false, "Unable to save the item's lots. Please try again.", null, 500);
}
