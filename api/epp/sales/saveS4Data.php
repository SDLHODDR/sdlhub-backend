<?php
/*
 * S4 Data: saves a month's sheet (straight away, no task).
 * Request:  POST { period, rows: [{ custCode, seq, flag, clStock, target, crNote }] }   the figures in lakhs
 *           A customer is kept when any figure is above 0; a saved one with all 0 is removed (unless sales orders /
 *           despatches have added totals to it: then it stays, with 0). Customers not sent are left as they are.
 * Response: { period, prev, rows, summary, saved, removed }
 * Errors:   "seq.<cust>" | "flag.<cust>" | "clStock.<cust>" | "target.<cust>" | "crNote.<cust>", rows
 */

require_once __DIR__ . "/s4DataCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppS4Access($empCode, true);
    [$site, $fe, $year] = eppS4Context();
    $periods = eppS4Periods($year);
    $period = trim((string)($data['period'] ?? ''));
    if (!in_array($period, array_column($periods, 'value'), true)) {
        apiResponse(false, "Please select a month of the EPP year.", null, 400);
    }
    $by = mb_substr(mb_strtoupper($empCode), 0, 10);

    $saved = [];
    foreach (multiRec(
        "SELECT ID, CUST_CODE, TOT_ORDER, TOT_DESP FROM BCS_S4_DATA WHERE FIN_ENTITY = :p_fe AND PRD_CODE = :p_prd",
        [':p_fe' => $fe, ':p_prd' => $period]
    ) ?: [] as $r) {
        $saved[eppS4T($r['CUST_CODE'])] ??= $r;
    }

    $e = [];
    $out = [];
    $seen = [];
    foreach (is_array($data['rows'] ?? null) ? $data['rows'] : [] as $r) {
        if (!is_array($r)) {
            continue;
        }
        $c = mb_strtoupper(eppS4T($r['custCode'] ?? ''));
        if ($c === '' || isset($seen[$c])) {
            continue;
        }
        $seen[$c] = true;
        $v = [];
        $seq = trim((string)($r['seq'] ?? ''));
        if ($seq !== '' && !preg_match('/^\d{1,3}(\.\d{1,2})?$/', $seq)) {
            $e["seq.{$c}"] = "The sequence of {$c} can be up to 3 digits and 2 decimals.";
        }
        $flag = trim((string)($r['flag'] ?? ''));
        if ($flag !== '' && !preg_match('/^\d{1,10}$/', $flag)) {
            $e["flag.{$c}"] = "The flag of {$c} must be a whole number.";
        }
        $any = false;
        foreach (EPP_S4_FIGURES as $k => $col) {
            $n = trim((string)($r[$k] ?? ''));
            if ($n === '') {
                $n = '0';
            }
            if (!preg_match('/^\d{1,13}(\.\d{1,2})?$/', $n)) {
                $e["{$k}.{$c}"] = "Please enter a number (up to 2 decimals) for {$c}.";
            } elseif ((float)$n > 0) {
                $any = true;
            }
            $v[$k] = $n;
        }
        $out[$c] = ['seq' => $seq, 'flag' => $flag, 'any' => $any] + $v;
    }
    // New customers must be active ones.
    $new = array_keys(array_filter($out, fn($o, $c) => $o['any'] && !isset($saved[$c]), ARRAY_FILTER_USE_BOTH));
    $states = [];
    if ($new) {
        $b = [];
        foreach ($new as $i => $c) {
            $b[":p_c{$i}"] = $c;
        }
        foreach (multiRec(
            "SELECT CUST_CODE, STATE_CODE FROM BCS_CUSTOMER WHERE STATUS = 'A' AND CUST_CODE IN (" . implode(', ', array_keys($b)) . ")",
            $b
        ) ?: [] as $r) {
            $states[eppS4T($r['CUST_CODE'])] = eppS4T($r['STATE_CODE']);
        }
        foreach ($new as $c) {
            if (!array_key_exists($c, $states)) {
                $e["clStock.{$c}"] = "{$c} isn't an active customer.";
            }
        }
    }
    if ($e) {
        apiResponse(false, reset($e), null, 400, $e);
    }

    $n = ['saved' => 0, 'removed' => 0];
    foreach ($out as $c => $o) {
        $old = $saved[$c] ?? null;
        $set = [
            ':p_seq' => $o['seq'], ':p_flag' => $o['flag'], ':p_cl' => $o['clStock'], ':p_tg' => $o['target'], ':p_cr' => $o['crNote'],
            ':p_by' => $by,
        ];
        $nums = "REP_SEQ = " . eppItemNumSql(':p_seq') . ", FLAG = " . eppItemNumSql(':p_flag') . ", CL_STOCK = " . eppItemNumSql(':p_cl')
            . ", TARGET = " . eppItemNumSql(':p_tg') . ", CR_NOTE = " . eppItemNumSql(':p_cr');
        if ($old) {
            $hasTotals = (float)$old['TOT_ORDER'] != 0 || (float)$old['TOT_DESP'] != 0;
            if (!$o['any'] && !$hasTotals) {
                $b = [':p_id' => (string)$old['ID']];
                eppTaskExec("DELETE FROM BCS_S4_DATA WHERE ID = :p_id", $b);
                $n['removed']++;
                continue;
            }
            $set[':p_id'] = (string)$old['ID'];
            eppTaskExec("UPDATE BCS_S4_DATA SET {$nums}, CHG_ON = SYSDATE, CHG_BY = :p_by WHERE ID = :p_id", $set);
            $n['saved']++;
        } elseif ($o['any']) {
            $set += [':p_fe' => $fe, ':p_prd' => $period, ':p_cust' => $c, ':p_state' => $states[$c] === '' ? null : $states[$c]];
            eppTaskExec(
                "INSERT INTO BCS_S4_DATA (FIN_ENTITY, PRD_CODE, CUST_CODE, STATE_CODE, REP_SEQ, FLAG, CL_STOCK, TARGET, CR_NOTE,
                                          TOT_ORDER, TOT_DESP, CHG_ON, CHG_BY)
                 VALUES (:p_fe, :p_prd, :p_cust, :p_state, " . eppItemNumSql(':p_seq') . ", " . eppItemNumSql(':p_flag') . ", "
                    . eppItemNumSql(':p_cl') . ", " . eppItemNumSql(':p_tg') . ", " . eppItemNumSql(':p_cr') . ", 0, 0, SYSDATE, :p_by)",
                $set
            );
            $n['saved']++;
        }
    }
    oci_commit($sql___func___con);
    $msg = "S4 data of {$period} saved: {$n['saved']} customer(s)" . ($n['removed'] ? ", {$n['removed']} removed." : ".");
    apiResponse(true, $msg, [
        'period'  => $period,
        'prev'    => eppS4PrevPeriod($period),
        'rows'    => eppS4Rows($fe, $period),
        'summary' => eppS4Summary($fe, $periods),
    ] + $n);
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("saveS4Data: " . $e->getMessage());
    apiResponse(false, "Unable to save the S4 data. Please try again.", null, 500);
}
