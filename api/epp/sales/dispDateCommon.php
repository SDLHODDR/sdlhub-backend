<?php
/*
 * EPP > Sales > Transaction > Change Dispatch Date (old so_change_disp_date.php + sales_order_sv.php ?updispdate).
 * Lists a site's despatches (BCS_SO_DESPATCH) of the EPP year that are not authorized (CONFIRMED N) and have no items
 * yet (no BCS_DESPATCH_DETAILS); the ticked ones get today's date (the year's last day once the year is over) as
 * DESP_DATE and EFF_DATE. No task.
 *
 * As the old page: the site is any of the user's sites (BCS_USER_SITE). Added: the date is worked out on the server
 * (the old page posted it), and a despatch is only changed while it still qualifies (not authorized, no items, the site).
 */

require_once __DIR__ . "/soCommon.php"; // eppItemAccess, eppPoYear, eppSoT, eppSoBy, eppVndUserSites

const EPP_CDD_PROC = 'so_change_disp_date.php';
const EPP_CDD_SCREEN = 'Change Dispatch Date';

function eppCddAccess(string $empCode, bool $needEdit = false): string
{
    return eppItemAccess($empCode, EPP_CDD_PROC, EPP_CDD_SCREEN, null, $needEdit);
}

/** The new date: today, kept inside the EPP year ('' when the year isn't chosen). */
function eppCddDate(): string
{
    [, $fr, $to] = eppPoYear();
    if ($fr === '' || $to === '') {
        return '';
    }
    $today = date('Y-m-d');
    return $today > $to ? $to : ($today < $fr ? $fr : $today);
}

/** The user's site or stops. */
function eppCddSite(string $empCode, string $site): string
{
    if ($site === '' || !in_array($site, array_column(eppVndUserSites($empCode), 'value'), true)) {
        apiResponse(false, "Please select one of your sites.", null, 400, ['site' => "Please select one of your sites."]);
    }
    return $site;
}

/** The WHERE for a despatch that can take the new date. */
const EPP_CDD_WHERE = "D.SITE_CODE = :p_site AND NVL(D.CONFIRMED, 'N') = 'N'
            AND D.DESP_DATE BETWEEN TO_DATE(:p_fr, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD')
            AND NOT EXISTS (SELECT 1 FROM BCS_DESPATCH_DETAILS X WHERE X.DESP_ID = D.DESP_ID)";

/** The site's despatches without items: [{despId, site, date, saleOrder, custCode, custName}]. */
function eppCddRows(string $site): array
{
    [, $fr, $to] = eppPoYear();
    if ($fr === '' || $to === '') {
        return [];
    }
    return array_map(fn($r) => [
        'despId'    => eppSoT($r['DESP_ID']),
        'site'      => eppSoT($r['SITE_CODE']),
        'date'      => (string)$r['DT'],
        'saleOrder' => eppSoT($r['SORD_NO']),
        'custCode'  => eppSoT($r['CUST_CODE']),
        'custName'  => eppSoT($r['CUST_NAME']),
    ], multiRec(
        "SELECT D.DESP_ID, D.SITE_CODE, TO_CHAR(D.DESP_DATE, 'YYYY-MM-DD') AS DT, D.SORD_NO, D.CUST_CODE, C.CUST_NAME
           FROM BCS_SO_DESPATCH D
           JOIN BCS_SALES_ORDER S ON S.SALE_ORDER = D.SORD_NO
           JOIN BCS_CUSTOMER C ON C.CUST_CODE = D.CUST_CODE
          WHERE " . EPP_CDD_WHERE . "
          ORDER BY D.DESP_ID",
        [':p_site' => $site, ':p_fr' => $fr, ':p_to' => $to]
    ) ?: []);
}

/** Gives the ticked despatches the new date; returns how many changed. */
function eppCddUpdate(string $site, array $ids, string $empCode): int
{
    $ids = array_values(array_unique(array_filter(array_map(fn($x) => mb_strtoupper(trim((string)$x)), $ids))));
    if (!$ids) {
        apiResponse(false, "Please tick the despatches to change.", null, 400);
    }
    $date = eppCddDate();
    if ($date === '') {
        apiResponse(false, "Please choose the EPP year first.", null, 400);
    }
    [, $fr, $to] = eppPoYear();
    $done = 0;
    $stale = [];
    foreach ($ids as $id) {
        $b = [':p_id' => $id, ':p_date' => $date, ':p_by' => eppSoBy($empCode), ':p_site' => $site, ':p_fr' => $fr, ':p_to' => $to];
        $n = eppTaskExec(
            "UPDATE BCS_SO_DESPATCH D
                SET DESP_DATE = TO_DATE(:p_date, 'YYYY-MM-DD'), EFF_DATE = TO_DATE(:p_date, 'YYYY-MM-DD'), CHG_BY = :p_by, CHG_ON = SYSDATE
              WHERE D.DESP_ID = :p_id AND " . EPP_CDD_WHERE,
            $b
        );
        if ($n > 0) {
            $done++;
        } else {
            $stale[] = $id;
        }
    }
    if ($stale) {
        global $sql___func___con;
        oci_rollback($sql___func___con);
        apiResponse(false, implode(', ', $stale) . " can no longer be changed (authorized, has items, or another site). Please Get Data again. Nothing was changed.", null, 409);
    }
    return $done;
}
