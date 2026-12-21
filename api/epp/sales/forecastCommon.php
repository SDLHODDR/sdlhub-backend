<?php
/*
 * EPP > Sales > Transaction > Sales Forecast (menu 13 salesforecast.php, MNU_ID 27; old salesforecast.php /
 * salesforecast_sv.php). Task "sf" (PROG_URL salesforecast.php).
 *
 *   BCS_SALESFORECAST          TRAN_ID (utility_proc.get_tranId(site, year, 'SF')), TRAN_DATE (the 1st of the
 *                              transaction month), SITE_CODE, PRD_CODE (the forecast month, BCS_PERIOD.CODE), ITEM_SER,
 *                              CONFIRMED N not sent / T sent / Y authorized, DESCR "SALES FORECAST <ser>-<prd>",
 *                              TASK_ID, CHG_ON / CHG_BY, CONF_ON / CONF_BY. No key, no trigger.
 *   BCS_SALESFORECAST_DETAILS  TRAN_ID, ITEM_CODE, QUANTITY (14,3), REMARKS.
 *
 * Production Plan and MRP Calculation read the authorized (Y) forecasts of a month by TRAN_DATE.
 *
 * Flow, as the old page: save the header, enter the quantity of each item of the series (items without a confirmed
 * BOM can't take one), or upload a CSV (item code, quantity); Send For Authorization raises "sf". Authorizing sets Y,
 * rejecting N. Only a Not Sent forecast can be changed.
 *
 * Not carried over from the old page:
 * - its duplicate check compared the date with a "YYYYMM" text, so the same month + series + period could be saved
 *   twice: now checked;
 * - Save on an open forecast made another one: it now updates it (the series is fixed once it has items);
 * - Save Details dropped the quantities of items whose BOM isn't confirmed (their boxes were disabled): they are kept;
 * - Upload took items whose BOM isn't confirmed (lost on the next save), and wrote bad rows to BCS_SF_FAILED_DETAILS,
 *   which no page shows: it now takes only items that can be forecast, and lists the bad rows;
 * - an item with more than one BOM took any one of them: it can be forecast when one of its BOMs is confirmed;
 * - authorizing now records CONF_ON (it set CHG_ON).
 */

require_once __DIR__ . "/../purchase/poCommon.php"; // eppItemAccess, eppTaskFlow, eppPoYear, eppPoSite, eppPoOptions
require_once __DIR__ . "/../vendor/vendorCommon.php";

const EPP_SF_PROC = 'salesforecast.php';
const EPP_SF_SCREEN = 'Sales Forecast';
const EPP_SF_TASK = 'sf';
const EPP_SF_STATUS = ['N' => 'Not Sent', 'T' => 'Pending Authorization', 'Y' => 'Authorized'];

function eppSfAccess(string $empCode, bool $needEdit = false): string
{
    return eppItemAccess($empCode, EPP_SF_PROC, EPP_SF_SCREEN, EPP_SF_TASK, $needEdit);
}

function eppSfT($v): string
{
    return trim(preg_replace('/\s+/u', ' ', (string)($v ?? '')));
}

function eppSfBy(string $empCode): string
{
    return mb_substr(mb_strtoupper($empCode), 0, 10);
}

function eppSfStatus($v): string
{
    $s = strtoupper(trim((string)$v));
    return isset(EPP_SF_STATUS[$s]) ? $s : 'N';
}

/** The year's months (BCS_PERIOD): [{value: YYYYMM, label: Month-YYYY}] and periods [{value, label: DESCR}]. */
function eppSfPeriods(): array
{
    [$year] = eppPoYear();
    $rows = $year === '' ? [] : (multiRec(
        "SELECT CODE, DESCR, TO_CHAR(FR_DATE, 'fmMonth-YYYY', 'NLS_DATE_LANGUAGE=ENGLISH') AS MON FROM BCS_PERIOD
          WHERE ACCT_PRD = :p_yr ORDER BY CODE",
        [':p_yr' => $year]
    ) ?: []);
    return [
        'months'  => array_map(fn($r) => ['value' => eppSfT($r['CODE']), 'label' => eppSfT($r['MON'])], $rows),
        'periods' => array_map(fn($r) => ['value' => eppSfT($r['CODE']), 'label' => eppSfT($r['DESCR'])], $rows),
    ];
}

/** Sellable item series of the site: [{value, label}]. */
function eppSfSeries(string $site): array
{
    return eppPoOptions(
        "SELECT A.ITEM_SER AS V, A.ITEM_SER || ' - ' || A.DESCR AS D
           FROM BCS_ITEMSER A JOIN BCS_SITE_ITEMSER B ON B.ITEM_SER = A.ITEM_SER
          WHERE B.SITE_CODE = :p_site AND B.SELLABLE = 'Y' AND A.STATUS = 'A'
          ORDER BY 1",
        [':p_site' => $site]
    );
}

