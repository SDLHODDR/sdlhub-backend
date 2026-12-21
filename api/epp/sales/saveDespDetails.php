<?php
/*
 * SO Despatch: saves the Dispatch Details tab of a New despatch.
 * Request:  POST { id, lines: [{ sodetId, noArt, lots: [{ lotNo, binNo, qty }] }] }
 * Response: the despatch, as getDespatch.php's { desp, summary, declarations }, plus { lines } (the tab again)
 *
 * As the old page, the despatch's lots are all replaced: each one first goes to BCS_DESPATCH_LOG and is de-allocated,
 * then the lots with a quantity are written with the lot's rate (price list; ZO 0), the clearing rate, the scheme
 * discount and the tax (utility_proc.get_tax_inv_ins), and allocated (store_bin_proc.alloct_stock_bal, 'S-DSP').
 * Checked here, not only on the page: the lot / bin is one the tab offers, its balance covers the quantity, and an
 * item's lots don't go past what is left to despatch on the order.
 */

require_once __DIR__ . "/despCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppSdpAccess($empCode, true);
    $site = eppPoSite();
    $id = mb_strtoupper(trim((string)($data['id'] ?? '')));
    if (eppSdpEInvPending($site)) {
        apiResponse(false, "E-invoices of {$site} older than 5 days are still pending. Please complete them before saving a despatch.", null, 409);
    }
    $d = eppSdpEditable($id, $site);
    eppSdpLock($id);
    $by = eppSoBy($empCode);
    $num = fn($b) => eppItemNumSql($b);
    $date = (string)$d['DESP_ISO'];
    [$fe] = eppSoFin($site);
    // The lot's latest stock balance row up to the despatch date (rate, mfg and expiry dates).
    $bal = fn($c) => "(SELECT MAX(B.{$c}) KEEP (DENSE_RANK LAST ORDER BY B.ASON_DATE) FROM BCS_STOCK_BALANCE B
                        WHERE B.LOT_NO = :p_lot AND B.ITEM_CODE = :p_item AND B.SITE_CODE = :p_site AND B.ASON_DATE <= TO_DATE(:p_date, 'YYYY-MM-DD'))";

    // What the tab offers now (this despatch's own lots counted back in).
    $offer = [];
    foreach (eppSdpDetails($d, true, false) as $l) {
        $offer[$l['sodetId']] = $l;
    }
    $want = [];
    $errors = [];
    foreach ((array)($data['lines'] ?? []) as $in) {
        $sodet = trim((string)($in['sodetId'] ?? ''));
        $line = $offer[$sodet] ?? null;
        if (!$line) {
            $errors[] = "An item is no longer on the sale order (or was despatched in full). Please reload the tab.";
            continue;
        }
        $lots = [];
        $sum = 0.0;
        foreach ((array)($in['lots'] ?? []) as $x) {
            $q = is_numeric($x['qty'] ?? null) ? round((float)$x['qty'], 3) : 0.0;
            if ($q <= 0) {
                continue;
            }
            $key = trim((string)($x['lotNo'] ?? '')) . '|' . trim((string)($x['binNo'] ?? ''));
            $lot = null;
            foreach ($line['lots'] as $o) {
                if ($o['key'] === $key) {
                    $lot = $o;
                }
            }
            if (!$lot) {
                $errors[] = "{$line['itemCode']}: lot / bin {$key} has no stock now. Please reload the tab.";
                continue;
            }
            if ($q > (float)$lot['balance'] + 0.0005) {
                $errors[] = "{$line['itemCode']}: lot {$lot['lotNo']} bin {$lot['binNo']} has only {$lot['balance']} in stock.";
                continue;
            }
            $sum += $q;
            $lots[] = ['lot' => $lot, 'qty' => $q];
        }
        if ($sum > (float)$line['max'] + 0.0005) {
            $errors[] = "{$line['itemCode']}: at most {$line['max']} can be despatched ({$sum} entered).";
        }
        $noArt = trim((string)($in['noArt'] ?? ''));
        if ($noArt !== '' && !ctype_digit($noArt)) {
            $errors[] = "{$line['itemCode']}: the no. of articles must be a whole number.";
        }
        if ($lots) {
            $want[] = ['line' => $line, 'lots' => $lots, 'noArt' => $noArt];
        }
    }
    if ($errors) {
        oci_rollback($sql___func___con);
        apiResponse(false, implode("\n", array_unique($errors)), null, 400);
    }

    // Out with the old lots: logged, de-allocated, deleted with their tax.
    foreach (multiRec(
        "SELECT TO_CHAR(SODET_ID) AS SODET, ITEM_CODE, LOT_NO, BIN_NO, LOC_CODE, " . eppSdpNumSql('QUANTITY') . " AS QTY
           FROM BCS_DESPATCH_DETAILS WHERE DESP_ID = :p_id",
        [':p_id' => $id]
    ) ?: [] as $r) {
        $lb = [
            ':p_id' => $id, ':p_sodet' => (string)$r['SODET'], ':p_item' => eppSoT($r['ITEM_CODE']), ':p_lot' => eppSoT($r['LOT_NO']) ?: null,
            ':p_bin' => eppSoT($r['BIN_NO']) ?: null, ':p_loc' => eppSoT($r['LOC_CODE']) ?: null,
            ':p_qty' => eppPoNumText($r['QTY']) ?: '0', ':p_by' => $by,
        ];
        eppTaskExec(
            "INSERT INTO BCS_DESPATCH_LOG (DESP_ID, SODET_ID, ITEM_CODE, LOT_NO, BIN_NO, LOC_CODE, QUANTITY, CHG_ON, CHG_BY)
             VALUES (:p_id, TO_NUMBER(:p_sodet), :p_item, :p_lot, :p_bin, :p_loc, {$num(':p_qty')}, SYSDATE, :p_by)",
            $lb
        );
        if (eppSoT($r['LOT_NO']) !== '') {
            eppSdpStock('dealloc', $date, eppSoT($r['ITEM_CODE']), $site, eppSoT($r['LOT_NO']), eppSoT($r['BIN_NO']),
                (float)eppPoNumText($r['QTY']), eppSoT($r['LOC_CODE']), $id);
        }
    }
    foreach (["DELETE FROM BCS_TAX_TRAN WHERE TRAN_ID = :p_id", "DELETE FROM BCS_DESPATCH_DETAILS WHERE DESP_ID = :p_id"] as $sql) {
        $xb = [':p_id' => $id];
        eppTaskExec($sql, $xb);
    }

    // In with the new.
    $total = 0.0;
    $arts = 0;
    foreach ($want as $w) {
        $line = $w['line'];
        $item = $line['itemCode'];
        $loc = $line['loc'];
        $arts += (int)$w['noArt'];
        foreach ($w['lots'] as $x) {
            $lot = $x['lot'];
            $q = $x['qty'];
            $rate = (float)$lot['rate'];
            $clg = (float)$lot['rateClg'];
            $disc = eppSdpDisc($q, $rate, $line['factor'], $line['perF']);
            $discClg = eppSdpDisc($q, $clg, $line['factor'], $line['perF']);
            $ib = [
                ':p_id' => $id, ':p_so' => eppSoT($d['SORD_NO']), ':p_item' => $item, ':p_lot' => $lot['lotNo'], ':p_bin' => $lot['binNo'],
                ':p_ord' => eppSdpN($line['ordered'], 3), ':p_qty' => eppSdpN($q, 3), ':p_loc' => $loc ?: null, ':p_unit' => $line['unit'] ?: null,
                ':p_rate' => eppSdpN($rate), ':p_art' => $w['noArt'] === '' ? null : $w['noArt'], ':p_site' => $site, ':p_date' => $date,
                ':p_by' => $by, ':p_clg' => eppSdpN($clg), ':p_disc' => eppSdpN($disc, 2), ':p_sodet' => $line['sodetId'], ':o_id' => '',
            ];
            eppTaskExec(
                "INSERT INTO BCS_DESPATCH_DETAILS (DESP_ID, SORD_NO, ITEM_CODE_ORD, ITEM_CODE, LOT_NO, BIN_NO, QUANTITY_ORD, QUANTITY, LOC_CODE,
                                                   UNIT_STD, UNIT, RATE_STDUOM, INVOICE_ID, NO_ART, SITE_CODE, MFG_DATE, EXP_DATE, CHG_DATE,
                                                   CHG_USER, STATUS, SITE_CODE_MFG, RATE_CLG, TAX_AMT, RATE_STD, COST_RATE, LINE_TYPE,
                                                   SCHEME_DISC, SODET_ID)
                 VALUES (:p_id, :p_so, :p_item, :p_item, :p_lot, :p_bin, {$num(':p_ord')}, {$num(':p_qty')}, :p_loc,
                         :p_unit, :p_unit, {$num(':p_rate')}, :p_id, TO_NUMBER(:p_art), :p_site, {$bal('MFG_DATE')}, {$bal('EXP_DATE')}, SYSDATE,
                         :p_by, 'O',
                         (SELECT MAX(M.SITE_CODE_MFG) FROM BCS_STOCK_BALANCE M WHERE M.ITEM_CODE = :p_item AND M.LOT_NO = :p_lot AND M.LOC_CODE = :p_loc),
                         {$num(':p_clg')}, 0, {$num(':p_rate')}, {$bal('RATE')}, 'C', {$num(':p_disc')}, TO_NUMBER(:p_sodet))
                 RETURNING TO_CHAR(ID) INTO :o_id",
                $ib,
                [':o_id']
            );
            $detId = (string)$ib[':o_id'];
            $taxable = round($rate * $q - $disc, 2);
            $tax = eppSdpTaxIns($id, (string)$d['ORD_ISO'], $item, $lot['lotNo'], $fe, $line['taxChap'], $line['taxClass'], $line['taxEnv'],
                $taxable, round($clg * $q - $discClg, 2), $detId, $by);
            if ($tax === null) {
                eppSdpFail("The tax of {$item} (lot {$lot['lotNo']}) couldn't be worked out.");
            }
            $tb = [':p_tax' => eppSdpN($tax, 2), ':p_det' => $detId];
            eppTaskExec("UPDATE BCS_DESPATCH_DETAILS SET TAX_AMT = {$num(':p_tax')} WHERE ID = TO_NUMBER(:p_det)", $tb);
            eppSdpStock('alloc', $date, $item, $site, $lot['lotNo'], $lot['binNo'], $q, $loc, $id);
            $total += $taxable + $tax;
        }
    }
    $rnd = eppSdpRounding() ? round(round($total) - $total, 2) : 0.0;
    $vb = [':p_tot' => eppSdpN($total + $rnd, 2), ':p_art' => (string)$arts, ':p_id' => $id];
    eppTaskExec("UPDATE BCS_SO_DESPATCH SET TOT_VALUE = {$num(':p_tot')}, NO_ART = TO_NUMBER(:p_art), CHG_ON = SYSDATE WHERE DESP_ID = :p_id", $vb);
    oci_commit($sql___func___con);

    $out = eppSdpLoad($id, true);
    $out['lines'] = eppSdpDetails(eppSdpRow($id), true, false);
    oci_rollback($sql___func___con);
    apiResponse(true, $want ? "Despatch details saved." : "Despatch details cleared.", $out);
} catch (Throwable $e) {
    oci_rollback($sql___func___con);
    error_log("saveDespDetails: " . $e->getMessage());
    apiResponse(false, "Unable to save the despatch details. Please try again.", null, 500);
}
