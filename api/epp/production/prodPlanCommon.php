<?php
/*
 * EPP > Production > Transaction > Production Plan (menu edit_production_plan.php; old code production_plan.php /
 * production_sv.php): the month's filling plan from the confirmed sales forecast, then the batches and materials the
 * PRODUCTION_PROC procedures work out from it.
 *
 *   BCS_FILLPLAN          ID (trigger), TRAN_ID (series FP), TRAN_DATE (the month's 1st), SITE_CODE, PRD_CODE (YYYYMM), CHG_ON/BY.
 *   BCS_FILLPLAN_DETAILS  ID (trigger), TRAN_ID, ITEM_CODE, ITEM_SER, QUANTITY (the filling plan).
 *   BCS_MRP_BATCH_PLAN    per SF_DATE and site: BATCH_TYPE F (bulk batches) / S (semi finished), REQ_QTY, BATCH_QTY, NOOF_BTCH.
 *   BCS_MRP_RM_PLAN       the raw / packing materials (RM_TYPE), REQ_QTY.
 *   BCS_PRODUCTION_PLAN   the procedures' working rows (SF_DATE, SF_PERIOD).
 *
 * Flow, as the old code:
 * - Filling Plan: the month, Get Data: the forecast items with the opening stock and the forecast per period; Calculate
 *   Production Plan saves the quantities above 0 and runs PRODUCTION_PROC.GET_MRP(tran id, user) and
 *   CALC_MRP_SUMMARY(month, site, user);
 * - Bulk Batches (type F): No of Batch per item; Calculate Semi Finish clears the S batches and S materials, saves NOOF_BTCH
 *   and runs CALC_BATCH_MRP(month, site, item, series, batches, null) for each above 0;
 * - Semi Finished (type S): No of Batch per item; Calculate Raw Material clears the S materials, saves NOOF_BTCH and runs
 *   CALC_BATCH_RM for each S row above 0, then for each F row with batches (the old save code for this button; the old
 *   page never called it);
 * - RM/PM: the materials with the stock and the quantity to order (required - stock, at least 0).
 *
 * Changed from the old code:
 * - a month has one plan per company: Get Data opens it and Calculate works it out again (the old page made a new plan
 *   each time it had no id), and TRAN_DATE is the month's 1st (the old insert left it empty);
 * - the batch and material lists are of the chosen company (the old ones read every site's rows of the month);
 * - No of Batch is saved on the tab's own rows (BATCH_TYPE F or S); a material listed twice shows once, summed;
 * - "Create Work Order / Indent" isn't built (the old button called a missing function; its save code never committed).
 */

require_once __DIR__ . "/mrpCalcCommon.php"; // eppMrpMonths, eppMrpMonthText, eppMrpPeriods, eppMrpInt; work order helpers

const EPP_PPL_PROC = 'edit_production_plan.php';
const EPP_PPL_SCREEN = 'Production Plan';
const EPP_PPL_TYPES = ['F' => 'Bulk Batches', 'S' => 'Semi Finished'];

function eppPplAccess(string $empCode, bool $needEdit = false): string
{
    return eppItemAccess($empCode, EPP_PPL_PROC, EPP_PPL_SCREEN, null, $needEdit);
}

