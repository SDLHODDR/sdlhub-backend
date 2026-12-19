<?php
/*
 * EPP > Sales > Masters > S4 Data (menu 275 edit_s4_data.php; the old copies have only the earlier s4_data.php /
 * s4_data_sv.php): per month (BCS_PERIOD of the EPP year) and the company's financial entity, each customer's closing
 * stock, target and credit note (in lakhs, as the S4 Data report prints them), with the report order (REP_SEQ) and a flag.
 *
 *   BCS_S4_DATA  ID (trigger), FIN_ENTITY, PRD_CODE (YYYYMM), CUST_CODE, STATE_CODE (the customer's), REP_SEQ (5,2),
 *                FLAG (10), CL_STOCK / TARGET / CR_NOTE (15,2, default 0), TOT_ORDER / TOT_DESP (rupees, default 0:
 *                sales orders, despatches and returns add to them, only when the month's row exists), CHG_ON / CHG_BY.
 *                SECD_SALE, SROS, SEC_TGT, REGN_LABEL: not used here (nor by the old page).
 *
 * As the old page: a month shows its customers and, to carry the list on, the previous month's (with their sequence
 * and flag); saving keeps a customer when any of its figures is above 0 and removes a saved one when all are 0. No task:
 * saved straight away.
 *
 * Not carried over: the previous month was the code - 1 (wrong in January); the picker listed every company's months;
 * a saved row with order / despatch totals is no longer removed when its figures are 0 (the totals would be lost).
 */

require_once __DIR__ . "/../item/itemCommon.php"; // eppItemAccess; eppTaskFlow (eppTaskSite, eppTaskExec)
require_once __DIR__ . "/../vendor/vendorCommon.php"; // eppVndSizes

const EPP_S4_PROC = 'edit_s4_data.php';
const EPP_S4_SCREEN = 'S4 Data';
const EPP_S4_FIGURES = ['clStock' => 'CL_STOCK', 'target' => 'TARGET', 'crNote' => 'CR_NOTE'];

function eppS4Access(string $empCode, bool $needEdit = false): string
{
    return eppItemAccess($empCode, EPP_S4_PROC, EPP_S4_SCREEN, null, $needEdit);
}

function eppS4T($v): string
{
    return trim(preg_replace('/\s+/u', ' ', (string)($v ?? '')));
}

/** [site, financial entity, EPP year], or stops. */
function eppS4Context(): array
{
    $site = eppTaskSite();
    $year = trim((string)($_SESSION['epp_context']['year'] ?? ''));
    if ($site === '' || $year === '') {
        apiResponse(false, "Please choose the EPP year and company first.", null, 400);
    }
    $fe = eppS4T(multiRec("SELECT FIN_ENTITY FROM BCS_SITE WHERE SITE_CODE = :p_site", [':p_site' => $site])[0]['FIN_ENTITY'] ?? '');
    if ($fe === '') {
        apiResponse(false, "{$site} has no financial entity.", null, 400);
    }
    return [$site, $fe, $year];
}

/** The EPP year's months: [{ value, label, from, to }], by date. */
function eppS4Periods(string $year): array
{
    return array_map(fn($r) => [
        'value' => eppS4T($r['CODE']),
        'label' => eppS4T($r['CODE']) . ' - ' . eppS4T($r['MON']),
        'from'  => eppS4T($r['FR']),
        'to'    => eppS4T($r['TO_D']),
    ], multiRec(
        "SELECT CODE, TO_CHAR(FR_DATE, 'Mon YYYY', 'NLS_DATE_LANGUAGE=ENGLISH') AS MON, TO_CHAR(FR_DATE, 'YYYY-MM-DD') AS FR,
                TO_CHAR(TO_DATE, 'YYYY-MM-DD') AS TO_D
           FROM BCS_PERIOD WHERE ACCT_PRD = :p_year ORDER BY FR_DATE",
        [':p_year' => $year]
    ) ?: []);
}

/** The month before $code (any year), or ''. */
function eppS4PrevPeriod(string $code): string
{
    return eppS4T(multiRec(
        "SELECT CODE FROM (SELECT P.CODE FROM BCS_PERIOD P
                             WHERE P.FR_DATE < (SELECT MIN(FR_DATE) FROM BCS_PERIOD WHERE CODE = :p_code)
                             ORDER BY P.FR_DATE DESC)
          WHERE ROWNUM = 1",
        [':p_code' => $code]
    )[0]['CODE'] ?? '');
}

/** "12.5" for a stored number; '' for null. */
function eppS4Num($v): string
{
    if ($v === null || trim((string)$v) === '') {
        return '';
    }
    $s = rtrim(rtrim(number_format((float)$v, 2, '.', ''), '0'), '.');
    return $s === '' || $s === '-0' ? '0' : $s;
}

