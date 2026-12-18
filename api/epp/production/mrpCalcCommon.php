<?php
/*
 * EPP > Production > Transaction > MRP Calculation (old mrp_calc.php / mrp_calc_sv.php, report mrp_calculation): material
 * requirement planning of a month from the confirmed sales forecast.
 *
 *   BCS_SF_CALC             one per site and month (ID trigger): TRAN_DATE (the month's 1st), DESCR "YYYYMM - YYYYMM+2",
 *                           PRD_CODE_FROM / PRD_CODE_TO, CHG_ON / CHG_BY, CONFIRMED N, COUNT_STOCK Y.
 *   BCS_SF_CALC_DET         the filling plan (SFCAL_ID): ITEM_SER, ITEM_CODE, BOM_CODE, FP_QTY, QUANTITY (WO planned).
 *   BCS_SF_CALC_BATCH_PLAN  the batches per level (SFCALC_ID, BATCH_TYPE 1 = the filling plan, 2.. = Level 1..).
 *   BCS_SF_CALC_RM_PLAN     the materials (ITEM_SER RM / PM).
 *
 * Flow, as the old page: the month's confirmed forecast items (1TRA000%) with the opening stock, the forecast per period
 * (MRP_PERIOD periods) and the BOM; Calculate Plan saves the filling plan (rows with a filling plan quantity and WO planned)
 * and queues the database jobs CAL_PROD_MRP_PLAN_JOB (one per item, level 2) and CAL_PROD_MRP_PLAN_UPD, which fill the
 * levels and the materials. A level's Calculate saves its WO planned and queues the next level the same way.
 *
 * Changed from the old page:
 * - "Norms of Stock (Days)" is the site item's MIN_STK_DAY (the old page showed a random 15..90 and used it in Req Order Qty);
 * - the forecast quantities are of confirmed forecasts only (the item list already was);
 * - the saved BOM of the filling plan shows (the old page always showed the base BOM);
 * - a level row with no WO planned saved suggests ceil(required / batch qty) (the old page left it empty);
 * - a level's BOM is shown, not chosen (the old page's choice was overwritten by a hidden field);
 * - Calculate is refused while this month's jobs are still queued; the status counts only this calculation's jobs;
 * - the RM / PM "Order Qty" input (never saved, always 0) isn't shown.
 */

require_once __DIR__ . "/workOrderCommon.php"; // eppItemAccess, eppTaskExec, eppAdi*, eppWo* helpers

const EPP_MRP_PROC = 'mrp_calc.php';
const EPP_MRP_SCREEN = 'MRP Calculation';
const EPP_MRP_SERIES = ['RM', 'PM'];

function eppMrpAccess(string $empCode, bool $needEdit = false): string
{
    return eppItemAccess($empCode, EPP_MRP_PROC, EPP_MRP_SCREEN, null, $needEdit);
}

/** The year's months: [{value YYYYMM, label "November-2026"}]. */
function eppMrpMonths(string $year): array
{
    return array_map(fn($r) => ['value' => $r['M'], 'label' => $r['L']], multiRec(
        "SELECT TO_CHAR(FR_DATE, 'YYYYMM') AS M, INITCAP(TRIM(TO_CHAR(FR_DATE, 'Month'))) || '-' || TO_CHAR(FR_DATE, 'YYYY') AS L
           FROM BCS_PERIOD WHERE ACCT_PRD = :p_yr ORDER BY CODE",
        [':p_yr' => $year]
    ) ?: []);
}

function eppMrpMonthText(string $m): string
{
    $d = DateTime::createFromFormat('!Ym', $m);
    return $d ? $d->format('F-Y') : $m;
}

/** The site's calculations of the year: [{value ID, label}]. */
function eppMrpList(string $site, string $fr, string $to): array
{
    return array_map(fn($r) => ['value' => eppPoNumText($r['ID']), 'label' => eppWoTrim($r['DESCR']) ?: $r['M']], multiRec(
        "SELECT ID, DESCR, TO_CHAR(TRAN_DATE, 'YYYYMM') AS M FROM BCS_SF_CALC
          WHERE SITE_CODE = :p_site AND TRAN_DATE BETWEEN TO_DATE(:p_fr, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD')
          ORDER BY TRAN_DATE DESC, ID DESC",
        [':p_site' => $site, ':p_fr' => $fr, ':p_to' => $to]
    ) ?: []);
}

/** A calculation of the site, by ID or month (the latest): {id, month, descr} or null. */
function eppMrpCalc(string $site, string $id = '', string $month = ''): ?array
{
    if ($id === '' && $month === '') {
        return null;
    }
    $r = multiRec(
        "SELECT * FROM (SELECT ID, DESCR, TO_CHAR(TRAN_DATE, 'YYYYMM') AS M FROM BCS_SF_CALC
          WHERE SITE_CODE = :p_site AND " . ($id !== '' ? "ID = " . eppItemNumSql(':p_k') : "TRAN_DATE = TO_DATE(:p_k, 'YYYYMM')") . "
          ORDER BY ID DESC) WHERE ROWNUM = 1",
        [':p_site' => $site, ':p_k' => $id !== '' ? $id : $month]
    )[0] ?? null;
    return $r ? ['id' => eppPoNumText($r['ID']), 'month' => $r['M'], 'descr' => eppWoTrim($r['DESCR'])] : null;
}

