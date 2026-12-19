<?php
/*
 * EPP > QA > Masters > Item Specs (old qc_specification.php, "Item Specification"): an item's specification
 * reference for the chosen company (sales order lines carry SPEC_REF).
 *
 *   BCS_QC_SPECIFICATION  SPEC_REF (15, = SPEC_CODE = the item code), DESCR (item description), STANDRD (3),
 *                         REVISION_NO (5 digits), REVISION_DATE, ACTIVE_YN, SITE_CODE, CHG_ON / CHG_BY.
 *
 * Changes the company's rows (Standard, Revision Date / No, Active), and adds one for a company item that has none
 * (SPEC_REF = SPEC_CODE = the item code, DESCR = the item's description: what the old insert code meant to do; the
 * old page could never reach it). Saved straight away: there is no authorization task.
 */

require_once __DIR__ . "/../item/itemCommon.php"; // eppItemAccess, eppItemBy, EPP_ITEM_YES_NO; eppTaskFlow (eppTaskSite)
require_once __DIR__ . "/../vendor/vendorCommon.php"; // eppVndSizes

const EPP_ISP_PROC = 'qc_specification.php';
const EPP_ISP_SCREEN = 'Item Specs';

function eppIspAccess(string $empCode, bool $needEdit = false): string
{
    return eppItemAccess($empCode, EPP_ISP_PROC, EPP_ISP_SCREEN, null, $needEdit);
}

function eppIspT($v): string
{
    return trim(preg_replace('/\s+/u', ' ', (string)($v ?? '')));
}

/** The chosen company, or stops. */
function eppIspSite(): string
{
    $site = eppTaskSite();
    if ($site === '') {
        apiResponse(false, "Please choose the EPP year and company first.", null, 400);
    }
    return $site;
}

/** "YYYY-MM-DD" when valid, else ''. */
function eppIspDate($v): string
{
    $v = trim((string)$v);
    $d = DateTime::createFromFormat('!Y-m-d', $v);
    return $d && $d->format('Y-m-d') === $v ? $v : '';
}

function eppIspSizes(): array
{
    $s = eppVndSizes(['BCS_QC_SPECIFICATION']);
    $std = $s['BCS_QC_SPECIFICATION']['STANDRD'] ?? null;
    return ['standard' => is_int($std) && $std > 0 ? $std : 3, 'revisionNo' => 5];
}

/** The company's rows (or one): [{ code, descr, standard, revisionNo, revisionDate, revisionText, active, activeText, changedOn / By / Key }]. */
function eppIspList(string $site, string $code = ''): array
{
    $b = [':p_site' => $site];
    $where = '';
    if ($code !== '') {
        $where = ' AND TRIM(Q.SPEC_REF) = :p_code';
        $b[':p_code'] = $code;
    }
    return array_map(function ($r) {
        $t = fn($k) => eppIspT($r[$k] ?? '');
        $active = $t('ACTIVE_YN') === 'N' ? 'N' : ($t('ACTIVE_YN') === 'Y' ? 'Y' : '');
        return [
            'code'         => $t('SPEC_REF'),
            'descr'        => $t('DESCR'),
            'standard'     => $t('STANDRD'),
            'revisionNo'   => $t('REVISION_NO'),
            'revisionDate' => $t('REV_ISO'),
            'revisionText' => $t('REV_TXT'),
            'active'       => $active,
            'activeText'   => $active === 'Y' ? 'Yes' : ($active === 'N' ? 'No' : '-'),
            'changedOn'    => $t('CHG_ON_TXT'),
            'changedBy'    => $t('BY_NAME'),
            'changedKey'   => $t('CHG_KEY'),
        ];
    }, multiRec(
        "SELECT Q.SPEC_REF, Q.DESCR, Q.STANDRD, TO_CHAR(Q.REVISION_NO) AS REVISION_NO,
                TO_CHAR(Q.REVISION_DATE, 'YYYY-MM-DD') AS REV_ISO, TO_CHAR(Q.REVISION_DATE, 'DD-Mon-YYYY') AS REV_TXT, Q.ACTIVE_YN,
                TO_CHAR(Q.CHG_ON, 'DD-Mon-YYYY HH:MI AM') AS CHG_ON_TXT, TO_CHAR(Q.CHG_ON, 'YYYYMMDDHH24MISS') AS CHG_KEY,
                NVL(GET_EMP_NAME(Q.CHG_BY), Q.CHG_BY) AS BY_NAME
           FROM BCS_QC_SPECIFICATION Q
          WHERE Q.SITE_CODE = :p_site{$where}
          ORDER BY Q.SPEC_REF",
        $b
    ) ?: []);
}

/** The company's items with no row yet, matching $q (code or description): [{ value, label, descr }], at most 50. */
function eppIspNewItems(string $site, string $q): array
{
    $q = mb_strtoupper(trim($q));
    $b = [':p_site' => $site, ':p_q' => '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%', ':p_code' => $q];
    return array_map(fn($r) => [
        'value' => eppIspT($r['ITEM_CODE']),
        'label' => eppIspT($r['ITEM_CODE']) . ' - ' . eppIspT($r['DESCR']),
        'descr' => eppIspT($r['DESCR']),
    ], multiRec(
        "SELECT ITEM_CODE, DESCR FROM (
            SELECT DISTINCT I.ITEM_CODE, I.DESCR FROM BCS_ITEM I
              JOIN BCS_SITE_ITEMS S ON S.ITEM_CODE = I.ITEM_CODE AND S.SITE_CODE = :p_site
             WHERE NOT EXISTS (SELECT 1 FROM BCS_QC_SPECIFICATION Q WHERE Q.SITE_CODE = :p_site AND TRIM(Q.SPEC_REF) = TRIM(I.ITEM_CODE))
               AND (:p_q = '%%' OR I.ITEM_CODE LIKE :p_q ESCAPE '\\' OR UPPER(I.DESCR) LIKE :p_q ESCAPE '\\')
             ORDER BY CASE WHEN I.ITEM_CODE = :p_code THEN 0 ELSE 1 END, I.DESCR, I.ITEM_CODE
         ) WHERE ROWNUM <= 50",
        $b
    ) ?: []);
}
