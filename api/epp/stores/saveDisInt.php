<?php
/*
 * Dis-Integration: saves a new one, or a New one, with the lots used; optionally sends it for authorization.
 * Request:  POST { tranId?, tranDate, itemSer, itemCode, lots: [{ key, quantity }], rcpDate, rcpLot, rcpQty, send? }
 * Response: as getDisInt.php's { rec, lines }; field errors by those names, "lots" and lot_<key>
 *
 * The lots replace the saved ones; the item can't change once saved. The receipt (rcp...) may be left empty until it is
 * sent. send: allocates the lots and raises the "dis_int_rcp" task.
 */

require_once __DIR__ . "/disIntCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppDinAccess($empCode, true);
    $site = eppAdiSite();
    [$year, $fr, $to] = eppAdiYear();
    $id = mb_strtoupper(trim((string)($data['tranId'] ?? '')));
    $ser = trim((string)($data['itemSer'] ?? ''));
    $item = trim((string)($data['itemCode'] ?? ''));
    $date = eppAdiDate($data['tranDate'] ?? '');
    $rcpDate = eppAdiDate($data['rcpDate'] ?? '');
    $rcpLot = mb_strtoupper(eppAdiText($data['rcpLot'] ?? ''));
    $rcpRaw = trim((string)($data['rcpQty'] ?? ''));
    $rcpQty = eppAdiQty($rcpRaw);
    $send = !empty($data['send']);

    $old = $id !== '' ? eppDinEditable($id, $site) : null;
    if ($old) {
        $b = [':p_id' => $id];
        eppTaskExec("UPDATE BCS_DISINTEGRITY SET TRAN_ID = TRAN_ID WHERE TRAN_ID = :p_id", $b); // two users changing it at once
        $old = eppDinEditable($id, $site);
        $own = eppDinRawLines($id);
        if ($own) {
            $ser = trim((string)$own[0]['ITEM_SER']);
            $item = trim((string)$own[0]['ITEM_CODE']);
        }
    } elseif ($year === '') {
        apiResponse(false, "Please choose the EPP year first.", null, 400);
    }

    $today = date('Y-m-d');
    $errors = [];
    if ($date === '') {
        $errors['tranDate'] = "Please enter the date.";
    } elseif (($fr !== '' && $date < $fr) || ($to !== '' && $date > $to)) {
        $errors['tranDate'] = "The date must be in the chosen year.";
    } elseif ($date > $today) {
        $errors['tranDate'] = "The date can't be in the future.";
    }
    if ($ser === '') {
        $errors['itemSer'] = "Please select the item series.";
    }
    if ($item === '') {
        $errors['itemCode'] = "Please select the item.";
    }
    $wanted = [];
    foreach (is_array($data['lots'] ?? null) ? $data['lots'] : [] as $l) {
        if (is_array($l) && trim((string)($l['key'] ?? '')) !== '') {
            $wanted[trim((string)$l['key'])] = trim((string)($l['quantity'] ?? ''));
        }
    }
    if (!$wanted) {
        $errors['lots'] = "Please tick the lots to use.";
    }
    // The receipt: needed to send, else checked only where given.
    if ($rcpDate === '') {
        if ($send) {
            $errors['rcpDate'] = "Please enter the receipt date.";
        }
    } elseif ($date !== '' && $rcpDate < $date) {
        $errors['rcpDate'] = "The receipt date can't be before the date.";
    } elseif ($rcpDate > $today || ($to !== '' && $rcpDate > $to)) {
        $errors['rcpDate'] = "The receipt date can't be in the future or after the chosen year.";
    }
    if ($rcpLot === '') {
        if ($send) {
            $errors['rcpLot'] = "Please enter the new lot number.";
        }
    } elseif (mb_strlen($rcpLot) > EPP_DIN_LOT_MAX) {
        $errors['rcpLot'] = "The new lot number can be at most " . EPP_DIN_LOT_MAX . " characters.";
    } elseif (str_contains($rcpLot, ',')) {
        $errors['rcpLot'] = "The new lot number can't have a comma."; // the stock functions return lots as a comma list
    } elseif ($item !== '' && eppDinLotExists($site, $item, $rcpLot)) {
        $errors['rcpLot'] = "{$item} already has lot {$rcpLot}. Please give a new lot number.";
    } elseif ($item !== '' && ($other = eppDinLotTaken($site, $item, $rcpLot, $id)) !== '') {
        $errors['rcpLot'] = "Lot {$rcpLot} is already on dis-integration {$other}.";
    }
    if ($rcpRaw === '') {
        if ($send) {
            $errors['rcpQty'] = "Please enter the quantity received.";
        }
    } elseif ($rcpQty === '') {
        $errors['rcpQty'] = "Please enter a quantity above 0 (up to 3 decimals).";
    }
    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }

    [$unit, $loc] = eppAdiSiteItem(['SITE_CODE' => $site, 'ITEM_SER' => $ser], $item);
    if ($loc === '') {
        apiResponse(false, "{$item} has no approved location for this company (Site Item).", null, 400);
    }
    $have = eppDinLots($site, $item, $loc, $date);
    $lines = [];
    $used = 0.0;
    foreach ($wanted as $lot => $raw) {
        $lot = (string)$lot;
        $from = $have[$lot] ?? null;
        $qty = eppAdiQty($raw);
        if (!$from) {
            $errors["lot_{$lot}"] = "No stock of this lot on the date.";
        } elseif ($qty === '') {
            $errors["lot_{$lot}"] = "Please enter a quantity above 0 (up to 3 decimals).";
        } elseif ((float)$qty > (float)$from['balance']) {
            $errors["lot_{$lot}"] = "Only {$from['balance']} is in stock.";
        } else {
            $lines[] = ['lot' => $lot, 'quantity' => $qty, 'rate' => $from['rate']];
            $used = round($used + (float)$qty, 3);
        }
    }
    if ($errors) {
        apiResponse(false, "Please check the lots.", null, 400, $errors);
    }
    if ($rcpQty !== '' && (float)$rcpQty > $used) {
        $m = "The quantity received can't be above the quantity used (" . number_format($used, 3, '.', '') . ").";
        apiResponse(false, $m, null, 400, ['rcpQty' => $m]);
    }

    $q = fn($b) => eppItemNumSql($b);
    $b = [
        ':p_dt' => $date, ':p_rdt' => $rcpDate ?: null, ':p_rlot' => $rcpLot ?: null, ':p_rqty' => $rcpQty ?: null,
        ':p_rrate' => eppDinRate($lines, $rcpQty) ?: null, ':p_by' => mb_substr(mb_strtoupper($empCode), 0, 10),
    ];
    if ($old) {
        $b[':p_id'] = $id;
        eppTaskExec(
            "UPDATE BCS_DISINTEGRITY SET TRAN_DATE = TO_DATE(:p_dt, 'YYYY-MM-DD'), RCP_DATE = TO_DATE(:p_rdt, 'YYYY-MM-DD'), RCP_LOT_NO = :p_rlot,
                    RCP_QTY = {$q(':p_rqty')}, RCP_RATE = {$q(':p_rrate')}, CHG_ON = SYSDATE, CHG_BY = :p_by
              WHERE TRAN_ID = :p_id",
            $b
        );
        $db = [':p_id' => $id];
        eppTaskExec("DELETE FROM BCS_DISINTEGRITY_DETAILS WHERE TRAN_ID = :p_id", $db);
    } else {
        $n = multiRec("SELECT utility_proc.get_tranId(:p_site, :p_yr, :p_ser) AS NO FROM DUAL",
            [':p_site' => $site, ':p_yr' => $year, ':p_ser' => EPP_DIN_SERIES]);
        $id = trim((string)($n[0]['NO'] ?? ''));
        if ($id === '') {
            error_log("saveDisInt: utility_proc.get_tranId('{$site}', '{$year}', '" . EPP_DIN_SERIES . "') returned no number");
            oci_rollback($sql___func___con);
            apiResponse(false, "Unable to generate the number for {$site} (transaction series " . EPP_DIN_SERIES . "). "
                . "Please check its number series set-up.", null, 500);
        }
        $b += [':p_id' => $id, ':p_site' => $site];
        eppTaskExec(
            "INSERT INTO BCS_DISINTEGRITY (TRAN_ID, TRAN_DATE, SITE_CODE, RCP_DATE, RCP_LOT_NO, RCP_QTY, RCP_RATE, CHG_ON, CHG_BY, CONFIRMED, STATUS)
             VALUES (:p_id, TO_DATE(:p_dt, 'YYYY-MM-DD'), :p_site, TO_DATE(:p_rdt, 'YYYY-MM-DD'), :p_rlot, {$q(':p_rqty')}, {$q(':p_rrate')},
                     SYSDATE, :p_by, 'N', 'N')",
            $b
        );
    }
    foreach ($lines as $l) {
        $lb = [
            ':p_id' => $id, ':p_ser' => $ser, ':p_item' => $item, ':p_qty' => $l['quantity'], ':p_unit' => $unit ?: null,
            ':p_rate' => $l['rate'], ':p_lot' => $l['lot'], ':p_loc' => $loc,
        ];
        eppTaskExec(
            "INSERT INTO BCS_DISINTEGRITY_DETAILS (TRAN_ID, ITEM_SER, ITEM_CODE, QUANTITY, UNIT, RATE, LOT_NO, LOC_CODE)
             VALUES (:p_id, :p_ser, :p_item, {$q(':p_qty')}, :p_unit, {$q(':p_rate')}, :p_lot, :p_loc)",
            $lb
        );
    }
    $msg = "Dis-integration {$id} " . ($old ? "updated." : "saved.");

    if ($send) {
        eppDinStock('alloc', $id, $site, $date);
        $descr = trim((string)(eppDinRawLines($id)[0]['DESCR'] ?? ''));
        if (eppTaskRaise(EPP_DIN_TASK, $id, "{$item} - {$descr}", $empCode) === null) {
            oci_rollback($sql___func___con);
            apiResponse(false, "The \"" . EPP_DIN_TASK . "\" task isn't set up (BCS_TASK_MASTER). Please contact the administrator.", null, 400);
        }
        $sb = [':p_id' => $id];
        eppTaskExec("UPDATE BCS_DISINTEGRITY SET CONFIRMED = 'T', STATUS = 'T' WHERE TRAN_ID = :p_id", $sb);
        $msg = "Dis-integration {$id} sent for authorization.";
    }
    oci_commit($sql___func___con);

    apiResponse(true, $msg, eppDinLoad($id));
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("saveDisInt: " . $e->getMessage());
    apiResponse(false, "Unable to save the dis-integration. Please try again.", null, 500);
}