/** The forecast periods shown, as the old page: the confirmed forecast's, padded or cut to the MRP_PERIOD parameter. */
function eppMrpPeriods(string $site, string $month): array
{
    $prd = array_map(fn($r) => eppWoTrim($r['PRD_CODE']), multiRec(
        "SELECT DISTINCT PRD_CODE FROM BCS_SALESFORECAST
          WHERE TRAN_DATE = TO_DATE(:p_m, 'YYYYMM') AND SITE_CODE = :p_site AND CONFIRMED = 'Y' ORDER BY 1",
        [':p_m' => $month, ':p_site' => $site]
    ) ?: []);
    $n = trim((string)(multiRec(
        "SELECT VALUE FROM BCS_SYS_PARAMS WHERE KEY = 'MRP_PERIOD' AND SITE_CODE = :p_site",
        [':p_site' => $site]
    )[0]['VALUE'] ?? ''));
    if (!ctype_digit($n)) {
        return $prd;
    }
    $n = (int)$n;
    $cnt = count($prd);
    if ($cnt < $n) {
        for ($j = $cnt; $j <= $n; $j++) {
            $code = multiRec(
                "SELECT CODE FROM (SELECT CODE FROM BCS_PERIOD
                  WHERE ADD_MONTHS(TO_DATE(:p_m, 'YYYYMM'), :p_j) BETWEEN FR_DATE AND TO_DATE ORDER BY CODE) WHERE ROWNUM = 1",
                [':p_m' => $month, ':p_j' => $j]
            )[0]['CODE'] ?? '';
            if (eppWoTrim($code) !== '') {
                $prd[] = eppWoTrim($code);
            }
        }
    } elseif ($cnt > $n) {
        $prd = array_slice($prd, 0, $n);
    }
    return array_values(array_unique($prd));
}

/** The items the filling plan may have: the month's confirmed forecast items (1TRA000%): [[ITEM_CODE, ITEM_SER]]. */
function eppMrpItemSql(): string
{
    return "SELECT DISTINCT DET.ITEM_CODE, SF.ITEM_SER
              FROM BCS_SALESFORECAST_DETAILS DET JOIN BCS_SALESFORECAST SF ON SF.TRAN_ID = DET.TRAN_ID
             WHERE SF.TRAN_DATE = TO_DATE(:p_m, 'YYYYMM') AND SF.SITE_CODE = :p_site AND SF.CONFIRMED = 'Y'
               AND DET.ITEM_CODE LIKE '1TRA000%'";
}

/** The active BOMs of the items: {item: [{value, label, base, maxBatch}]}. */
function eppMrpBoms(string $site, string $month): array
{
    $out = [];
    foreach (multiRec(
        "SELECT B.ITEM_CODE, B.BOM_CODE, B.DESCR, B.BASE, " . eppWoNum('B.MAX_BATCH_QTY') . " AS MB
           FROM BCS_BOM B WHERE B.ACTIVE = 'Y' AND B.ITEM_CODE IN (SELECT ITEM_CODE FROM (" . eppMrpItemSql() . "))
          ORDER BY B.ITEM_CODE, B.BOM_CODE",
        [':p_m' => $month, ':p_site' => $site]
    ) ?: [] as $r) {
        $out[eppWoTrim($r['ITEM_CODE'])][] = [
            'value'    => eppWoTrim($r['BOM_CODE']),
            'label'    => eppWoTrim($r['BOM_CODE']) . ' - ' . eppWoTrim($r['DESCR']),
            'base'     => eppWoTrim($r['BASE']) === 'Y',
            'maxBatch' => eppPoNumText($r['MB']),
        ];
    }
    return $out;
}