/** The site's forecasts (or one): [{tranId, month, monthText, period, series, status, statusText, items, changed...}]. */
function eppSfList(string $site, string $tranId = ''): array
{
    $b = [':p_site' => $site];
    $where = 'F.SITE_CODE = :p_site';
    if ($tranId !== '') {
        $where = 'F.TRAN_ID = :p_id';
        $b = [':p_id' => $tranId];
    }
    return array_map(function ($r) {
        $t = fn($k) => eppSfT($r[$k] ?? '');
        $status = eppSfStatus($r['CONFIRMED']);
        return [
            'tranId'     => $t('TRAN_ID'),
            'site'       => $t('SITE_CODE'),
            'month'      => $t('MON'),
            'monthText'  => $t('MON_TXT'),
            'period'     => $t('PRD_CODE'),
            'series'     => $t('ITEM_SER'),
            'seriesText' => $t('SER_DESC'),
            'descr'      => $t('DESCR'),
            'status'     => $status,
            'statusText' => EPP_SF_STATUS[$status],
            'items'      => (int)$r['ITEMS'],
            'changedOn'  => $t('CHG_TXT'),
            'changedBy'  => $t('BY_NAME'),
            'changedKey' => $t('CHG_KEY'),
            'confOn'     => $t('CONF_TXT'),
            'confBy'     => $t('CONF_NAME'),
        ];
    }, multiRec(
        "SELECT F.TRAN_ID, F.SITE_CODE, TO_CHAR(F.TRAN_DATE, 'YYYYMM') AS MON,
                TO_CHAR(F.TRAN_DATE, 'fmMonth-YYYY', 'NLS_DATE_LANGUAGE=ENGLISH') AS MON_TXT, F.PRD_CODE, F.ITEM_SER,
                (SELECT MAX(S.DESCR) FROM BCS_ITEMSER S WHERE S.ITEM_SER = F.ITEM_SER) AS SER_DESC, F.DESCR, F.CONFIRMED,
                (SELECT COUNT(1) FROM BCS_SALESFORECAST_DETAILS D WHERE D.TRAN_ID = F.TRAN_ID) AS ITEMS,
                TO_CHAR(F.CHG_ON, 'DD-Mon-YYYY HH:MI AM') AS CHG_TXT, TO_CHAR(F.CHG_ON, 'YYYYMMDDHH24MISS') AS CHG_KEY,
                NVL(GET_EMP_NAME(F.CHG_BY), F.CHG_BY) AS BY_NAME,
                TO_CHAR(F.CONF_ON, 'DD-Mon-YYYY HH:MI AM') AS CONF_TXT, NVL(GET_EMP_NAME(F.CONF_BY), F.CONF_BY) AS CONF_NAME
           FROM BCS_SALESFORECAST F
          WHERE {$where}
          ORDER BY F.TRAN_ID DESC",
        $b
    ) ?: []);
}

/**
 * The forecast's item rows: the series' active items at the site, plus any item with a quantity that no longer is;
 * a sent / authorized forecast only shows its items with a quantity.
 * [{itemCode, descr, unit, quantity, bom: Y confirmed | N not confirmed | '' none, canEdit}]
 */
function eppSfItems(array $sf): array
{
    $tranId = $sf['tranId'];
    $rows = multiRec(
        "SELECT X.ITEM_CODE, I.DESCR,
                NVL((SELECT MAX(U.UNIT) FROM BCS_SITE_ITEMS U WHERE U.ITEM_CODE = X.ITEM_CODE AND U.SITE_CODE = :p_site2), I.UNIT) AS UNIT,
                (SELECT TO_CHAR(SUM(D.QUANTITY), 'TM9', 'NLS_NUMERIC_CHARACTERS=''.,''') FROM BCS_SALESFORECAST_DETAILS D
                  WHERE D.TRAN_ID = :p_id AND D.ITEM_CODE = X.ITEM_CODE) AS QTY,
                (SELECT MAX(CASE WHEN B.CONFIRMED = 'Y' THEN 'Y' ELSE 'N' END) FROM BCS_BOM B WHERE B.ITEM_CODE = X.ITEM_CODE) AS BOM
           FROM (SELECT S.ITEM_CODE FROM BCS_SITE_ITEMS S JOIN BCS_ITEM A ON A.ITEM_CODE = S.ITEM_CODE
                  WHERE S.ITEM_SER = :p_ser AND S.SITE_CODE = :p_site AND A.STATUS = 'A'
                 UNION
                 SELECT D.ITEM_CODE FROM BCS_SALESFORECAST_DETAILS D WHERE D.TRAN_ID = :p_id2) X
           JOIN BCS_ITEM I ON I.ITEM_CODE = X.ITEM_CODE
          ORDER BY I.DESCR, X.ITEM_CODE",
        [':p_id' => $tranId, ':p_site2' => $sf['site'], ':p_ser' => $sf['series'], ':p_site' => $sf['site'], ':p_id2' => $tranId]
    ) ?: [];
    $out = [];
    foreach ($rows as $r) {
        $qty = eppPoNumText($r['QTY'] ?? '');
        if ($sf['status'] !== 'N' && !((float)$qty > 0)) {
            continue;
        }
        $bom = eppSfT($r['BOM']);
        $out[] = [
            'itemCode' => eppSfT($r['ITEM_CODE']),
            'descr'    => eppSfT($r['DESCR']),
            'unit'     => eppSfT($r['UNIT']),
            'quantity' => $qty,
            'bom'      => $bom,
            'canEdit'  => $bom === 'Y',
        ];
    }
    return $out;
}