/** Summary per month of the year: [{ code, period, customers, clStock, target, crNote, order, desp, changedOn / By / Key }]. */
function eppS4Summary(string $fe, array $periods): array
{
    if (!$periods) {
        return [];
    }
    $labels = array_column($periods, 'label', 'value');
    $b = [':p_fe' => $fe];
    foreach (array_keys($labels) as $i => $p) {
        $b[":p_p{$i}"] = $p;
    }
    $in = implode(', ', array_filter(array_keys($b), fn($k) => $k !== ':p_fe'));
    return array_map(fn($r) => [
        'code'       => eppS4T($r['PRD_CODE']),
        'period'     => $labels[eppS4T($r['PRD_CODE'])] ?? eppS4T($r['PRD_CODE']),
        'customers'  => (int)$r['N'],
        'clStock'    => eppS4Num($r['CL']),
        'target'     => eppS4Num($r['TG']),
        'crNote'     => eppS4Num($r['CR']),
        'order'      => eppS4Num((float)$r['ORD'] / 100000),
        'desp'       => eppS4Num((float)$r['DSP'] / 100000),
        'changedOn'  => eppS4T($r['CHG_TXT']),
        'changedBy'  => eppS4T($r['BY_NAME']),
        'changedKey' => eppS4T($r['CHG_KEY']),
    ], multiRec(
        "SELECT S.PRD_CODE, S.N, S.CL, S.TG, S.CR, S.ORD, S.DSP, TO_CHAR(S.CHG_ON, 'DD-Mon-YYYY HH:MI AM') AS CHG_TXT,
                TO_CHAR(S.CHG_ON, 'YYYYMMDDHH24MISS') AS CHG_KEY, NVL(GET_EMP_NAME(S.CHG_BY), S.CHG_BY) AS BY_NAME
           FROM (SELECT PRD_CODE, COUNT(*) AS N, SUM(CL_STOCK) AS CL, SUM(TARGET) AS TG, SUM(CR_NOTE) AS CR,
                        SUM(TOT_ORDER) AS ORD, SUM(TOT_DESP) AS DSP, MAX(CHG_ON) AS CHG_ON,
                        MAX(CHG_BY) KEEP (DENSE_RANK LAST ORDER BY CHG_ON NULLS FIRST) AS CHG_BY
                   FROM BCS_S4_DATA WHERE FIN_ENTITY = :p_fe AND PRD_CODE IN ({$in}) GROUP BY PRD_CODE) S
          ORDER BY S.PRD_CODE",
        $b
    ) ?: []);
}

/**
 * The month's sheet: its customers, then the previous month's not on it (carried: their sequence and flag, figures 0):
 * [{ custCode, custName, seq, flag, clStock, target, crNote, order, desp (lakhs), saved, carried }], by sequence.
 */
function eppS4Rows(string $fe, string $period): array
{
    $prev = eppS4PrevPeriod($period);
    $rows = [];
    foreach (multiRec(
        "SELECT X.CUST_CODE, X.REP_SEQ, X.FLAG, X.CL_STOCK, X.TARGET, X.CR_NOTE, X.TOT_ORDER, X.TOT_DESP, X.SAVED,
                NVL(C.CUST_NAME, X.CUST_CODE) AS CUST_NAME
           FROM (SELECT CUST_CODE, REP_SEQ, FLAG, CL_STOCK, TARGET, CR_NOTE, TOT_ORDER, TOT_DESP, 1 AS SAVED
                   FROM BCS_S4_DATA WHERE FIN_ENTITY = :p_fe AND PRD_CODE = :p_prd
                 UNION ALL
                 SELECT P.CUST_CODE, P.REP_SEQ, P.FLAG, 0, 0, 0, 0, 0, 0
                   FROM BCS_S4_DATA P WHERE P.FIN_ENTITY = :p_fe AND P.PRD_CODE = :p_prev
                    AND NOT EXISTS (SELECT 1 FROM BCS_S4_DATA S WHERE S.FIN_ENTITY = :p_fe AND S.PRD_CODE = :p_prd AND S.CUST_CODE = P.CUST_CODE)) X
           LEFT JOIN BCS_CUSTOMER C ON C.CUST_CODE = X.CUST_CODE
          ORDER BY X.REP_SEQ NULLS LAST, X.CUST_CODE",
        [':p_fe' => $fe, ':p_prd' => $period, ':p_prev' => $prev === '' ? '-' : $prev]
    ) ?: [] as $r) {
        $c = eppS4T($r['CUST_CODE']);
        $rows[$c] ??= [
            'custCode' => $c,
            'custName' => eppS4T($r['CUST_NAME']),
            'seq'      => eppS4Num($r['REP_SEQ']),
            'flag'     => eppS4Num($r['FLAG']),
            'clStock'  => eppS4Num($r['CL_STOCK'] ?? 0),
            'target'   => eppS4Num($r['TARGET'] ?? 0),
            'crNote'   => eppS4Num($r['CR_NOTE'] ?? 0),
            'order'    => eppS4Num((float)$r['TOT_ORDER'] / 100000),
            'desp'     => eppS4Num((float)$r['TOT_DESP'] / 100000),
            'saved'    => (int)$r['SAVED'] === 1,
            'carried'  => (int)$r['SAVED'] !== 1,
        ];
    }
    return array_values($rows);
}

/** Active customers matching $q, not in $skip: [{ value, label, name }], at most 50. */
function eppS4Customers(string $q, array $skip): array
{
    $q = mb_strtoupper(trim($q));
    $skip = array_flip($skip);
    $out = [];
    foreach (multiRec(
        "SELECT CUST_CODE, CUST_NAME FROM (
            SELECT CUST_CODE, CUST_NAME FROM BCS_CUSTOMER
             WHERE STATUS = 'A' AND (:p_q = '%%' OR UPPER(CUST_CODE) LIKE :p_q ESCAPE '\\' OR UPPER(CUST_NAME) LIKE :p_q ESCAPE '\\')
             ORDER BY CASE WHEN UPPER(CUST_CODE) = :p_code THEN 0 ELSE 1 END, CUST_NAME, CUST_CODE
         ) WHERE ROWNUM <= 80",
        [':p_q' => '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%', ':p_code' => $q]
    ) ?: [] as $r) {
        $c = eppS4T($r['CUST_CODE']);
        if (!isset($skip[$c]) && count($out) < 50) {
            $out[] = ['value' => $c, 'label' => $c . ' - ' . eppS4T($r['CUST_NAME']), 'name' => eppS4T($r['CUST_NAME'])];
        }
    }
    return $out;
}