/** The filling plan of a month: [{itemCode, descr, series, seriesText, unit, stock, qty{period}, total, required, boms, bomCode, fpQty, batches}]. */
function eppMrpPlan(string $site, string $month, array $periods, ?array $calc): array
{
    $b = [':p_m' => $month, ':p_site' => $site];
    $items = multiRec(
        "SELECT I.ITEM_CODE, I.ITEM_SER, S.DESCR AS SER_DESCR, B.DESCR, SI.UNIT,
                " . eppWoNum("NVL(PRODUCTION_PROC.GET_ITEM_STOCK(TO_DATE(:p_m, 'YYYYMM') - 1, I.ITEM_CODE, :p_site, SI.LOC_CODE_APRV), 0)") . " AS STK
           FROM (" . eppMrpItemSql() . ") I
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
            AND DET.ITEM_CODE LIKE '1TRA000%'
          GROUP BY DET.ITEM_CODE, SF.PRD_CODE",
        $b
    ) ?: [] as $r) {
        $qty[eppWoTrim($r['ITEM_CODE'])][eppWoTrim($r['PRD_CODE'])] = (float)eppPoNumText($r['Q']);
    }
    $saved = [];
    if ($calc) {
        foreach (multiRec(
            "SELECT ITEM_CODE, BOM_CODE, " . eppWoNum('QUANTITY') . " AS Q, " . eppWoNum('FP_QTY') . " AS FP
               FROM BCS_SF_CALC_DET WHERE SFCAL_ID = " . eppItemNumSql(':p_id'),
            [':p_id' => $calc['id']]
        ) ?: [] as $r) {
            $saved[eppWoTrim($r['ITEM_CODE'])] = $r;
        }
    }
    $boms = eppMrpBoms($site, $month);
    $num = fn($v) => rtrim(rtrim(number_format($v, 3, '.', ''), '0'), '.');

    $rows = [];
    foreach ($items as $it) {
        $code = eppWoTrim($it['ITEM_CODE']);
        $stock = (float)eppPoNumText($it['STK']);
        $per = [];
        $total = 0.0;
        foreach ($periods as $p) {
            $q = $qty[$code][$p] ?? null;
            $per[$p] = $q === null ? '' : $num($q);
            $total += $q ?? 0;
        }
        $required = $total - $stock;
        $opts = $boms[$code] ?? [];
        $base = null;
        foreach ($opts as $o) {
            if ($o['base']) {
                $base = $o;
            }
        }
        $s = $saved[$code] ?? null;
        $bomCode = $s ? eppWoTrim($s['BOM_CODE']) : ($base['value'] ?? '');
        $batches = '';
        if ($s) {
            $batches = eppPoNumText($s['Q']);
        } elseif (!$saved && $required > 0) {
            $max = (float)($base['maxBatch'] ?? 0);
            $batches = (string)ceil($required / ($max > 0 ? $max : 1));
        }
        $rows[] = [
            'itemCode'   => $code,
            'descr'      => eppWoTrim($it['DESCR']),
            'series'     => eppWoTrim($it['ITEM_SER']),
            'seriesText' => eppWoTrim($it['SER_DESCR']),
            'unit'       => eppWoTrim($it['UNIT']),
            'stock'      => $num($stock),
            'qty'        => $per,
            'total'      => $num($total),
            'required'   => $num($required),
            'boms'       => array_map(fn($o) => ['value' => $o['value'], 'label' => $o['label'], 'maxBatch' => $o['maxBatch'] !== '' ? $o['maxBatch'] : '1'], $opts),
            'bomCode'    => $bomCode,
            'fpQty'      => $s ? eppPoNumText($s['FP']) : '',
            'batches'    => $batches,
        ];
    }
    return $rows;
}

/** The levels the jobs made (BATCH_TYPE 2.. shown as Level 1..): [2, 3, ...]. */
function eppMrpLevels(string $calcId): array
{
    return array_map(fn($r) => (int)$r['T'], multiRec(
        "SELECT DISTINCT BATCH_TYPE AS T FROM BCS_SF_CALC_BATCH_PLAN WHERE SFCALC_ID = " . eppItemNumSql(':p_id') . " AND BATCH_TYPE > 1 ORDER BY 1",
        [':p_id' => $calcId]
    ) ?: []);
}

