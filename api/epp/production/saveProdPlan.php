<?php
/*
 * Production Plan: the calculations (PRODUCTION_PROC), each in one transaction.
 * Request:  POST { action: "plan", month: YYYYMM, rows: [{ itemCode, series, quantity }] }   Calculate Production Plan
 *           POST { action: "semi", id, rows: [{ id, batches }] }    Calculate Semi Finish (the bulk batches, F)
 *           POST { action: "rm", id, rows: [{ id, batches }] }      Calculate Raw Material (the semi finished, S)
 * Response: plan: the view (as getProdPlan.php?id=); semi / rm: { view, type, rows } (the tab's rows again)
 * Errors:   month; rows
 */

require_once __DIR__ . "/prodPlanCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

function eppPplStop(string $key, string $message): void
{
    apiResponse(false, $message, null, 400, [$key => $message]);
}

try {
    eppPplAccess($empCode, true);
    $site = eppAdiSite();
    $action = (string)($data['action'] ?? '');
    $rows = is_array($data['rows'] ?? null) ? $data['rows'] : [];
    $by = eppItemBy($empCode, 'BCS_FILLPLAN', 'CHG_BY');
    [$year] = eppAdiYear();

    if ($action === 'plan') {
        $month = trim((string)($data['month'] ?? ''));
        if (!in_array($month, array_column(eppMrpMonths($year), 'value'), true)) {
            eppPplStop('month', "Please select the transaction month.");
        }
        $items = [];
        foreach (multiRec(eppPplItemSql(), [':p_m' => $month, ':p_site' => $site]) ?: [] as $r) {
            $items[eppWoTrim($r['ITEM_CODE']) . '|' . eppWoTrim($r['ITEM_SER'])] = true;
        }
        $take = [];
        foreach ($rows as $r) {
            $key = trim((string)($r['itemCode'] ?? '')) . '|' . trim((string)($r['series'] ?? ''));
            $q = eppMrpInt($r['quantity'] ?? '');
            if (!isset($items[$key])) {
                eppPplStop('rows', explode('|', $key)[0] . " isn't in this month's confirmed sales forecast. Please Get Data again.");
            }
            if ($q === null) {
                eppPplStop('rows', explode('|', $key)[0] . ": the filling plan must be a whole number.");
            }
            if ($q !== '' && (int)$q > 0) {
                $take[$key] = $q;
            }
        }
        if (!$take) {
            eppPplStop('rows', "Please enter the filling plan of at least one item.");
        }

        $plan = eppPplPlan($site, '', $month);
        if ($plan) {
            $id = $plan['tranId'];
            $b = [':p_id' => $id];
            eppTaskExec("SELECT TRAN_ID FROM BCS_FILLPLAN WHERE TRAN_ID = :p_id FOR UPDATE", $b);
            $b = [':p_id' => $id];
            eppTaskExec("DELETE FROM BCS_FILLPLAN_DETAILS WHERE TRAN_ID = :p_id", $b);
            $b = [':p_m' => $month, ':p_site' => $site];
            eppTaskExec("DELETE FROM BCS_PRODUCTION_PLAN WHERE SF_DATE = TO_DATE(:p_m, 'YYYYMM') AND SF_PERIOD = :p_m AND SITE_CODE = :p_site", $b);
            $b = [':p_by' => $by, ':p_id' => $id];
            eppTaskExec("UPDATE BCS_FILLPLAN SET CHG_ON = SYSDATE, CHG_BY = :p_by WHERE TRAN_ID = :p_id", $b);
        } else {
            $id = mb_strtoupper(eppWoTrim(multiRec(
                "SELECT utility_proc.get_tranId(:p_site, :p_yr, 'FP') AS T FROM DUAL",
                [':p_site' => $site, ':p_yr' => $year]
            )[0]['T'] ?? ''));
            if ($id === '') {
                eppAdiFail("Unable to get the next plan number (series FP).");
            }
            $b = [':p_id' => $id, ':p_m' => $month, ':p_site' => $site, ':p_by' => $by];
            eppTaskExec(
                "INSERT INTO BCS_FILLPLAN (TRAN_ID, TRAN_DATE, SITE_CODE, PRD_CODE, CHG_ON, CHG_BY)
                 VALUES (:p_id, TO_DATE(:p_m, 'YYYYMM'), :p_site, :p_m, SYSDATE, :p_by)",
                $b
            );
        }
        foreach ($take as $key => $q) {
            [$item] = explode('|', $key, 2);
            // As the old code: the series is the company item's.
            $ser = eppWoTrim(multiRec(
                "SELECT MAX(ITEM_SER) AS S FROM BCS_SITE_ITEMS WHERE ITEM_CODE = :p_i AND SITE_CODE = :p_s",
                [':p_i' => $item, ':p_s' => $site]
            )[0]['S'] ?? '') ?: explode('|', $key, 2)[1];
            $b = [':p_id' => $id, ':p_i' => $item, ':p_ser' => $ser, ':p_q' => $q];
            eppTaskExec(
                "INSERT INTO BCS_FILLPLAN_DETAILS (TRAN_ID, ITEM_CODE, ITEM_SER, QUANTITY) VALUES (:p_id, :p_i, :p_ser, " . eppItemNumSql(':p_q') . ")",
                $b
            );
        }
        eppPplProc(
            "BEGIN :o_res := TO_CHAR(PRODUCTION_PROC.GET_MRP(:p_id, :p_by)); END;",
            [':p_id' => $id, ':p_by' => $by],
            "Error on procedure get MRP."
        );
        eppPplProc(
            "DECLARE r NUMBER; BEGIN PRODUCTION_PROC.CALC_MRP_SUMMARY(TO_DATE(:p_m, 'YYYYMM'), :p_site, :p_by, r); :o_res := TO_CHAR(r); END;",
            [':p_m' => $month, ':p_site' => $site, ':p_by' => $by],
            "Error on MRP summary."
        );
        oci_commit($sql___func___con);
        apiResponse(true, "Production plan calculated.", eppPplView($site, $month, eppPplPlan($site, $id)));
    }

    if ($action === 'semi' || $action === 'rm') {
        $id = mb_strtoupper(trim((string)($data['id'] ?? '')));
        if ($id === '' || !($plan = eppPplPlan($site, $id))) {
            apiResponse(false, "This production plan wasn't found for the chosen company.", null, 404);
        }
        $month = $plan['month'];
        $type = $action === 'semi' ? 'F' : 'S';
        $have = [];
        foreach (multiRec(
            "SELECT TO_CHAR(ID) AS ID, ITEM_CODE, ITEM_SER FROM BCS_MRP_BATCH_PLAN
              WHERE SF_DATE = TO_DATE(:p_m, 'YYYYMM') AND SITE_CODE = :p_site AND BATCH_TYPE = :p_t",
            [':p_m' => $month, ':p_site' => $site, ':p_t' => $type]
        ) ?: [] as $r) {
            $have[$r['ID']] = $r;
        }
        $set = [];
        foreach ($rows as $r) {
            $rid = trim((string)($r['id'] ?? ''));
            $n = eppPplBatchNo($r['batches'] ?? '');
            if (!isset($have[$rid])) {
                eppPplStop('rows', "The list has changed. Please reload the page.");
            }
            if ($n === null) {
                eppPplStop('rows', eppWoTrim($have[$rid]['ITEM_CODE']) . ": No of Batch must be a number (up to 3 decimals).");
            }
            $set[$rid] = $n === '' ? '0' : $n;
        }
        if (!$set) {
            eppPplStop('rows', "There are no rows to calculate.");
        }

        $base = [':p_m' => $month, ':p_site' => $site];
        if ($type === 'F') {
            $b = $base;
            eppTaskExec("UPDATE BCS_MRP_BATCH_PLAN SET REQ_QTY = 0, NOOF_BTCH = 0 WHERE SF_DATE = TO_DATE(:p_m, 'YYYYMM') AND BATCH_TYPE = 'S' AND SITE_CODE = :p_site", $b);
        }
        $b = $base;
        eppTaskExec("UPDATE BCS_MRP_RM_PLAN SET REQ_QTY = 0, NOOF_BTCH = 0 WHERE SF_DATE = TO_DATE(:p_m, 'YYYYMM') AND SITE_CODE = :p_site AND RM_TYPE = 'S'", $b);

        foreach ($set as $rid => $n) {
            $r = $have[$rid];
            $b = [':p_n' => $n, ':p_id' => $rid];
            eppTaskExec("UPDATE BCS_MRP_BATCH_PLAN SET NOOF_BTCH = " . eppItemNumSql(':p_n') . " WHERE ID = TO_NUMBER(:p_id)", $b);
            if ((float)$n <= 0) {
                continue;
            }
            $args = [':p_m' => $month, ':p_site' => $site, ':p_i' => eppWoTrim($r['ITEM_CODE']), ':p_ser' => eppWoTrim($r['ITEM_SER']), ':p_n' => $n];
            if ($type === 'F') {
                eppPplProc(
                    "DECLARE r NUMBER; BEGIN PRODUCTION_PROC.CALC_BATCH_MRP(TO_DATE(:p_m, 'YYYYMM'), :p_site, :p_i, :p_ser, " . eppItemNumSql(':p_n') . ", NULL, r); :o_res := TO_CHAR(r); END;",
                    $args,
                    "Error calculating the semi finished batches of " . eppWoTrim($r['ITEM_CODE']) . "."
                );
            } else {
                eppPplProc(
                    "DECLARE r NUMBER; BEGIN PRODUCTION_PROC.CALC_BATCH_RM(TO_DATE(:p_m, 'YYYYMM'), :p_site, :p_i, :p_ser, " . eppItemNumSql(':p_n') . ", r); :o_res := TO_CHAR(r); END;",
                    $args,
                    "Error calculating the raw material of " . eppWoTrim($r['ITEM_CODE']) . "."
                );
            }
        }
        if ($type === 'S') {
            // As the old save code: then the bulk batches' raw material.
            foreach (multiRec(
                "SELECT ITEM_CODE, ITEM_SER, " . eppWoNum('NOOF_BTCH') . " AS NB FROM BCS_MRP_BATCH_PLAN
                  WHERE SF_DATE = TO_DATE(:p_m, 'YYYYMM') AND SITE_CODE = :p_site AND BATCH_TYPE = 'F' AND NVL(NOOF_BTCH, 0) > 0",
                $base
            ) ?: [] as $f) {
                eppPplProc(
                    "DECLARE r NUMBER; BEGIN PRODUCTION_PROC.CALC_BATCH_RM(TO_DATE(:p_m, 'YYYYMM'), :p_site, :p_i, :p_ser, " . eppItemNumSql(':p_n') . ", r); :o_res := TO_CHAR(r); END;",
                    $base + [':p_i' => eppWoTrim($f['ITEM_CODE']), ':p_ser' => eppWoTrim($f['ITEM_SER']), ':p_n' => eppPoNumText($f['NB'])],
                    "Error calculating the raw material of " . eppWoTrim($f['ITEM_CODE']) . "."
                );
            }
        }
        oci_commit($sql___func___con);
        apiResponse(true, $type === 'F' ? "Semi finished batches calculated." : "Raw material calculated.", [
            'view' => eppPplView($site, $month, $plan),
            'type' => $type,
            'rows' => eppPplBatches($site, $month, $type),
        ]);
    }

    apiResponse(false, "Invalid action.", null, 400);
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("saveProdPlan: " . $e->getMessage());
    apiResponse(false, "Unable to calculate the production plan. Please try again.", null, 500);
}
