<?php
/*
 * EPP > Items (old item.php / item_sv.php?saveData).
 *
 * BCS_ITEM: description, status, product code / category / manufacturer (PHY_ATTRIB_1-3),
 * original division (PHY_ATTRIB_4), shelf life and "no sale before lot expiry".
 * BCS_ITEM_DIVISIONS: the divisions the item is mapped to (replaced on save).
 * BCS_SITE_ITEMS: the sites that keep the item, each with its item series. A site added (or
 * given another series) takes the series' site settings (BCS_SITE_ITEMSER: stock, QC,
 * locations) and waits for its Site Item details and authorization (STATUS 'T'); a site taken
 * off is removed, as the old page.
 *
 * A new item's code comes from utility_proc.get_item_code(site document prefix, first letter
 * of the description); its BCS_ITEM.ITEM_SER is the series of the EPP site, else the first one.
 */

require_once __DIR__ . "/itemCommon.php";

/** Form fields: name => [label, type (text | select | int), required, options key]. */
const EPP_ITM_FIELDS = [
    'DESCR'            => ['Description', 'text', true, null],
    'STATUS'           => ['Status', 'select', true, 'statuses'],
    'PHY_ATTRIB_1'     => ['Product Code', 'text', false, null],
    'PHY_ATTRIB_2'     => ['Category', 'text', false, null],
    'PHY_ATTRIB_3'     => ['Manufacturing Company', 'text', false, null],
    'PHY_ATTRIB_4'     => ['Original Division', 'select', false, 'divisions'],
    'TRACK_SHELF_LIFE' => ['Track Shelf Life', 'select', true, 'yesNo'],
    'MIN_SHELF_LIFE'   => ['Minimum Shelf Life', 'int', false, null],
    'SHELF_LIFE'       => ['Shelf Life', 'int', false, null],
    'NO_SALES_MONTH'   => ['No Sale Before Lot Expiry', 'int', false, null],
];
const EPP_ITM_SHELF = ['MIN_SHELF_LIFE', 'SHELF_LIFE'];

eppItemAccess($empCode, 'item.php', 'Items');

/** The page's lists. */
function eppItmOptions(): array
{
    return [
        'statuses'  => EPP_ITEM_STATUSES,
        'yesNo'     => EPP_ITEM_YES_NO,
        'divisions' => eppItemOpts(multiRec(
            "SELECT DISTINCT TRIM(DIVSN) AS V, NULL AS D FROM BCS_ITEM_DIVISIONS WHERE TRIM(DIVSN) IS NOT NULL ORDER BY 1"
        )),
        'series'    => eppItemSeriesOptions(),
    ];
}

/**
 * One item: {code, status, itemSer, changedOn, changedBy, values: {FIELD: text}, divisions: [..],
 * sites: {SITE: {series, status, active}}}; null when not found.
 */
function eppItmGet(string $code): ?array
{
    $cols = array_map(
        fn($f) => EPP_ITM_FIELDS[$f][1] === 'int' ? "TO_CHAR({$f}) AS {$f}" : $f,
        array_keys(EPP_ITM_FIELDS)
    );
    $rows = multiRec(
        "SELECT ITEM_CODE, ITEM_SER, " . implode(', ', $cols) . ",
                TO_CHAR(CHG_DATE, 'DD-Mon-YYYY HH24:MI') AS CHG_TXT, CHG_USER
           FROM BCS_ITEM WHERE ITEM_CODE = :p_code",
        [':p_code' => $code]
    );
    if (empty($rows)) {
        return null;
    }
    $r = $rows[0];
    $values = [];
    foreach (array_keys(EPP_ITM_FIELDS) as $f) {
        $values[$f] = trim((string)($r[$f] ?? ''));
    }
    $divisions = array_values(array_unique(array_filter(array_map(
        fn($d) => trim((string)$d['DIVSN']),
        multiRec("SELECT DIVSN FROM BCS_ITEM_DIVISIONS WHERE ITEM_CODE = :p_code ORDER BY DIVSN", [':p_code' => $code]) ?: []
    ))));
    $sites = [];
    foreach (multiRec(
        "SELECT SITE_CODE, ITEM_SER, STATUS, ACTIVE FROM BCS_SITE_ITEMS WHERE ITEM_CODE = :p_code",
        [':p_code' => $code]
    ) ?: [] as $s) {
        $sites[trim((string)$s['SITE_CODE'])] = [
            'series' => trim((string)($s['ITEM_SER'] ?? '')),
            'status' => trim((string)($s['STATUS'] ?? '')),
            'active' => trim((string)($s['ACTIVE'] ?? '')),
        ];
    }
    return [
        'code'      => trim((string)$r['ITEM_CODE']),
        'status'    => $values['STATUS'],
        'itemSer'   => trim((string)($r['ITEM_SER'] ?? '')),
        'changedOn' => (string)($r['CHG_TXT'] ?? ''),
        'changedBy' => trim((string)($r['CHG_USER'] ?? '')),
        'values'    => $values,
        'divisions' => $divisions,
        'sites'     => (object)$sites,
    ];
}
