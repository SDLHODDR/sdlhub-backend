<?php
/*
 * EPP > Sales > Transaction > Change Dispatch Date / Change Order Date (old so_change_disp_date.php,
 * so_change_order_date.php + sales_order_sv.php ?updispdate / ?uporderdate). No task.
 *
 *   desp   a site's despatches (BCS_SO_DESPATCH) of the EPP year not authorized (CONFIRMED N) and without items (no
 *          BCS_DESPATCH_DETAILS); the ticked ones get the new date as DESP_DATE and EFF_DATE.
 *   order  a site's sale orders (BCS_SALES_ORDER) of the EPP year not authorized (CONFIRMED N); the ticked ones get the
 *          new date as ORDER_DATE.
 * The new date: today, or the year's last day once the year is over.
 *
 * As the old pages: the site is any of the user's sites (BCS_USER_SITE). Added: the date is worked out on the server
 * (the old pages posted it), and a record is only changed while it still qualifies (else nothing is changed).
 */

require_once __DIR__ . "/soCommon.php"; // eppItemAccess, eppPoYear, eppSoT, eppSoBy, eppVndUserSites

const EPP_CHD = [
    'desp' => [
        'proc'   => 'so_change_disp_date.php',
        'screen' => 'Change Dispatch Date',
        'noun'   => 'despatch(es)',
        'select' => "SELECT D.DESP_ID AS ID, D.SITE_CODE, TO_CHAR(D.DESP_DATE, 'YYYY-MM-DD') AS DT, D.SORD_NO AS SO, D.CUST_CODE, C.CUST_NAME
                       FROM BCS_SO_DESPATCH D
                       JOIN BCS_SALES_ORDER S ON S.SALE_ORDER = D.SORD_NO
                       JOIN BCS_CUSTOMER C ON C.CUST_CODE = D.CUST_CODE",
        'where'  => "D.SITE_CODE = :p_site AND NVL(D.CONFIRMED, 'N') = 'N'
                     AND D.DESP_DATE BETWEEN TO_DATE(:p_fr, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD')
                     AND NOT EXISTS (SELECT 1 FROM BCS_DESPATCH_DETAILS X WHERE X.DESP_ID = D.DESP_ID)",
        'order'  => "D.DESP_ID",
        'update' => "UPDATE BCS_SO_DESPATCH D
                        SET DESP_DATE = TO_DATE(:p_date, 'YYYY-MM-DD'), EFF_DATE = TO_DATE(:p_date, 'YYYY-MM-DD'), CHG_BY = :p_by, CHG_ON = SYSDATE
                      WHERE D.DESP_ID = :p_id AND ",
        'stale'  => "authorized, has items, or another site",
    ],
    'order' => [
        'proc'   => 'so_change_order_date.php',
        'screen' => 'Change Order Date',
        'noun'   => 'sale order(s)',
        'select' => "SELECT D.SALE_ORDER AS ID, D.SITE_CODE, TO_CHAR(D.ORDER_DATE, 'YYYY-MM-DD') AS DT, NULL AS SO, D.CUST_CODE, C.CUST_NAME
                       FROM BCS_SALES_ORDER D
                       JOIN BCS_CUSTOMER C ON C.CUST_CODE = D.CUST_CODE",
        'where'  => "D.SITE_CODE = :p_site AND NVL(D.CONFIRMED, 'N') = 'N'
                     AND D.ORDER_DATE BETWEEN TO_DATE(:p_fr, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD')",
        'order'  => "D.SALE_ORDER",
        'update' => "UPDATE BCS_SALES_ORDER D
                        SET ORDER_DATE = TO_DATE(:p_date, 'YYYY-MM-DD'), CHG_BY = :p_by, CHG_ON = SYSDATE
                      WHERE D.SALE_ORDER = :p_id AND ",
        'stale'  => "authorized or another site",
    ],
];

/** The kind's settings, or stops. */
function eppChdKind(string $kind): array
{
    if (!isset(EPP_CHD[$kind])) {
        apiResponse(false, "Unknown page.", null, 400);
    }
    return EPP_CHD[$kind];
}

function eppChdAccess(array $k, string $empCode, bool $needEdit = false): string
{
    return eppItemAccess($empCode, $k['proc'], $k['screen'], null, $needEdit);
}

/** The new date: today, kept inside the EPP year ('' when the year isn't chosen). */
function eppChdDate(): string
{
    [, $fr, $to] = eppPoYear();
    if ($fr === '' || $to === '') {
        return '';
    }
    $today = date('Y-m-d');
    return $today > $to ? $to : ($today < $fr ? $fr : $today);
}

/** The user's site or stops. */
function eppChdSite(string $empCode, string $site): string
{
    if ($site === '' || !in_array($site, array_column(eppVndUserSites($empCode), 'value'), true)) {
        apiResponse(false, "Please select one of your sites.", null, 400, ['site' => "Please select one of your sites."]);
    }
    return $site;
}

/** The site's records that can take the new date: [{id, site, date, saleOrder, custCode, custName}]. */
function eppChdRows(array $k, string $site): array
{
    [, $fr, $to] = eppPoYear();
    if ($fr === '' || $to === '') {
        return [];
    }
    return array_map(fn($r) => [
        'id'        => eppSoT($r['ID']),
        'site'      => eppSoT($r['SITE_CODE']),
        'date'      => (string)$r['DT'],
        'saleOrder' => eppSoT($r['SO']),
        'custCode'  => eppSoT($r['CUST_CODE']),
        'custName'  => eppSoT($r['CUST_NAME']),
    ], multiRec(
        $k['select'] . " WHERE " . $k['where'] . " ORDER BY " . $k['order'],
        [':p_site' => $site, ':p_fr' => $fr, ':p_to' => $to]
    ) ?: []);
}

/** Gives the ticked records the new date; returns how many changed. Nothing changes if one no longer qualifies. */
function eppChdUpdate(array $k, string $site, array $ids, string $empCode): int
{
    $ids = array_values(array_unique(array_filter(array_map(fn($x) => mb_strtoupper(trim((string)$x)), $ids))));
    if (!$ids) {
        apiResponse(false, "Please tick the {$k['noun']} to change.", null, 400);
    }
    $date = eppChdDate();
    if ($date === '') {
        apiResponse(false, "Please choose the EPP year first.", null, 400);
    }
    [, $fr, $to] = eppPoYear();
    $stale = [];
    foreach ($ids as $id) {
        $b = [':p_id' => $id, ':p_date' => $date, ':p_by' => eppSoBy($empCode), ':p_site' => $site, ':p_fr' => $fr, ':p_to' => $to];
        if (eppTaskExec($k['update'] . $k['where'], $b) < 1) {
            $stale[] = $id;
        }
    }
    if ($stale) {
        global $sql___func___con;
        oci_rollback($sql___func___con);
        apiResponse(false, implode(', ', $stale) . " can no longer be changed ({$k['stale']}). Please Get Data again. Nothing was changed.", null, 409);
    }
    return count($ids);
}
