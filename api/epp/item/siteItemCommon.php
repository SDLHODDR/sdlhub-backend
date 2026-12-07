<?php
/*
 * EPP > Site Items (old site_item.php / item_sv.php?saveSiteItem, saveSiteItemSpec,
 * deleteSiteItemSpec, auth).
 *
 * BCS_SITE_ITEMS: an item's details for one site (the EPP site chosen at login). Items are
 * added to sites on the Items screen; here their type, unit, purchase / QC / stores details
 * and locations are kept. Each save sets the row pending (STATUS 'T') and raises the
 * "site_items" task; authorizing it sets the row Active (common/eppTaskFlow.php).
 *
 * As the old page:
 * - Purchase details only when the item's series is purchasable at the site, stores details
 *   only when it keeps stock (BCS_SITE_ITEMSER); hidden sections are left as they are.
 * - Each location can only be the series' location for the site (WIP is also saved as the
 *   approved-bin location, LOC_CODE_APRB).
 * BCS_SITE_ITEM_SPECS: the item's specifications at the site (text as typed, printable Y / N).
 *
 * Access: the screen (site_item.php) to change; the "site_items" task profile to view.
 */

require_once __DIR__ . "/itemCommon.php";

const EPP_SITM_TASK = 'site_items';

/**
 * Form fields: name => [label, type (select | text | num | int), required, options key, section].
 * Sections: main | purchase (purchasable) | qc | stores (stock) | location.
 * Required "qc" fields apply only when QC is required.
 */
const EPP_SITM_FIELDS = [
    'ITEM_TYPE'       => ['Item Type', 'select', true, 'itemTypes', 'main'],
    'ITEM_SUBTYPE'    => ['Item Sub Type', 'select', false, 'subTypes', 'main'],
    'UNIT'            => ['Unit', 'select', true, 'units', 'main'],
    'PACK_CODE'       => ['Pack Code', 'select', false, 'packs', 'main'],
    'HSN_NO'          => ['HSN Number', 'text', true, null, 'main'],
    'TAX_CHAP'        => ['Tax Chapter', 'select', false, 'taxChapters', 'main'],
    'ACTIVE'          => ['Status', 'select', true, 'active', 'main'],
    'MIN_ORDER_QTY'   => ['Min Order Quantity', 'num', true, null, 'purchase'],
    'MAX_ORDER_QTY'   => ['Max Order Quantity', 'num', false, null, 'purchase'],
    'PUR_LEAD_TIME'   => ['Purchase Lead Days', 'num', false, null, 'purchase'],
    'QTY_VAR_PERC'    => ['Receipt Quantity Tolerance %', 'num', true, null, 'purchase'],
    'QC_REQD'         => ['QC Required', 'select', true, 'yesNo', 'main'],
    'QC_LEAD_TIME'    => ['QC Lead Days', 'num', true, null, 'qc'],
    'QTY_SAMPLE'      => ['Sample Quantity', 'num', false, null, 'qc'],
    'RE_TEST_DAYS'    => ['Re-Test Days', 'int', false, null, 'qc'],
    'MIN_QTY'         => ['Min Balance Quantity', 'num', true, null, 'stores'],
    'MAX_QTY'         => ['Max Balance Quantity', 'num', true, null, 'stores'],
    'BOM_CODE'        => ['BOM', 'bom', false, null, 'stores'],
    'REO_QTY'         => ['Re-order Level Quantity', 'num', true, null, 'stores'],
    'MIN_STK_DAY'     => ['Minimum Stock Days', 'int', false, null, 'stores'],
    'MAX_STK_DAY'     => ['Maximum Stock Days', 'int', false, null, 'stores'],
    'GENERATE_LOT_NO' => ['Generate Lot No', 'select', true, 'yesNo', 'stores'],
    'LOT_PREFIX'      => ['Lot Prefix', 'text', false, null, 'stores'],
    'LAST_LOT_SEQ'    => ['Last Lot Sequence', 'int', false, null, 'stores'],
    'LOC_CODE_APRV'   => ['Approved', 'loc', true, null, 'location'],
    'LOC_CODE_INSP'   => ['Inspection', 'loc', true, null, 'location'],
    'LOC_CODE_REJ'    => ['Rejection', 'loc', true, null, 'location'],
    'LOC_CODE_WIP'    => ['WIP', 'loc', true, null, 'location'],
    'LOC_CODE_LOSS'   => ['Loss', 'loc', true, null, 'location'],
];
const EPP_SITM_SERIES_COLS = ['PURCHASABLE', 'STK_OPT', 'QC_REQD', 'LOC_CODE_APRV', 'LOC_CODE_INSP', 'LOC_CODE_REJ', 'LOC_CODE_WIP', 'LOC_CODE_LOSS'];

/** 'edit' (the screen) or 'view' (authorizes site items); stops with 403 otherwise. */
function eppSitmAccess(string $empCode, bool $needEdit = false): string
{
    return eppItemAccess($empCode, 'site_item.php', 'Site Items', EPP_SITM_TASK, $needEdit);
}

