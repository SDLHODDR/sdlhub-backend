<?php
/*
 * Purchase Receipt: save the lots (replaces all of the receipt's lots, as the old page).
 * Request:  POST { tranId, lots: [{ lineId, quantity, batchNo, mfgDate, expDate, noArt, freight, remarks }] }
 *   rows with no quantity are skipped
 * Response: as getPoReceipt.php's { receipt, items, docs }
 *
 * Per lot: batch no. and no. of articles needed; shelf-life items need the mfg and expiry dates (a lot without
 * them takes the dates of the same lot despatched, as the old page); expiry not before mfg; each order line's total
 * can't go over what is left to receive + tolerance. Tax: utility_proc.get_tax('P-RCP') with the order line's rate
 * and tax environment.
 */

require_once __DIR__ . "/prcCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppPrcAccess($empCode, true);
    $site = eppPoSite();
    $tranId = mb_strtoupper(trim((string)($data['tranId'] ?? '')));
    $r = eppPrcEditable($tranId, $site);
    $rows = is_array($data['lots'] ?? null) ? $data['lots'] : [];
    if (count($rows) > 1000) {
        apiResponse(false, "Too many lots in one receipt.", null, 400);
    }

    $items = array_column(eppPrcItems($r, $site), null, 'lineId');
    $pods = array_column(multiRec(
        "SELECT TO_CHAR(ID) AS ID, TO_CHAR(RATE) AS RATE, TAX_CHAP, TAX_CLASS, TAX_ENV, UNIT
           FROM BCS_PO_DETAILS WHERE PURC_ORDER = :p_po",
        [':p_po' => trim((string)$r['PURC_ORDER'])]
    ) ?: [], null, 'ID');
    $batchMax = eppPoSize('BCS_PO_RECEIPT_DETAILS', 'BATCH_NO', 15);
    $remMax = eppPoSize('BCS_PO_RECEIPT_DETAILS', 'REMARKS', 120);

    $errors = [];   // "row index.field" => message
    $lots = [];
    $totals = [];
    foreach (array_values($rows) as $i => $row) {
        $row = is_array($row) ? $row : [];
        $lineId = trim((string)($row['lineId'] ?? ''));
        $qtyIn = trim((string)($row['quantity'] ?? ''));
        if ($qtyIn === '') {
            continue;
        }
        $item = $items[$lineId] ?? null;
        if (!$item || !isset($pods[$lineId])) {
            apiResponse(false, "A lot is for a line that isn't on purchase order {$r['PURC_ORDER']}. Please reload.", null, 409);
        }
        $code = $item['itemCode'];
        $qty = eppPoNum($qtyIn, 3, true);
        $batch = mb_strtoupper(eppPoText($row['batchNo'] ?? ''));
        $mfg = eppPoDate($row['mfgDate'] ?? '');
        $exp = eppPoDate($row['expDate'] ?? '');
        $art = trim((string)($row['noArt'] ?? ''));
        $frt = trim((string)($row['freight'] ?? ''));
        $rem = eppPoText($row['remarks'] ?? '');
        $e = [];
        if ($qty === '') {
            $e['quantity'] = "Please enter a quantity above 0 (up to 3 decimals).";
        }
        if ($batch === '') {
            $e['batchNo'] = "Please enter the batch no.";
        } elseif (mb_strlen($batch) > $batchMax) {
            $e['batchNo'] = "Batch no. can be at most {$batchMax} characters.";
        }
        if ($art === '') {
            $e['noArt'] = "Please enter the no. of articles.";
        } elseif (!preg_match('/^\d{1,9}$/', $art)) {
            $e['noArt'] = "No. of articles must be a whole number.";
        }
        if ($frt !== '' && eppPoNum($frt, 2) === '') {
            $e['freight'] = "Please enter a valid freight (up to 2 decimals).";
        }
        if (mb_strlen($rem) > $remMax) {
            $e['remarks'] = "Manufacturer name can be at most {$remMax} characters.";
        }
        foreach (['mfgDate' => $mfg, 'expDate' => $exp] as $k => $val) {
            if (trim((string)($row[$k] ?? '')) !== '' && $val === '') {
                $e[$k] = "Please enter a valid date.";
            }
        }
        if (!isset($e['mfgDate']) && !isset($e['expDate']) && $mfg === '' && $exp === '' && $batch !== '') {
            // As the old page: the dates of the same lot despatched.
            $sb = multiRec(
                "SELECT TO_CHAR(MFG_DATE, 'YYYY-MM-DD') AS MFG, TO_CHAR(EXP_DATE, 'YYYY-MM-DD') AS EXP
                   FROM BCS_DESPATCH_DETAILS WHERE ITEM_CODE = :p_item AND LOT_NO = :p_lot AND ROWNUM = 1",
                [':p_item' => $code, ':p_lot' => $batch]
            )[0] ?? null;
            if ($sb) {
                $mfg = (string)$sb['MFG'];
                $exp = (string)$sb['EXP'];
            }
        }
        if ($item['shelfLife']) {
            if ($mfg === '' && !isset($e['mfgDate'])) {
                $e['mfgDate'] = "Please enter the mfg date ({$code} tracks shelf life).";
            }
            if ($exp === '' && !isset($e['expDate'])) {
                $e['expDate'] = "Please enter the expiry date ({$code} tracks shelf life).";
            }
        }
        if ($mfg !== '' && $exp !== '' && $exp < $mfg) {
            $e['expDate'] = "The expiry date can't be before the mfg date.";
        }
        foreach ($e as $k => $m) {
            $errors["{$i}.{$k}"] = $m;
        }
        if ($qty !== '') {
            $totals[$lineId] = ($totals[$lineId] ?? 0) + (float)$qty;
        }
        $pod = $pods[$lineId];
        $lots[] = [
            'idx' => $i, 'lineId' => $lineId, 'item' => $code, 'qty' => $qty, 'rate' => eppPoNumText($pod['RATE']), 'clgRate' => '',
            'unit' => trim((string)$pod['UNIT']), 'chap' => trim((string)$pod['TAX_CHAP']), 'class' => trim((string)$pod['TAX_CLASS']),
            'env' => trim((string)$pod['TAX_ENV']), 'batch' => $batch, 'lot' => '', 'mfg' => $mfg, 'exp' => $exp,
            'noArt' => $art, 'freight' => $frt === '' ? '0' : eppPoNum($frt, 2), 'remarks' => $rem,
        ];
    }
    foreach ($totals as $lineId => $sum) {
        $it = $items[$lineId];
        $max = (float)$it['maxQty'];
        if (round($sum, 3) > round($max, 3) + 0.0005) {
            $tol = (float)$it['tolQty'];
            $errors["line.{$lineId}"] = "{$it['itemCode']}: at most " . max(0, round($max, 3)) . " can be received"
                . ($tol > 0 ? " (" . round($max - $tol, 3) . " + {$tol} tolerance at {$it['tolPerc']}%)" : "") . "; the lots add up to " . round($sum, 3) . ".";
        }
    }
    if (!$lots && !$errors) {
        apiResponse(false, "Please enter the quantity received for at least one item.", null, 400);
    }
    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }

    eppPrcLock($tranId);
    eppPrcClearLots($tranId);
    foreach ($lots as $lot) {
        if (!eppPrcInsertLot($r, $lot, false, $empCode)) {
            oci_rollback($sql___func___con);
            apiResponse(false, "Unable to work out the tax for {$lot['item']}. Nothing was saved.", null, 400);
        }
    }
    eppPrcUpdateTotals($tranId);
    oci_commit($sql___func___con);

    apiResponse(true, "Receipt details saved.", eppPrcLoad($tranId, $site));
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("savePoReceiptLines: " . $e->getMessage());
    apiResponse(false, "Unable to save the receipt details. Please try again.", null, 500);
}
