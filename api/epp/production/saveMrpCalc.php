<?php
/*
 * MRP Calculation: Calculate Plan (the filling plan) and a level's Calculate; both queue the database jobs.
 * Request:  POST { action: "plan", month: YYYYMM, rows: [{ itemCode, bomCode, fpQty, batches }] }
 *           POST { action: "level", id, level: N, rows: [{ itemCode, bomCode, batches }] }
 * Response: plan: the month's view (as getMrpCalc.php?id=); level: { level, rows, jobs }
 * Errors:   month; rows (the first wrong row, by item code)
 */

require_once __DIR__ . "/mrpCalcCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

function eppMrpStop(string $key, string $message): void
{
    apiResponse(false, $message, null, 400, [$key => $message]);
}

/** Refuses while this calculation's jobs are still queued. */
function eppMrpIdle(string $calcId): void
{
    $j = eppMrpJobs($calcId);
    if ($j['pending'] > $j['failed']) {
        apiResponse(false, "The last calculation is still running. Please wait until it's done.", null, 409);
    }
}

try {
    eppMrpAccess($empCode, true);
    $site = eppAdiSite();
    $action = (string)($data['action'] ?? '');
    $rows = is_array($data['rows'] ?? null) ? $data['rows'] : [];
    $by = eppItemBy($empCode, 'BCS_SF_CALC', 'CHG_BY');

    if ($action === 'plan') {
        [$year] = eppAdiYear();
        $month = trim((string)($data['month'] ?? ''));
        if (!in_array($month, array_column(eppMrpMonths($year), 'value'), true)) {
            eppMrpStop('month', "Please select the transaction month.");
        }
        $calc = eppMrpCalc($site, '', $month);
        if ($calc) {
            eppMrpIdle($calc['id']);
        }

        // Rows of the month's forecast items, with their BOMs; a row counts with a filling plan quantity and WO planned.
        $items = [];
        foreach (multiRec(eppMrpItemSql(), [':p_m' => $month, ':p_site' => $site]) ?: [] as $r) {
            $items[eppWoTrim($r['ITEM_CODE'])] = true;
        }
        $boms = eppMrpBoms($site, $month);
        $take = [];
        foreach ($rows as $r) {
            $item = trim((string)($r['itemCode'] ?? ''));
            $fp = eppMrpInt($r['fpQty'] ?? '');
            $nb = eppMrpInt($r['batches'] ?? '');
            $bom = trim((string)($r['bomCode'] ?? ''));
            if (!isset($items[$item])) {
                eppMrpStop('rows', "{$item} isn't in this month's confirmed sales forecast. Please Get Data again.");
            }
            if ($fp === null) {
                eppMrpStop('rows', "{$item}: the filling plan must be a whole number.");
            }
            if ($nb === null) {
                eppMrpStop('rows', "{$item}: WO planned must be a whole number.");
            }
            if ($fp === '' || $nb === '' || (int)$nb <= 0 || isset($take[$item])) {
                continue;
            }
            if (!in_array($bom, array_column($boms[$item] ?? [], 'value'), true)) {
                eppMrpStop('rows', "{$item}: please select an active BOM.");
            }
            $take[$item] = ['fp' => $fp, 'nb' => $nb, 'bom' => $bom];
        }
        if (!$take) {
            eppMrpStop('rows', "Please enter the filling plan and WO planned of at least one item.");
        }

        if ($calc) {
            $id = $calc['id'];
            $b = [':p_id' => $id];
            eppTaskExec("SELECT ID FROM BCS_SF_CALC WHERE ID = " . eppItemNumSql(':p_id') . " FOR UPDATE", $b);
            foreach (['BCS_SF_CALC_BATCH_PLAN' => 'SFCALC_ID', 'BCS_SF_CALC_RM_PLAN' => 'SFCALC_ID', 'BCS_SF_CALC_DET' => 'SFCAL_ID'] as $t => $col) {
                $b = [':p_id' => $id];
                eppTaskExec("DELETE FROM {$t} WHERE {$col} = " . eppItemNumSql(':p_id'), $b);
            }
            $b = [':p_by' => $by, ':p_id' => $id];
            eppTaskExec("UPDATE BCS_SF_CALC SET CHG_ON = SYSDATE, CHG_BY = :p_by WHERE ID = " . eppItemNumSql(':p_id'), $b);
        } else {
            $b = [':p_m' => $month, ':p_site' => $site, ':p_by' => $by, ':o_id' => ''];
            eppTaskExec(
                "INSERT INTO BCS_SF_CALC (TRAN_DATE, DESCR, SITE_CODE, PRD_CODE_FROM, PRD_CODE_TO, CHG_ON, CHG_BY, CONFIRMED, COUNT_STOCK)
                 VALUES (TO_DATE(:p_m, 'YYYYMM'), :p_m || ' - ' || TO_CHAR(ADD_MONTHS(TO_DATE(:p_m, 'YYYYMM'), 2), 'YYYYMM'), :p_site, :p_m,
                         TO_CHAR(ADD_MONTHS(TO_DATE(:p_m, 'YYYYMM'), 2), 'YYYYMM'), SYSDATE, :p_by, 'N', 'Y')
                 RETURNING ID INTO :o_id",
                $b,
                [':o_id']
            );
            $id = trim((string)$b[':o_id']);
        }

        $dt = eppMrpJobDate($month);
        foreach ($take as $item => $t) {
            $ser = eppWoTrim(multiRec(
                "SELECT MAX(ITEM_SER) AS S FROM BCS_SITE_ITEMS WHERE ITEM_CODE = :p_i AND SITE_CODE = :p_s",
                [':p_i' => $item, ':p_s' => $site]
            )[0]['S'] ?? '');
            $bom = multiRec(
                "SELECT " . eppWoNum('MAX_BATCH_QTY') . " AS BQ, " . eppWoNum('YIELD_PERC') . " AS YP FROM BCS_BOM
                  WHERE ITEM_CODE = :p_i AND BOM_CODE = :p_b AND TYPE = 'B' AND ROWNUM = 1",
                [':p_i' => $item, ':p_b' => $t['bom']]
            )[0] ?? ['BQ' => null, 'YP' => null];
            $bq = eppPoNumText($bom['BQ']);
            $req = (int)$t['fp'] > 0 ? $t['fp'] : eppPoNumText((string)((int)$t['nb'] * (float)$bq));

            $b = [':p_id' => $id, ':p_ser' => $ser, ':p_i' => $item, ':p_q' => $t['nb'], ':p_b' => $t['bom'], ':p_fp' => $t['fp']];
            eppTaskExec(
                "INSERT INTO BCS_SF_CALC_DET (SFCAL_ID, ITEM_SER, ITEM_CODE, QUANTITY, BOM_CODE, FP_QTY)
                 VALUES (" . eppItemNumSql(':p_id') . ", :p_ser, :p_i, " . eppItemNumSql(':p_q') . ", :p_b, " . eppItemNumSql(':p_fp') . ")",
                $b
            );
            $b = [
                ':p_m' => $month, ':p_ser' => $ser, ':p_i' => $item, ':p_yp' => eppPoNumText($bom['YP']), ':p_bq' => $bq,
                ':p_req' => $req, ':p_nb' => $t['nb'], ':p_b' => $t['bom'], ':p_site' => $site, ':p_id' => $id,
            ];
            eppTaskExec(
                "INSERT INTO BCS_SF_CALC_BATCH_PLAN (CALC_DATE, SF_DATE, ITEM_SER, ITEM_CODE, YIELD_PERC, BATCH_QTY, REQ_QTY, NOOF_BTCH,
                        BOM_CODE, BOM_CODE_REF, WO_CREATED, BOM_STR, CONFIRM, SITE_CODE, BATCH_TYPE, SFCALC_ID)
                 VALUES (SYSDATE, TO_DATE(:p_m, 'YYYYMM'), :p_ser, :p_i, " . eppItemNumSql(':p_yp') . ", " . eppItemNumSql(':p_bq') . ",
                        " . eppItemNumSql(':p_req') . ", " . eppItemNumSql(':p_nb') . ", :p_b, :p_b, 'N', :p_b, 'N', :p_site, 1, " . eppItemNumSql(':p_id') . ")",
                $b
            );
            eppMrpQueue($id, 'cal_prod_mrp_plan_job', [$t['bom'], $dt, $site, 2, $id, $req, $t['nb'], $t['bom']], 20);
        }
        eppMrpQueue($id, 'cal_prod_mrp_plan_upd', [$id], 50);

        oci_commit($sql___func___con);
        $calc = eppMrpCalc($site, $id);
        apiResponse(true, "Calculation started. The levels and RM / PM fill in as the jobs finish.", eppMrpView($site, $month, $calc));
    }

    if ($action === 'level') {
        $id = trim((string)($data['id'] ?? ''));
        $level = (int)($data['level'] ?? 0);
        if (!preg_match('/^\d{1,15}$/', $id) || !($calc = eppMrpCalc($site, $id))) {
            apiResponse(false, "This calculation wasn't found for the chosen company.", null, 404);
        }
        if (!in_array($level, eppMrpLevels($id), true)) {
            apiResponse(false, "This level wasn't found. Please reload the page.", null, 404);
        }
        eppMrpIdle($id);
        $have = [];
        foreach (eppMrpLevel($site, $id, $level) as $r) {
            $have[$r['key']] = $r;
        }
        $take = [];
        foreach ($rows as $r) {
            $key = trim((string)($r['itemCode'] ?? '')) . '|' . trim((string)($r['bomCode'] ?? ''));
            $nb = eppMrpInt($r['batches'] ?? '');
            if (!isset($have[$key])) {
                eppMrpStop('rows', "{$key} isn't in this level any more. Please reload the page.");
            }
            if ($nb === null) {
                eppMrpStop('rows', "{$have[$key]['itemCode']}: WO planned must be a whole number.");
            }
            if ($nb !== '' && (int)$nb > 0) {
                $take[$key] = $nb;
            }
        }
        if (!$take) {
            eppMrpStop('rows', "Please enter WO planned of at least one item.");
        }

        $dt = eppMrpJobDate($calc['month']);
        $num = fn($k) => eppItemNumSql($k);
        foreach ($take as $key => $nb) {
            [$item, $bomCode] = explode('|', $key, 2);
            $bom = multiRec(
                "SELECT " . eppWoNum('BATCH_QTY') . " AS BQ, " . eppWoNum('YIELD_PERC') . " AS YP FROM BCS_BOM
                  WHERE ITEM_CODE = :p_i AND BOM_CODE = :p_b AND SITE_CODE = :p_s AND ROWNUM = 1",
                [':p_i' => $item, ':p_b' => $bomCode, ':p_s' => $site]
            )[0] ?? ['BQ' => null, 'YP' => null];
            $plan = multiRec(
                "SELECT " . eppWoNum('SUM(REQ_QTY)') . " AS REQ, " . eppWoNum('SUM(NOOF_BTCH)') . " AS NB FROM BCS_SF_CALC_BATCH_PLAN
                  WHERE SFCALC_ID = {$num(':p_id')} AND ITEM_CODE = :p_i AND BOM_CODE = :p_b",
                [':p_id' => $id, ':p_i' => $item, ':p_b' => $bomCode]
            )[0] ?? [];
            $first = multiRec(
                "SELECT BOM_CODE_REF, BOM_STR FROM (SELECT BOM_CODE_REF, BOM_STR FROM BCS_SF_CALC_BATCH_PLAN
                  WHERE SFCALC_ID = {$num(':p_id')} AND BOM_CODE = :p_b ORDER BY ID) WHERE ROWNUM = 1",
                [':p_id' => $id, ':p_b' => $bomCode]
            )[0] ?? [];
            $bomStr = eppWoTrim(explode('#', (string)($first['BOM_STR'] ?? ''))[0]);
            $bq = eppPoNumText($bom['BQ']);
            $actQty = eppPoNumText((string)((float)$bq * (int)$nb));

            // As the old page: the BOM's rows of every level and its materials go, one row of this level takes their place.
            foreach (['BCS_SF_CALC_BATCH_PLAN', 'BCS_SF_CALC_RM_PLAN'] as $t) {
                $b = [':p_id' => $id, ':p_b' => $bomCode];
                eppTaskExec("DELETE FROM {$t} WHERE SFCALC_ID = {$num(':p_id')} AND BOM_CODE = :p_b", $b);
            }
            $b = [
                ':p_m' => $calc['month'], ':p_ser' => $have[$key]['series'], ':p_i' => $item, ':p_yp' => eppPoNumText($bom['YP']),
                ':p_bq' => $bq, ':p_req' => eppPoNumText($plan['REQ'] ?? null), ':p_nb' => eppPoNumText($plan['NB'] ?? null),
                ':p_aq' => $actQty, ':p_aw' => $nb, ':p_b' => $bomCode, ':p_ref' => eppWoTrim($first['BOM_CODE_REF'] ?? ''),
                ':p_str' => $bomStr, ':p_site' => $site, ':p_lvl' => $level, ':p_id' => $id,
            ];
            eppTaskExec(
                "INSERT INTO BCS_SF_CALC_BATCH_PLAN (CALC_DATE, SF_DATE, ITEM_SER, ITEM_CODE, YIELD_PERC, BATCH_QTY, REQ_QTY, NOOF_BTCH,
                        ACT_WO_QTY, ACT_WO, BOM_CODE, BOM_CODE_REF, WO_CREATED, BOM_STR, CONFIRM, SITE_CODE, BATCH_TYPE, SFCALC_ID)
                 VALUES (SYSDATE, TO_DATE(:p_m, 'YYYYMM'), :p_ser, :p_i, {$num(':p_yp')}, {$num(':p_bq')}, {$num(':p_req')}, {$num(':p_nb')},
                        {$num(':p_aq')}, {$num(':p_aw')}, :p_b, :p_ref, 'N', :p_str, 'N', :p_site, :p_lvl, {$num(':p_id')})",
                $b
            );
            eppMrpQueue($id, 'cal_prod_mrp_plan_job', [$bomCode, $dt, $site, $level + 1, $id, $actQty, $nb, $bomStr], 20);
        }
        eppMrpQueue($id, 'cal_prod_mrp_plan_upd', [$id], 50);

        oci_commit($sql___func___con);
        apiResponse(true, "Calculation started. The levels and RM / PM fill in as the jobs finish.", ['level' => $level, 'rows' => eppMrpLevel($site, $id, $level), 'jobs' => eppMrpJobs($id)]);
    }

    apiResponse(false, "Invalid action.", null, 400);
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("saveMrpCalc: " . $e->getMessage());
    apiResponse(false, "Unable to calculate the plan. Please try again.", null, 500);
}