/** The company's plans of the year: [{value TRAN_ID, label}]. */
function eppPplList(string $site, string $fr, string $to): array
{
    return array_map(fn($r) => [
        'value' => eppWoTrim($r['TRAN_ID']),
        'label' => eppWoTrim($r['TRAN_ID']) . ' - ' . eppMrpMonthText(eppWoTrim($r['PRD_CODE'])),
    ], multiRec(
        "SELECT TRAN_ID, PRD_CODE FROM BCS_FILLPLAN
          WHERE SITE_CODE = :p_site AND TRAN_DATE BETWEEN TO_DATE(:p_fr, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD')
          ORDER BY TRAN_ID DESC",
        [':p_site' => $site, ':p_fr' => $fr, ':p_to' => $to]
    ) ?: []);
}

/** A plan of the company by number or month (the latest): {tranId, month, date} or null. */
function eppPplPlan(string $site, string $tranId = '', string $month = ''): ?array
{
    if ($tranId === '' && $month === '') {
        return null;
    }
    $r = multiRec(
        "SELECT * FROM (SELECT TRAN_ID, PRD_CODE, TO_CHAR(TRAN_DATE, 'YYYY-MM-DD') AS DT FROM BCS_FILLPLAN
          WHERE SITE_CODE = :p_site AND " . ($tranId !== '' ? "TRAN_ID = :p_k" : "PRD_CODE = :p_k") . "
          ORDER BY TRAN_ID DESC) WHERE ROWNUM = 1",
        [':p_site' => $site, ':p_k' => $tranId !== '' ? $tranId : $month]
    )[0] ?? null;
    return $r ? ['tranId' => eppWoTrim($r['TRAN_ID']), 'month' => eppWoTrim($r['PRD_CODE']), 'date' => $r['DT']] : null;
}

/** The month's confirmed forecast items: [[ITEM_CODE, ITEM_SER]]. */
function eppPplItemSql(): string
{
    return "SELECT DISTINCT DET.ITEM_CODE, SF.ITEM_SER
              FROM BCS_SALESFORECAST_DETAILS DET JOIN BCS_SALESFORECAST SF ON SF.TRAN_ID = DET.TRAN_ID
             WHERE SF.TRAN_DATE = TO_DATE(:p_m, 'YYYYMM') AND SF.SITE_CODE = :p_site AND SF.CONFIRMED = 'Y'";
}

/** The filling plan: [{key, itemCode, descr, series, seriesText, unit, stock, qty{period}, total, quantity}]. */
function eppPplRows(string $site, string $month, array $periods, ?array $plan): array
{
    $b = [':p_m' => $month, ':p_site' => $site];
    $items = multiRec(
        "SELECT I.ITEM_CODE, I.ITEM_SER, S.DESCR AS SER_DESCR, B.DESCR, SI.UNIT,
                " . eppWoNum("NVL(PRODUCTION_PROC.GET_ITEM_STOCK(TO_DATE(:p_m, 'YYYYMM') - 1, I.ITEM_CODE, :p_site, SI.LOC_CODE_APRV), 0)") . " AS STK
           FROM (" . eppPplItemSql() . ") I
           LEFT JOIN BCS_ITEM B ON B.ITEM_CODE = I.ITEM_CODE
           LEFT JOIN BCS_SITE_ITEMS SI ON SI.ITEM_CODE = I.ITEM_CODE AND SI.SITE_CODE = :p_site
           LEFT JOIN BCS_ITEMSER S ON S.ITEM_SER = I.ITEM_SER
          ORDER BY I.ITEM_SER, B.DESCR, I.ITEM_CODE",
        $b
    ) ?: [];
    $qty = [];
    foreach (multiRec(
        "SELECT DET.ITEM_CODE, SF.PRD_CODE, " . eppWoNum('SUM(DET.QUANTITY)') . " AS Q
           FROM BCS_SALESFORECAST_DETAILS DET JOIN BCS_SALESFORECAST SF ON SF.TRAN_ID = DET.TRAN_ID
          WHERE SF.TRAN_DATE = TO_DATE(:p_m, 'YYYYMM') AND SF.SITE_CODE = :p_site AND SF.CONFIRMED = 'Y'
          GROUP BY DET.ITEM_CODE, SF.PRD_CODE",
        $b
    ) ?: [] as $r) {
        $qty[eppWoTrim($r['ITEM_CODE'])][eppWoTrim($r['PRD_CODE'])] = (float)eppPoNumText($r['Q']);
    }
    $saved = [];
    if ($plan) {
        foreach (multiRec(
            "SELECT ITEM_CODE, ITEM_SER, " . eppWoNum('QUANTITY') . " AS Q FROM BCS_FILLPLAN_DETAILS WHERE TRAN_ID = :p_id",
            [':p_id' => $plan['tranId']]
        ) ?: [] as $r) {
            $saved[eppWoTrim($r['ITEM_CODE']) . '|' . eppWoTrim($r['ITEM_SER'])] = eppPoNumText($r['Q']);
        }
    }
    $num = fn($v) => rtrim(rtrim(number_format($v, 3, '.', ''), '0'), '.');
    $rows = [];
    foreach ($items as $it) {
        $code = eppWoTrim($it['ITEM_CODE']);
        $ser = eppWoTrim($it['ITEM_SER']);
        $per = [];
        $total = 0.0;
        foreach ($periods as $p) {
            $q = $qty[$code][$p] ?? null;
            $per[$p] = $q === null ? '' : $num($q);
            $total += $q ?? 0;
        }
        $rows[] = [
            'key'        => $code . '|' . $ser,
            'itemCode'   => $code,
            'descr'      => eppWoTrim($it['DESCR']),
            'series'     => $ser,
            'seriesText' => eppWoTrim($it['SER_DESCR']),
            'unit'       => eppWoTrim($it['UNIT']),
            'stock'      => $num((float)eppPoNumText($it['STK'])),
            'qty'        => $per,
            'total'      => $num($total),
            'quantity'   => $saved[$code . '|' . $ser] ?? '',
        ];
    }
    return $rows;
}