/** A level's rows: [{key, itemCode, descr, series, unit, stock, inProgress, notInProgress, bomCode, bomText, maxBatch, batchQty, required, reqWo, batches}]. */
function eppMrpLevel(string $site, string $calcId, int $level): array
{
    $rows = multiRec(
        "SELECT P.ITEM_CODE, P.BOM_CODE, I.DESCR, SI.ITEM_SER, SI.UNIT, BM.DESCR AS BOM_DESCR,
                " . eppWoNum('BM.MAX_BATCH_QTY') . " AS MB,
                " . eppWoNum('(SELECT MAX(X.BATCH_QTY) FROM BCS_BOM X WHERE X.ITEM_CODE = P.ITEM_CODE AND X.BOM_CODE = P.BOM_CODE AND X.SITE_CODE = :p_site)') . " AS BQ,
                " . eppWoNum('SUM(P.REQ_QTY)') . " AS REQ, " . eppWoNum('SUM(P.NOOF_BTCH)') . " AS NB,
                " . eppWoNum('SUM(P.ACT_WO)') . " AS AW, COUNT(P.ACT_WO) AS AWN,
                " . eppWoNum('NVL(PRODUCTION_PROC.GET_ITEM_STOCK(SYSDATE, P.ITEM_CODE, :p_site, SI.LOC_CODE_APRV), 0)') . " AS STK,
                " . eppWoNum('NVL(PRODUCTION_PROC.GET_WO_ITEM_INPROG(P.ITEM_CODE, :p_site), 0)') . " AS INP,
                " . eppWoNum('NVL(PRODUCTION_PROC.GET_WO_ITEM_OPEN(P.ITEM_CODE, :p_site), 0)') . " AS OPN
           FROM BCS_SF_CALC_BATCH_PLAN P
           LEFT JOIN BCS_ITEM I ON I.ITEM_CODE = P.ITEM_CODE
           LEFT JOIN BCS_SITE_ITEMS SI ON SI.ITEM_CODE = P.ITEM_CODE AND SI.SITE_CODE = :p_site
           LEFT JOIN BCS_BOM BM ON BM.BOM_CODE = P.BOM_CODE
          WHERE P.SFCALC_ID = " . eppItemNumSql(':p_id') . " AND P.BATCH_TYPE = :p_lvl
          GROUP BY P.ITEM_CODE, P.BOM_CODE, I.DESCR, SI.ITEM_SER, SI.UNIT, SI.LOC_CODE_APRV, BM.DESCR, BM.MAX_BATCH_QTY
          ORDER BY I.DESCR, P.ITEM_CODE, P.BOM_CODE",
        [':p_site' => $site, ':p_id' => $calcId, ':p_lvl' => $level]
    ) ?: [];
    return array_map(function ($r) {
        $bq = eppPoNumText($r['BQ']);
        $req = (float)eppPoNumText($r['REQ']);
        $batches = (int)$r['AWN'] > 0 ? eppPoNumText($r['AW']) : ((float)$bq > 0 ? (string)ceil($req / (float)$bq) : '');
        $item = eppWoTrim($r['ITEM_CODE']);
        $bom = eppWoTrim($r['BOM_CODE']);
        return [
            'key'           => $item . '|' . $bom,
            'itemCode'      => $item,
            'descr'         => eppWoTrim($r['DESCR']),
            'series'        => eppWoTrim($r['ITEM_SER']),
            'unit'          => eppWoTrim($r['UNIT']),
            'stock'         => eppWoQ3($r['STK']),
            'inProgress'    => eppWoQ3($r['INP']),
            'notInProgress' => eppWoQ3($r['OPN']),
            'bomCode'       => $bom,
            'bomText'       => $bom . (eppWoTrim($r['BOM_DESCR']) !== '' ? ' - ' . eppWoTrim($r['BOM_DESCR']) : ''),
            'maxBatch'      => eppWoQ3($r['MB']),
            'batchQty'      => $bq,
            'required'      => eppWoQ3($r['REQ']),
            'reqWo'         => eppPoNumText($r['NB']),
            'batches'       => $batches,
        ];
    }, $rows);
}

