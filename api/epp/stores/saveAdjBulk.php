<?php
/*
 * Adjustment Issue - Receipt: saves a location's count.
 * Request:  POST { tranDate, itemSer, loc, lines: [{ itemCode, lot, bin, quantity }] }   (quantity: the counted stock;
 *           '' = not counted, no adjustment)
 * Response: the grid, as getAdjBulk.php's { issueNo, receiptNo, rows }
 *
 * For each counted lot / bin the difference from the balance on the date is worked out here: less -> a line of the New
 * bulk issue, more -> of the New bulk receipt (each made with its number, 'AI' / 'AR', when first needed). The
 * location's earlier lines in them are replaced; a bulk adjustment left without lines is deleted.
 */

require_once __DIR__ . "/adjBulkCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppAdbAccess($empCode);
    $site = eppAdiSite();
    [$year] = eppAdiYear();
    [$date, $ser, $loc] = eppAdbCriteria($data, $site);

    $stock = [];
    foreach (eppAdbStock($site, $date, $ser, $loc) as $r) {
        $stock[$r['itemCode'] . '|' . $r['lot'] . '|' . $r['bin']] = $r;
    }

    $adj = ['I' => [], 'R' => []];
    $errors = [];
    foreach ((is_array($data['lines'] ?? null) ? $data['lines'] : []) as $l) {
        $k = mb_strtoupper(trim((string)($l['itemCode'] ?? ''))) . '|' . trim((string)($l['lot'] ?? '')) . '|'
            . (trim((string)($l['bin'] ?? '')) ?: 'NA');
        $raw = trim((string)($l['quantity'] ?? ''));
        if ($raw === '') {
            continue;
        }
        if (!isset($stock[$k])) {
            $errors[$k] = "This lot has no stock at the location on the date any more. Please get the data again.";
            continue;
        }
        if (!preg_match('/^\d{1,11}(\.\d{1,3})?$/', $raw)) {
            $errors[$k] = "Please enter the counted quantity: 0 or more, up to 3 decimals.";
            continue;
        }
        $diff = round((float)$stock[$k]['balance'] - (float)$raw, 3);
        if ($diff > 0) {
            $adj['I'][$k] = $stock[$k] + ['adjQty' => eppPoNumText($diff)];
        } elseif ($diff < 0) {
            $adj['R'][$k] = $stock[$k] + ['adjQty' => eppPoNumText(-$diff)];
        }
    }
    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }

    $by = mb_substr(mb_strtoupper($empCode), 0, 10);
    $num = fn($x) => eppItemNumSql($x);
    $made = [];
    foreach (['I', 'R'] as $type) {
        $no = eppAdbOpen($site, $date, $ser, $type);
        if ($no !== '') {
            eppAdiLock($no);
            $b = [':p_id' => $no, ':p_loc' => $loc];
            eppTaskExec("DELETE FROM BCS_ADJ_ISSU_RECP_DETAILS WHERE TRAN_ID = :p_id AND NVL(LOC_CODE, '#') = :p_loc", $b);
        } elseif ($adj[$type]) {
            $series = EPP_ADJ_TYPES[$type]['series'];
            if ($year === '') {
                apiResponse(false, "Please choose the EPP year first.", null, 400);
            }
            $n = multiRec("SELECT utility_proc.get_tranId(:p_site, :p_yr, :p_ser) AS NO FROM DUAL",
                [':p_site' => $site, ':p_yr' => $year, ':p_ser' => $series]);
            $no = trim((string)($n[0]['NO'] ?? ''));
            if ($no === '') {
                oci_rollback($sql___func___con);
                error_log("saveAdjBulk: utility_proc.get_tranId('{$site}', '{$year}', '{$series}') returned no number");
                apiResponse(false, "Unable to generate the adjustment number for {$site} (transaction series {$series}). "
                    . "Please check its number series set-up.", null, 500);
            }
            $b = [':p_id' => $no, ':p_dt' => $date, ':p_type' => $type, ':p_site' => $site, ':p_ser' => $ser,
                  ':p_rem' => EPP_ADB_REMARKS[$type], ':p_by' => $by];
            eppTaskExec(
                "INSERT INTO BCS_ADJ_ISSUE_RECEIPT (TRAN_ID, TRAN_DATE, TRAN_TYPE, SITE_CODE, ITEM_SER, REAS_CODE, REMARKS, CONFIRMED,
                                                    CONF_DATE, CHG_ON, CHG_BY, TASK_ID)
                 VALUES (:p_id, TO_DATE(:p_dt, 'YYYY-MM-DD'), :p_type, :p_site, :p_ser, NULL, :p_rem, 'N', NULL, SYSDATE, :p_by, NULL)",
                $b
            );
        } else {
            continue;
        }
        foreach ($adj[$type] as $p) {
            $b = [
                ':p_id' => $no, ':p_item' => $p['itemCode'], ':p_unit' => $p['unit'], ':p_lot' => $p['lot'], ':p_bin' => $p['bin'],
                ':p_qty' => $p['adjQty'], ':p_rate' => $p['rate'], ':p_loc' => $loc, ':p_bal' => $p['balance'], ':p_mrp' => $p['mrp'],
                ':p_mfg' => $p['mfgDate'] === '' ? null : $p['mfgDate'], ':p_exp' => $p['expDate'] === '' ? null : $p['expDate'],
            ];
            eppTaskExec(
                "INSERT INTO BCS_ADJ_ISSU_RECP_DETAILS (TRAN_ID, ITEM_CODE, UNIT, LOT_NO, BIN_NO, QUANTITY, RATE, LOC_CODE, GROSS_RATE,
                                                        AMOUNT, MFG_DATE, EXP_DATE, ASON_BAL, MRP_RATE)
                 VALUES (:p_id, :p_item, :p_unit, :p_lot, :p_bin, {$num(':p_qty')}, {$num(':p_rate')}, :p_loc, {$num(':p_rate')},
                         {$num(':p_qty')} * {$num(':p_rate')}, TO_DATE(:p_mfg, 'YYYY-MM-DD'), TO_DATE(:p_exp, 'YYYY-MM-DD'),
                         {$num(':p_bal')}, {$num(':p_mrp')})",
                $b
            );
        }
        // A bulk adjustment with no lines left (at any location) goes.
        if (!eppAdiRawLines($no)) {
            $b = [':p_id' => $no];
            eppTaskExec("DELETE FROM BCS_ADJ_ISSUE_RECEIPT WHERE TRAN_ID = :p_id AND NVL(TRIM(CONFIRMED), 'N') = 'N'", $b);
        } else {
            $made[] = ($type === 'I' ? 'Issue ' : 'Receipt ') . $no;
        }
    }
    oci_commit($sql___func___con);

    $msg = $made ? "Saved: " . implode(', ', $made) . "." : "Saved. No differences to adjust.";
    apiResponse(true, $msg, eppAdbGrid($site, $date, $ser, $loc));
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("saveAdjBulk: " . $e->getMessage());
    apiResponse(false, "Unable to save the adjustment. Please try again.", null, 500);
}