/** Bulk batches (F) or semi finished (S) of the month: [{id, series, itemCode, descr, inProgress, notInProgress, batchQty, required, stock, batches}]. */
function eppPplBatches(string $site, string $month, string $type): array
{
    $rows = multiRec(
        "SELECT TO_CHAR(A.ID) AS ID, A.ITEM_SER, A.ITEM_CODE, B.DESCR, " . eppWoNum('A.BATCH_QTY') . " AS BQ, " . eppWoNum('A.REQ_QTY') . " AS REQ,
                " . eppWoNum('A.NOOF_BTCH') . " AS NB,
                " . eppWoNum("NVL(PRODUCTION_PROC.GET_ITEM_STOCK(SYSDATE, A.ITEM_CODE, :p_site, 'SALE'), 0)") . " AS STK,
                " . eppWoNum('NVL(PRODUCTION_PROC.GET_WO_ITEM_INPROG(A.ITEM_CODE, :p_site), 0)') . " AS INP,
                " . eppWoNum('NVL(PRODUCTION_PROC.GET_WO_ITEM_OPEN(A.ITEM_CODE, :p_site), 0)') . " AS OPN
           FROM BCS_MRP_BATCH_PLAN A JOIN BCS_ITEM B ON B.ITEM_CODE = A.ITEM_CODE JOIN BCS_ITEMSER C ON C.ITEM_SER = A.ITEM_SER
          WHERE A.SF_DATE = TO_DATE(:p_m, 'YYYYMM') AND A.SITE_CODE = :p_site AND A.BATCH_TYPE = :p_t
          ORDER BY A.ITEM_SER, B.DESCR, A.ITEM_CODE",
        [':p_site' => $site, ':p_m' => $month, ':p_t' => $type]
    ) ?: [];
    return array_map(function ($r) {
        // As the old page: the number of batches shown is NOOF_BTCH / REQ_QTY.
        $req = (float)eppPoNumText($r['REQ']);
        $nb = (float)eppPoNumText($r['NB']);
        return [
            'id'            => $r['ID'],
            'series'        => eppWoTrim($r['ITEM_SER']),
            'itemCode'      => eppWoTrim($r['ITEM_CODE']),
            'descr'         => eppWoTrim($r['DESCR']),
            'inProgress'    => eppWoQ3($r['INP']),
            'notInProgress' => eppWoQ3($r['OPN']),
            'batchQty'      => eppWoQ3($r['BQ']),
            'required'      => eppWoQ3($r['REQ']),
            'stock'         => eppWoQ3($r['STK']),
            'batches'       => number_format($req != 0.0 ? $nb / $req : $nb, 3, '.', ''),
        ];
    }, $rows);
}