/** RM or PM of a calculation: [{itemCode, descr, itemType, itemTypeText, unit, required, stock, leadTime, normDays, reqOrder}]. */
function eppMrpMaterials(string $site, string $calcId, string $ser): array
{
    $rows = multiRec(
        "SELECT R.ITEM_CODE, I.DESCR, SI.ITEM_TYPE, T.DESCR AS TYPE_DESCR, SI.UNIT,
                " . eppWoNum('R.REQ_QTY') . " AS REQ, " . eppWoNum('SI.PUR_LEAD_TIME') . " AS LT, " . eppWoNum('SI.MIN_STK_DAY') . " AS SD,
                " . eppWoNum('NVL(PRODUCTION_PROC.GET_ITEM_STOCK(SYSDATE, R.ITEM_CODE, :p_site, SI.LOC_CODE_APRV), 0)') . " AS STK
           FROM (SELECT ITEM_CODE, SUM(REQ_QTY) AS REQ_QTY FROM BCS_SF_CALC_RM_PLAN
                  WHERE SFCALC_ID = " . eppItemNumSql(':p_id') . " AND ITEM_SER = :p_ser GROUP BY ITEM_CODE) R
           JOIN BCS_ITEM I ON I.ITEM_CODE = R.ITEM_CODE
           JOIN BCS_SITE_ITEMS SI ON SI.ITEM_CODE = R.ITEM_CODE AND SI.SITE_CODE = :p_site
           LEFT JOIN BCS_ITEM_TYPE T ON T.ITEM_TYPE = SI.ITEM_TYPE
          ORDER BY I.DESCR, R.ITEM_CODE",
        [':p_site' => $site, ':p_id' => $calcId, ':p_ser' => $ser]
    ) ?: [];
    return array_map(function ($r) {
        $req = (float)eppPoNumText($r['REQ']);
        $stk = (float)eppPoNumText($r['STK']);
        $days = (float)eppPoNumText($r['SD']);
        return [
            'itemCode'     => eppWoTrim($r['ITEM_CODE']),
            'descr'        => eppWoTrim($r['DESCR']),
            'itemType'     => eppWoTrim($r['ITEM_TYPE']),
            'itemTypeText' => eppWoTrim($r['TYPE_DESCR']) ?: eppWoTrim($r['ITEM_TYPE']),
            'unit'         => eppWoTrim($r['UNIT']),
            'required'     => eppWoQ3($req),
            'stock'        => eppWoQ3($stk),
            'leadTime'     => eppPoNumText($r['LT']),
            'normDays'     => eppPoNumText($r['SD']),
            'reqOrder'     => eppWoQ3($req * $days / 30 + $req - $stk),
        ];
    }, $rows);
}

/** The marker in a job's text, so the status counts only this calculation's jobs. */
function eppMrpTag(string $calcId): string
{
    return "/* mrp {$calcId} */";
}

/** This calculation's queued jobs: {pending, failed}. */
function eppMrpJobs(string $calcId): array
{
    $r = multiRec(
        "SELECT COUNT(1) AS N, COUNT(FAILURES) AS F FROM USER_JOBS
          WHERE LOWER(WHAT) LIKE '%cal_prod_mrp_plan%' AND INSTR(WHAT, :p_tag) > 0",
        [':p_tag' => eppMrpTag($calcId)]
    )[0] ?? ['N' => 0, 'F' => 0];
    return ['pending' => (int)$r['N'], 'failed' => (int)$r['F']];
}

/** Queues a job, as the old page: BEGIN <proc>('arg', ...); COMMIT; END; run $delay seconds after the commit. */
function eppMrpQueue(string $calcId, string $proc, array $args, int $delay): void
{
    $q = fn($v) => "'" . str_replace("'", "''", (string)$v) . "'";
    $b = [
        ':p_what' => "BEGIN " . eppMrpTag($calcId) . " {$proc}(" . implode(', ', array_map($q, $args)) . "); COMMIT; END;",
        ':p_secs' => $delay,
        ':o_job'  => '',
    ];
    eppTaskExec("BEGIN DBMS_JOB.SUBMIT(:o_job, :p_what, SYSDATE + :p_secs / 86400, NULL); END;", $b, [':o_job']);
}

/** The month's 1st as the old page passed it to the jobs (DD-Mon-YYYY). */
function eppMrpJobDate(string $month): string
{
    return DateTime::createFromFormat('!Ym', $month)->format('d-M-Y');
}

/** The page's data for a calculation (or a month not calculated yet). */
function eppMrpView(string $site, string $month, ?array $calc): array
{
    $periods = eppMrpPeriods($site, $month);
    return [
        'month'     => $month,
        'monthText' => eppMrpMonthText($month),
        'calc'      => $calc,
        'periods'   => $periods,
        'plan'      => eppMrpPlan($site, $month, $periods, $calc),
        'levels'    => $calc ? eppMrpLevels($calc['id']) : [],
        'jobs'      => $calc ? eppMrpJobs($calc['id']) : ['pending' => 0, 'failed' => 0],
    ];
}

/** A whole number 0.. of up to 14 digits, or '' when blank; null when invalid. */
function eppMrpInt($v): ?string
{
    $v = trim((string)($v ?? ''));
    if ($v === '') {
        return '';
    }
    return preg_match('/^\d{1,14}$/', $v) ? (string)(int)$v : null;
}