/**
 * The site to work on: the EPP site, or (?task=) the site of a site-item task this user can
 * see. Stops with an error when there is none.
 */
function eppSitmSite(string $empCode, string $taskId = ''): string
{
    if ($taskId !== '') {
        $task = eppTaskLoad($taskId, $empCode);
        if (!$task || $task['group'] !== EPP_SITM_TASK) {
            apiResponse(false, "This task no longer exists.", null, 404);
        }
        return $task['site'];
    }
    $site = eppTaskSite();
    if ($site === '') {
        apiResponse(false, "Please choose your EPP year and site first.", null, 400);
    }
    return $site;
}

/** The page's lists (BOMs are searched: eppSitmBoms). */
function eppSitmOptions(): array
{
    return [
        'itemTypes'   => eppItemOpts(multiRec("SELECT ITEM_TYPE AS V, DESCR AS D FROM BCS_ITEM_TYPE WHERE STATUS = 'A' ORDER BY ITEM_TYPE")),
        'subTypes'    => eppItemOpts(multiRec("SELECT TO_CHAR(ISUBT_ID) AS V, ISUBT_DESC AS D FROM BCS_ITEM_SUBTYPE ORDER BY ISUBT_ID")),
        'units'       => eppItemOpts(multiRec("SELECT UNIT AS V, DESCR AS D FROM BCS_UOM WHERE STATUS = 'A' ORDER BY UNIT")),
        'packs'       => eppItemOpts(multiRec("SELECT PACK_CODE AS V, DESCR AS D FROM BCS_PACKING WHERE STATUS = 'A' ORDER BY PACK_CODE")),
        'taxChapters' => eppItemOpts(multiRec("SELECT TAX_CHAP AS V, DESCR AS D FROM BCS_TAXCHAP WHERE STATUS = 'A' ORDER BY TAX_CHAP")),
        'active'      => [['value' => 'Y', 'label' => 'Active'], ['value' => 'N', 'label' => 'Inactive']],
        'yesNo'       => EPP_ITEM_YES_NO,
    ];
}

/** Confirmed, active BOMs matching $q (or the BOM $code): [{value, label}], at most 50. */
function eppSitmBoms(string $q, string $code = ''): array
{
    if ($code !== '') {
        return eppItemOpts(multiRec("SELECT BOM_CODE AS V, DESCR AS D FROM BCS_BOM WHERE BOM_CODE = :p_code", [':p_code' => $code]));
    }
    $q = mb_strtoupper(trim($q));
    return eppItemOpts(multiRec(
        "SELECT V, D FROM (
            SELECT BOM_CODE AS V, DESCR AS D FROM BCS_BOM
             WHERE ACTIVE = 'Y' AND CONFIRMED = 'Y'
               AND (:p_q = '%%' OR UPPER(BOM_CODE) LIKE :p_q ESCAPE '\\' OR UPPER(DESCR) LIKE :p_q ESCAPE '\\')
             ORDER BY DESCR, BOM_CODE
         ) WHERE ROWNUM <= 50",
        [':p_q' => '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%']
    ));
}

/** The open site-item task of an item at a site ('' when none). */
function eppSitmOpenTask(string $code, string $site): string
{
    $master = eppTaskMaster(EPP_SITM_TASK);
    if (!$master) {
        return '';
    }
    $rows = multiRec(
        "SELECT MAX(ID) AS ID FROM BCS_USER_TASKS WHERE TASK_ID = :p_tid AND TRAN_CODE = :p_code AND SITE_CODE = :p_site AND STATUS = 'O'",
        [':p_tid' => $master['ID'], ':p_code' => $code, ':p_site' => $site]
    );
    return (string)($rows[0]['ID'] ?? '');
}

/** The item's specifications at the site: [{id, SPECS, PRINT}]. */
function eppSitmSpecs(string $code, string $site): array
{
    return array_map(fn($r) => [
        'id'    => (string)$r['ID'],
        'SPECS' => (string)($r['SPECS'] ?? ''),
        'PRINT' => trim((string)($r['PRINT'] ?? '')),
    ], multiRec(
        "SELECT ID, SPECS, PRINT FROM BCS_SITE_ITEM_SPECS WHERE SITE_CODE = :p_site AND ITEM_CODE = :p_code ORDER BY ID",
        [':p_site' => $site, ':p_code' => $code]
    ) ?: []);
}

/**
 * One item at a site, or null:
 * {code, site, descr, status, changedOn, changedBy, openTask, item: {PHY_ATTRIB_1-4},
 *  series: {code, label, PURCHASABLE, STK_OPT, QC_REQD, LOC_CODE_*}, values: {FIELD: text},
 *  locations: {LOC_FIELD: [{value, label}]}, bom: [{value, label}] (the saved BOM), specs}.
 */