/** The month's materials, summed per item: [{itemCode, descr, series, required, stock, order}]. */
function eppPplMaterials(string $site, string $month): array
{
    $rows = multiRec(
        "SELECT R.ITEM_CODE, R.ITEM_SER, B.DESCR, " . eppWoNum('R.REQ') . " AS REQ,
                " . eppWoNum("NVL(PRODUCTION_PROC.GET_ITEM_STOCK(SYSDATE, R.ITEM_CODE, :p_site, 'SALE'), 0)") . " AS STK
           FROM (SELECT ITEM_CODE, ITEM_SER, SUM(REQ_QTY) AS REQ FROM BCS_MRP_RM_PLAN
                  WHERE SF_DATE = TO_DATE(:p_m, 'YYYYMM') AND SITE_CODE = :p_site GROUP BY ITEM_CODE, ITEM_SER) R
           JOIN BCS_ITEM B ON B.ITEM_CODE = R.ITEM_CODE
          ORDER BY R.ITEM_SER, B.DESCR, R.ITEM_CODE",
        [':p_site' => $site, ':p_m' => $month]
    ) ?: [];
    return array_map(function ($r) {
        $req = (float)eppPoNumText($r['REQ']);
        $stk = (float)eppPoNumText($r['STK']);
        return [
            'key'      => eppWoTrim($r['ITEM_CODE']) . '|' . eppWoTrim($r['ITEM_SER']),
            'itemCode' => eppWoTrim($r['ITEM_CODE']),
            'series'   => eppWoTrim($r['ITEM_SER']),
            'descr'    => eppWoTrim($r['DESCR']),
            'required' => eppWoQ3($req),
            'stock'    => eppWoQ3($stk),
            'order'    => eppWoQ3(max(0, $req - $stk)),
        ];
    }, $rows);
}

/** The page's data of a month: { month, monthText, plan, periods, rows, counts {F, S, RM} }. */
function eppPplView(string $site, string $month, ?array $plan): array
{
    $periods = eppMrpPeriods($site, $month);
    $c = multiRec(
        "SELECT (SELECT COUNT(1) FROM BCS_MRP_BATCH_PLAN WHERE SF_DATE = TO_DATE(:p_m, 'YYYYMM') AND SITE_CODE = :p_site AND BATCH_TYPE = 'F') AS F,
                (SELECT COUNT(1) FROM BCS_MRP_BATCH_PLAN WHERE SF_DATE = TO_DATE(:p_m, 'YYYYMM') AND SITE_CODE = :p_site AND BATCH_TYPE = 'S') AS S,
                (SELECT COUNT(DISTINCT ITEM_CODE) FROM BCS_MRP_RM_PLAN WHERE SF_DATE = TO_DATE(:p_m, 'YYYYMM') AND SITE_CODE = :p_site) AS RM
           FROM DUAL",
        [':p_m' => $month, ':p_site' => $site]
    )[0] ?? [];
    return [
        'month'     => $month,
        'monthText' => eppMrpMonthText($month),
        'plan'      => $plan,
        'periods'   => $periods,
        'rows'      => eppPplRows($site, $month, $periods, $plan),
        'counts'    => $plan ? ['F' => (int)($c['F'] ?? 0), 'S' => (int)($c['S'] ?? 0), 'RM' => (int)($c['RM'] ?? 0)] : ['F' => 0, 'S' => 0, 'RM' => 0],
    ];
}

/** Runs a PRODUCTION_PROC call ending in :o_res; -1 stops with $fail (rolled back). */
function eppPplProc(string $sql, array $binds, string $fail): void
{
    $out = eppPurPlsql($sql, $binds, [':o_res']);
    if (trim((string)$out[':o_res']) === '-1') {
        eppAdiFail($fail);
    }
}

/** A number of batches: 0.. with up to 3 decimals, '' when blank; null when invalid. */
function eppPplBatchNo($v): ?string
{
    $v = trim((string)($v ?? ''));
    if ($v === '') {
        return '';
    }
    return preg_match('/^\d{1,11}(\.\d{1,3})?$/', $v) ? $v : null;
}
