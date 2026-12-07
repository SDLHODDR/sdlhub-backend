<?php
/*
 * EPP > Item Series (old item_series.php / item_series_sv.php).
 *
 * BCS_ITEMSER: the series with its accounts (A/c + cost centre for payable, inventory, WIP,
 * loss and stock transfer). Every save sets STATUS 'A', CHG_DATE and CHG_USER, as before.
 * BCS_SITE_ITEMSER: per site, what the series' items are (BOM / sellable / purchasable / QC /
 * stock / bin) and their default locations; Site Items copy these. A site row is kept only
 * when something is set for it.
 */

require_once __DIR__ . "/itemCommon.php";

/** Header fields: name => [label, type (key | text | acct | cctr), required, account field of a cctr]. */
const EPP_ISER_FIELDS = [
    'ITEM_SER'       => ['Item Series', 'key', true, null],
    'DESCR'          => ['Description', 'text', true, null],
    'ACCT_CODE_AP'   => ['A/c Payable', 'acct', false, null],
    'CCTR_CODE_AP'   => ['Cost Center Payable', 'cctr', false, 'ACCT_CODE_AP'],
    'ACCT_CODE_IN'   => ['A/c Inventory', 'acct', false, null],
    'CCTR_CODE_IN'   => ['Cost Center Inventory', 'cctr', false, 'ACCT_CODE_IN'],
    'ACCT_CODE_WP'   => ['A/c WIP', 'acct', false, null],
    'CCTR_CODE_WP'   => ['Cost Center WIP', 'cctr', false, 'ACCT_CODE_WP'],
    'ACCT_CODE_LOSS' => ['A/c Loss', 'acct', false, null],
    'CCTR_CODE_LOSS' => ['Cost Center Loss', 'cctr', false, 'ACCT_CODE_LOSS'],
    'ACCT_CODE_TRF'  => ['A/c Stock Transfer', 'acct', false, null],
    'CCTR_CODE_TRF'  => ['Cost Center Stock Transfer', 'cctr', false, 'ACCT_CODE_TRF'],
];
/** Site grid: Y / N flags and locations. */
const EPP_ISER_SITE_FLAGS = ['BOM_ENABLE', 'SELLABLE', 'PURCHASABLE', 'QC_REQD', 'STK_OPT', 'BIN_NO_REQD'];
const EPP_ISER_SITE_LOCS = ['LOC_CODE_APRV', 'LOC_CODE_INSP', 'LOC_CODE_REJ', 'LOC_CODE_WIP', 'LOC_CODE_LOSS'];

eppItemAccess($empCode, 'item_series.php', 'Item Series');

/** Series for the picker: [{code, label, status}]. */
function eppIserList(): array
{
    return array_map(fn($r) => [
        'code'   => trim((string)$r['ITEM_SER']),
        'label'  => trim((string)$r['ITEM_SER']) . ' - ' . trim((string)$r['DESCR'])
            . (trim((string)($r['STATUS'] ?? '')) === 'A' ? '' : ' (Inactive)'),
        'status' => trim((string)($r['STATUS'] ?? '')),
    ], multiRec("SELECT ITEM_SER, DESCR, STATUS FROM BCS_ITEMSER ORDER BY ITEM_SER") ?: []);
}

/** The page's lists. */
function eppIserOptions(): array
{
    return [
        'accounts'  => eppItemOpts(multiRec("SELECT ACCT_CODE AS V, DESCR AS D FROM BCS_ACCOUNTS WHERE STATUS = 'A' ORDER BY ACCT_CODE")),
        'locations' => eppItemLocations(),
        'sites'     => eppItemSites(),
    ];
}

/** A site row as saved: {FLAG: 'Y'|'N', LOC: code|''}. */
function eppIserSiteRow(array $r): array
{
    $row = [];
    foreach (EPP_ISER_SITE_FLAGS as $f) {
        $row[$f] = trim((string)($r[$f] ?? '')) === 'Y' ? 'Y' : 'N';
    }
    foreach (EPP_ISER_SITE_LOCS as $f) {
        $row[$f] = trim((string)($r[$f] ?? ''));
    }
    return $row;
}

/**
 * One series: {code, status, changedOn, changedBy, values: {FIELD: text}, cctr: {CCTR_FIELD: [{value,label}]},
 * sites: {SITE: row}}; null when not found.
 */
function eppIserGet(string $code): ?array
{
    $rows = multiRec(
        "SELECT " . implode(', ', array_keys(EPP_ISER_FIELDS)) . ", STATUS,
                TO_CHAR(CHG_DATE, 'DD-Mon-YYYY HH24:MI') AS CHG_TXT, CHG_USER
           FROM BCS_ITEMSER WHERE ITEM_SER = :p_code",
        [':p_code' => $code]
    );
    if (empty($rows)) {
        return null;
    }
    $r = $rows[0];
    $values = [];
    foreach (array_keys(EPP_ISER_FIELDS) as $f) {
        $values[$f] = trim((string)($r[$f] ?? ''));
    }
    $cctr = [];
    foreach (EPP_ISER_FIELDS as $f => [, $type, , $acct]) {
        if ($type === 'cctr') {
            $cctr[$f] = eppItemCctrs($values[$acct]);
        }
    }
    $sites = [];
    foreach (multiRec(
        "SELECT SITE_CODE, " . implode(', ', array_merge(EPP_ISER_SITE_FLAGS, EPP_ISER_SITE_LOCS)) . "
           FROM BCS_SITE_ITEMSER WHERE ITEM_SER = :p_code",
        [':p_code' => $code]
    ) ?: [] as $s) {
        $sites[trim((string)$s['SITE_CODE'])] = eppIserSiteRow($s);
    }
    return [
        'code'      => $values['ITEM_SER'],
        'status'    => trim((string)($r['STATUS'] ?? '')),
        'changedOn' => (string)($r['CHG_TXT'] ?? ''),
        'changedBy' => trim((string)($r['CHG_USER'] ?? '')),
        'values'    => $values,
        'cctr'      => $cctr,
        'sites'     => (object)$sites,
    ];
}