function eppSitmGet(string $code, string $site): ?array
{
    $cols = array_map(
        fn($f) => in_array(EPP_SITM_FIELDS[$f][1], ['num', 'int'], true) || $f === 'ITEM_SUBTYPE'
            ? "TO_CHAR(S.{$f}, 'FM999999999999990.999') AS {$f}" : "S.{$f}",
        array_keys(EPP_SITM_FIELDS)
    );
    $rows = multiRec(
        "SELECT S.ITEM_CODE, S.ITEM_SER, S.STATUS, " . implode(', ', $cols) . ",
                TO_CHAR(S.CHG_ON, 'DD-Mon-YYYY HH24:MI') AS CHG_TXT, S.CHG_BY,
                I.DESCR AS ITEM_DESCR, I.PHY_ATTRIB_1, I.PHY_ATTRIB_2, I.PHY_ATTRIB_3, I.PHY_ATTRIB_4,
                R.DESCR AS SER_DESCR
           FROM BCS_SITE_ITEMS S
           JOIN BCS_ITEM I ON I.ITEM_CODE = S.ITEM_CODE
           LEFT JOIN BCS_ITEMSER R ON R.ITEM_SER = S.ITEM_SER
          WHERE S.ITEM_CODE = :p_code AND S.SITE_CODE = :p_site",
        [':p_code' => $code, ':p_site' => $site]
    );
    if (empty($rows)) {
        return null;
    }
    $r = $rows[0];
    $values = [];
    foreach (array_keys(EPP_SITM_FIELDS) as $f) {
        $values[$f] = trim((string)($r[$f] ?? ''));
        if (preg_match('/^\d+\.$/', $values[$f])) {
            $values[$f] = rtrim($values[$f], '.'); // whole numbers from the FM mask
        }
    }
    // The old page showed the row's STATUS here; ACTIVE is what is saved ('T' / empty = active).
    $values['ACTIVE'] = $values['ACTIVE'] === 'N' ? 'N' : 'Y';

    $ser = trim((string)($r['ITEM_SER'] ?? ''));
    $sr = multiRec(
        "SELECT " . implode(', ', EPP_SITM_SERIES_COLS) . " FROM BCS_SITE_ITEMSER
          WHERE ITEM_SER = :p_ser AND SITE_CODE = :p_site AND ROWNUM = 1",
        [':p_ser' => $ser, ':p_site' => $site]
    )[0] ?? [];
    $series = ['code' => $ser, 'label' => $ser . (trim((string)($r['SER_DESCR'] ?? '')) !== '' ? ' - ' . trim((string)$r['SER_DESCR']) : '')];
    foreach (EPP_SITM_SERIES_COLS as $c) {
        $series[$c] = trim((string)($sr[$c] ?? ''));
    }

    // Each location: the series' location for the site, and the saved one if it differs.
    $locations = [];
    foreach (EPP_SITM_FIELDS as $f => [, $type]) {
        if ($type !== 'loc') {
            continue;
        }
        $codes = array_values(array_unique(array_filter([$series[$f], $values[$f]])));
        $locations[$f] = [];
        if ($codes) {
            $binds = [];
            foreach ($codes as $i => $c) {
                $binds[":p_l{$i}"] = $c;
            }
            $locations[$f] = eppItemOpts(multiRec(
                "SELECT LOC_CODE AS V, DESCR AS D FROM BCS_LOCATION
                  WHERE LOC_CODE IN (" . implode(', ', array_keys($binds)) . ")
                    AND (STATUS = 'A' OR LOC_CODE = :p_saved) ORDER BY LOC_CODE",
                $binds + [':p_saved' => $values[$f]]
            ));
        }
    }

    $openTask = eppSitmOpenTask($code, $site);
    return [
        'code'      => trim((string)$r['ITEM_CODE']),
        'site'      => $site,
        'descr'     => trim((string)($r['ITEM_DESCR'] ?? '')),
        'status'    => trim((string)($r['STATUS'] ?? '')),
        'changedOn' => (string)($r['CHG_TXT'] ?? ''),
        'changedBy' => trim((string)($r['CHG_BY'] ?? '')),
        'openTask'  => $openTask,
        'item'      => [
            'PHY_ATTRIB_1' => trim((string)($r['PHY_ATTRIB_1'] ?? '')),
            'PHY_ATTRIB_2' => trim((string)($r['PHY_ATTRIB_2'] ?? '')),
            'PHY_ATTRIB_3' => trim((string)($r['PHY_ATTRIB_3'] ?? '')),
            'PHY_ATTRIB_4' => trim((string)($r['PHY_ATTRIB_4'] ?? '')),
        ],
        'series'    => $series,
        'values'    => $values,
        'locations' => $locations,
        'bom'       => $values['BOM_CODE'] !== '' ? eppSitmBoms('', $values['BOM_CODE']) : [],
        'specs'     => eppSitmSpecs($code, $site),
    ];
}

/** Which sections the item's series shows at the site. */
function eppSitmShown(array $series, string $section, string $qcReqd): bool
{
    return match ($section) {
        'purchase' => $series['PURCHASABLE'] === 'Y',
        'stores'   => $series['STK_OPT'] === 'Y',
        'qc'       => $qcReqd === 'Y',
        default    => true,
    };
}