/** One forecast for the page: {forecast, items} or null. */
function eppSfLoad(string $tranId): ?array
{
    $tranId = mb_strtoupper(trim($tranId));
    if ($tranId === '' || mb_strlen($tranId) > 10) {
        return null;
    }
    $sf = eppSfList('', $tranId)[0] ?? null;
    return $sf ? ['forecast' => $sf, 'items' => eppSfItems($sf)] : null;
}

/** The forecast of the chosen company, Not Sent and locked, or stops (409 with the forecast when it isn't Not Sent). */
function eppSfEditable(string $tranId, string $site): array
{
    $one = eppSfLoad($tranId);
    if (!$one || $one['forecast']['site'] !== $site) {
        apiResponse(false, "This sales forecast wasn't found for the chosen company.", null, 404);
    }
    $b = [':p_id' => $one['forecast']['tranId']];
    eppTaskExec("UPDATE BCS_SALESFORECAST SET TRAN_ID = TRAN_ID WHERE TRAN_ID = :p_id", $b);
    $status = eppSfStatus(multiRec("SELECT CONFIRMED FROM BCS_SALESFORECAST WHERE TRAN_ID = :p_id", $b)[0]['CONFIRMED'] ?? '');
    if ($status !== 'N') {
        global $sql___func___con;
        oci_rollback($sql___func___con);
        apiResponse(false, "This sales forecast is " . EPP_SF_STATUS[$status] . " and can't be changed.", eppSfLoad($tranId), 409);
    }
    return $one;
}

/** Whole quantity text above 0 → int, else 0. */
function eppSfQty($v): int
{
    $v = trim((string)$v);
    return preg_match('/^\d{1,11}$/', $v) ? (int)$v : 0;
}

/** Replaces the item's quantity (0 removes it). Doesn't commit. */
function eppSfSetQty(string $tranId, string $item, int $qty): void
{
    $b = [':p_id' => $tranId, ':p_item' => $item];
    eppTaskExec("DELETE FROM BCS_SALESFORECAST_DETAILS WHERE TRAN_ID = :p_id AND ITEM_CODE = :p_item", $b);
    if ($qty > 0) {
        $b = [':p_id' => $tranId, ':p_item' => $item, ':p_qty' => (string)$qty];
        eppTaskExec(
            "INSERT INTO BCS_SALESFORECAST_DETAILS (TRAN_ID, ITEM_CODE, QUANTITY) VALUES (:p_id, :p_item, TO_NUMBER(:p_qty))",
            $b
        );
    }
}

/* ---------- the "sf" task (tasks/decideEppTask.php) ---------- */

/** Stops unless the forecast is pending authorization and of the chosen company. */
function eppSfCheckDecide(string $tranId): void
{
    $sf = eppSfList('', mb_strtoupper(trim($tranId)))[0] ?? null;
    if (!$sf) {
        apiResponse(false, "This sales forecast no longer exists.", null, 404);
    }
    if ($sf['status'] !== 'T') {
        apiResponse(false, "This sales forecast is {$sf['statusText']}, not pending authorization.", null, 409);
    }
    if ($sf['site'] !== eppTaskSite()) {
        apiResponse(false, "This sales forecast belongs to {$sf['site']}. Please choose that company to authorize it.", null, 400);
    }
}

/** Authorize ('C'): Y, CONF_ON / CONF_BY. Reject ('X'): back to Not Sent. Runs inside the caller's transaction. */
function eppSfDecided(string $tranId, string $decision, string $empCode): void
{
    $b = [':p_id' => mb_strtoupper(trim($tranId))];
    if ($decision === 'C') {
        $b[':p_by'] = eppSfBy($empCode);
        $sql = "UPDATE BCS_SALESFORECAST SET CONFIRMED = 'Y', CONF_ON = SYSDATE, CONF_BY = :p_by WHERE TRAN_ID = :p_id AND CONFIRMED = 'T'";
    } else {
        $sql = "UPDATE BCS_SALESFORECAST SET CONFIRMED = 'N' WHERE TRAN_ID = :p_id AND CONFIRMED = 'T'";
    }
    if (eppTaskExec($sql, $b) !== 1) {
        global $sql___func___con;
        oci_rollback($sql___func___con);
        apiResponse(false, "This sales forecast isn't pending authorization any more. Please reload.", null, 409);
    }
}
