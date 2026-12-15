<?php
/*
 * Stock Balance: Confirm, adds the quantity to the lot's stock at once (see stockBalCommon.php).
 * Request:  POST { itemSer, itemCode, date, loc, lot, bin, quantity, allocQty?, rate, mfgDate?, expDate?, acct, cctr?, siteMfg? }
 * Response: { lots } the item's lots at the location now, as getStockBal.php?part=lots; field errors by those names
 */

require_once __DIR__ . "/stockBalCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppSblAccess($empCode);
    $site = eppAdiSite();
    [, $fr, $to] = eppAdiYear();
    $val = fn(string $k) => trim((string)($data[$k] ?? ''));
    $itemSer = $val('itemSer');
    $item = $val('itemCode');
    $loc = $val('loc');
    $lot = $val('lot');
    $bin = $val('bin');
    $acct = $val('acct');
    $cctr = $val('cctr');
    $siteMfg = $val('siteMfg');
    $date = eppAdiDate($val('date'));
    $mfg = eppAdiDate($val('mfgDate'));
    $exp = eppAdiDate($val('expDate'));
    $qty = eppAdiQty($val('quantity'));
    $allocRaw = $val('allocQty');
    $hasAlloc = $allocRaw !== '' && !(is_numeric($allocRaw) && (float)$allocRaw == 0.0);
    $alloc = $hasAlloc ? eppAdiQty($allocRaw) : '';
    $rate = $val('rate');
    $have = $item !== '' && $loc !== '' && $date !== '' ? eppSblLots($site, $item, $loc, $date) : [];
    $in = fn(string $v, array $opts) => in_array($v, array_column($opts, 'value'), true);

    $errors = [];
    if ($itemSer === '' || !$in($itemSer, eppAdiItemSeries($site))) {
        $errors['itemSer'] = "Please select the item series.";
    }
    if ($item === '' || (empty($errors['itemSer']) && !$in($item, eppSblItems($site, $itemSer)))) {
        $errors['itemCode'] = "Please select an active item of this series.";
    }
    if ($date === '') {
        $errors['date'] = "Please enter the date.";
    } elseif (($fr !== '' && $date < $fr) || ($to !== '' && $date > $to)) {
        $errors['date'] = "The date must be in the chosen year.";
    } elseif ($date > date('Y-m-d')) {
        $errors['date'] = "The date can't be in the future.";
    }
    if ($loc === '' || !$in($loc, eppSblLocations())) {
        $errors['loc'] = "Please select the location.";
    }
    // A bin of the list, or one the item already has stock in.
    if ($bin === '' || (!$in($bin, eppAdrBins()) && !in_array($bin, array_column($have, 'bin'), true))) {
        $errors['bin'] = "Please select the bin.";
    }
    if ($qty === '') {
        $errors['quantity'] = "Please enter a quantity above 0 (up to 3 decimals).";
    }
    if ($hasAlloc && $alloc === '') {
        $errors['allocQty'] = "Please enter a quantity with up to 3 decimals.";
    }
    if (!preg_match('/^\d{1,12}(\.\d{1,4})?$/', $rate)) {
        $errors['rate'] = "Please enter the rate (up to 4 decimals).";
    }
    if ($val('mfgDate') !== '' && $mfg === '') {
        $errors['mfgDate'] = "Please enter a valid date.";
    }
    if ($val('expDate') !== '' && $exp === '') {
        $errors['expDate'] = "Please enter a valid date.";
    } elseif ($mfg !== '' && $exp !== '' && $exp <= $mfg) {
        $errors['expDate'] = "The expiry date must be after the manufacturing date.";
    }
    if ($acct === '' || !$in($acct, eppSblAccounts())) {
        $errors['acct'] = "Please select the account.";
    } elseif ($cctr !== '' && !$in($cctr, eppItemCctrs($acct))) {
        $errors['cctr'] = "Please select a cost center of this account.";
    }
    if ($siteMfg !== '' && !$in($siteMfg, eppSblSites())) {
        $errors['siteMfg'] = "Please select the site.";
    }
    if ($lot === '') {
        $errors['lot'] = "Please enter the lot number.";
    } elseif (!$errors) {
        // An existing lot as it is written; a new one in capitals.
        if (!in_array($lot, array_column($have, 'lot'), true)) {
            $lot = mb_strtoupper($lot);
            if (mb_strlen($lot) > EPP_SBL_LOT_MAX) {
                $errors['lot'] = "The lot number can be at most " . EPP_SBL_LOT_MAX . " characters.";
            } elseif (str_contains($lot, ',')) {
                $errors['lot'] = "The lot number can't have a comma."; // the stock functions return lots as a comma list
            }
        }
    }
    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }

    $q = eppItemNumSql(':p_qty');
    $binds = [':p_date' => $date, ':p_item' => $item, ':p_site' => $site, ':p_lot' => $lot, ':p_bin' => $bin, ':p_loc' => $loc];
    $res = eppPurPlsql(
        "BEGIN :o_k := TO_CHAR(store_bin_proc.upd_stock_bal_recp(TO_DATE(:p_date, 'YYYY-MM-DD'), :p_item, :p_site, :p_lot, :p_bin,
             {$q}, :p_loc, '" . EPP_SBL_REF . "', '" . EPP_SBL_ID . "', " . eppItemNumSql(':p_rate') . ",
             TO_DATE(:p_mfg, 'YYYY-MM-DD'), TO_DATE(:p_exp, 'YYYY-MM-DD'))); END;",
        $binds + [':p_qty' => $qty, ':p_rate' => $rate, ':p_mfg' => $mfg ?: null, ':p_exp' => $exp ?: null],
        [':o_k']
    );
    if (in_array(trim((string)$res[':o_k']), ['-1', '-8', '-9'], true)) {
        eppAdiFail("Unable to add the stock.");
    }

    // The stock functions don't take these: kept on the day's row of the lot.
    $b = $binds + [':p_acct' => $acct, ':p_cctr' => $cctr ?: null, ':p_mfgsite' => $siteMfg ?: null];
    $rows = eppTaskExec(
        "UPDATE BCS_STOCK_BALANCE SET ACCT_CODE = :p_acct, CCTR_CODE = :p_cctr, SITE_CODE_MFG = :p_mfgsite
          WHERE ASON_DATE >= TO_DATE(:p_date, 'YYYY-MM-DD') AND ASON_DATE < TO_DATE(:p_date, 'YYYY-MM-DD') + 1
            AND ITEM_CODE = :p_item AND SITE_CODE = :p_site AND LOT_NO = :p_lot AND BIN_NO = :p_bin AND LOC_CODE = :p_loc",
        $b
    );
    if ($rows < 1) {
        error_log("saveStockBal: upd_stock_bal_recp returned '{$res[':o_k']}' but there is no row for {$site} {$item} {$lot} {$bin} {$loc} {$date}");
        eppAdiFail("Unable to add the stock (no stock row was made).");
    }

    if ($hasAlloc) {
        $res = eppPurPlsql(
            "BEGIN :o_k := TO_CHAR(store_bin_proc.alloct_stock_bal(TO_DATE(:p_date, 'YYYY-MM-DD'), :p_item, :p_site, :p_lot, :p_bin,
                 {$q}, :p_loc, '" . EPP_SBL_ID . "', '" . EPP_SBL_REF . "')); END;",
            $binds + [':p_qty' => $alloc],
            [':o_k']
        );
        $k = trim((string)$res[':o_k']);
        if ($k === '-8' || $k === '-9') {
            eppAdiFail("The allocate quantity is more than the lot's free stock.");
        }
        if ($k === '-1') {
            eppAdiFail("Unable to allocate the stock.");
        }
    }
    oci_commit($sql___func___con);
    error_log("saveStockBal: {$empCode} added {$qty} (allocated " . ($alloc ?: '0') . ") to {$site} {$item} lot {$lot} bin {$bin} loc {$loc} on {$date}");

    apiResponse(true, "{$qty} added to lot {$lot} (bin {$bin}).", ['lots' => eppSblLots($site, $item, $loc, $date)]);
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("saveStockBal: " . $e->getMessage());
    apiResponse(false, "Unable to add the stock. Please try again.", null, 500);
}
