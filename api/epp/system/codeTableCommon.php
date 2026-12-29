<?php
/*
 * EPP > System > Masters: small tables kept one record at a time, as the old
 * "Maintenance" pages (pick a record at the top right, edit it below):
 *   state      State   (old state.php)           BCS_STATE,          key STATE_CODE
 *   station    Station (old station.php)         BCS_STATION,        key STAN_CODE
 *   country    Country (old country.php)         BCS_COUNTRY,        key COUNT_CODE
 *   currency   Currency (old currency.php)       BCS_CURRENCY,       key CURR_CODE
 *   tranref    Transaction Reference (old tran_ref.php) BCS_TRAN_REF, key TRAN_REF
 *   distorder  Dist Order A/c Inst (old distorder_type.php, "Distribution Order Type")
 *                                                 BCS_DISTORDER_TYPE, key ID (automatic)
 *   finent     Companies (old finent.php, "Company Maintenance")  BCS_FINENT, key FIN_ENTITY
 *   site       Sites (old site.php, "Site Maintenance")           BCS_SITE,   key SITE_CODE
 *   location   Production > Masters > Location (old location.php) BCS_LOCATION, key LOC_CODE
 *   pricecat   Sales > Pricelist > Pricelist Category (old price_cat.php, "Price Category Maintenance")
 *                                                 BCS_PRICE_CATEGORY, key CAT_ID (automatic)
 *   assetloc   Accounts > Asset > Asset Location (old asset_location.php) BCS_ASSET_LOCATION, key ID (automatic)
 *
 * Config insertSite: columns set once when adding, to the EPP site chosen for this login.
 * Field options beyond type / required: section (heading the field sits under), wide (a
 * double-width box), keepCase (saved as typed, not in capitals), format (pin: digits only;
 * email: one address), readonly (shown, never saved). Columns that aren't on the form are
 * left as they are on update (the old pages blanked some of them).
 *
 * As before: values are saved in capitals; records aren't deleted; the change date / user
 * columns record the change. A typed key (code) is set when adding and can't change; an
 * automatic key (autoKey) is never shown, the record is listed by its label columns.
 * A field is required when the old page required it or the column is NOT NULL. Field
 * sizes come from the data dictionary. A field whose column isn't in the table is left out.
 *
 * Only users whose EPP profiles have the screen (its menu proc) may use its APIs.
 * Table and column names come only from the fixed config below; values are bind variables.
 */

require_once __DIR__ . "/../common/eppHead.php";

const EPP_CT_CONFIG = [
    'state' => [
        'title'     => 'State',
        'proc'      => 'edit_state.php',
        'table'     => 'BCS_STATE',
        'key'       => 'STATE_CODE',
        'keyLabel'  => 'State Code',
        'newStatus' => 'A',
        'fields'    => [
            ['col' => 'DESCR',      'label' => 'Description',      'type' => 'text',   'required' => true],
            ['col' => 'COUNT_CODE', 'label' => 'Country',          'type' => 'select', 'required' => true, 'options' => 'country'],
            // Required on the old page, but almost every state has none: optional here.
            ['col' => 'SR_NO',      'label' => 'Display Sequence', 'type' => 'number', 'required' => false, 'digits' => 2],
            ['col' => 'MIS_FLAG',   'label' => 'MIS Flag',         'type' => 'text',   'required' => true],
            ['col' => 'AREA_CODE',  'label' => 'Area',             'type' => 'select', 'required' => false, 'options' => 'area'],
        ],
    ],
    'station' => [
        'title'     => 'Station',
        'proc'      => 'edit_station.php',
        'table'     => 'BCS_STATION',
        'key'       => 'STAN_CODE',
        'keyLabel'  => 'Station Code',
        'newStatus' => 'A',
        'fields'    => [
            ['col' => 'DESCR',          'label' => 'Description',          'type' => 'text',   'required' => true],
            ['col' => 'STATE_CODE',     'label' => 'State',                'type' => 'select', 'required' => true, 'options' => 'state'],
            ['col' => 'SH_DESCR',       'label' => 'Short Description',    'type' => 'text',   'required' => false],
            ['col' => 'CITY',           'label' => 'City',                 'type' => 'text',   'required' => false],
            ['col' => 'DISTRICT',       'label' => 'District',             'type' => 'text',   'required' => false],
            ['col' => 'RD_PERMIT_REQD', 'label' => 'Road Permit Required', 'type' => 'select', 'required' => false, 'options' => 'yesNo'],
        ],
    ],
    'country' => [
        'title'     => 'Country',
        'proc'      => 'edit_country.php',
        'table'     => 'BCS_COUNTRY',
        'key'       => 'COUNT_CODE',
        'keyLabel'  => 'Country Code',
        'newStatus' => 'A',
        'fields'    => [
            ['col' => 'DESCR',     'label' => 'Description', 'type' => 'text',   'required' => true],
            ['col' => 'CAPITAL',   'label' => 'Capital',     'type' => 'text',   'required' => true],
            ['col' => 'CURR_CODE', 'label' => 'Currency',    'type' => 'select', 'required' => true, 'options' => 'currency'],
        ],
    ],
    'currency' => [
        'title'     => 'Currency',
        'proc'      => 'edit_currency.php',
        'table'     => 'BCS_CURRENCY',
        'key'       => 'CURR_CODE',
        'keyLabel'  => 'Currency Code',
        // As the old page: new currencies are saved 'N' (changes here keep the status).
        'newStatus' => 'N',
        // Set once when adding, from the code (as before).
        'insertFromCode' => ['SH_DESCR'],
        'fields'    => [
            ['col' => 'DESCR',      'label' => 'Description',       'type' => 'text',    'required' => true],
            ['col' => 'STD_EXCHRT', 'label' => 'STD Exchange Rate', 'type' => 'decimal', 'required' => false, 'scale' => 6],
            ['col' => 'DEC_UNIT',   'label' => 'Decimal Unit',      'type' => 'text',    'required' => false],
            ['col' => 'ROUND',      'label' => 'Round',             'type' => 'select',  'required' => true, 'options' => 'round'],
            ['col' => 'ROUND_TO',   'label' => 'Round To',          'type' => 'decimal', 'required' => true, 'scale' => 2],
        ],
    ],
    'tranref' => [
        'title'     => 'Transaction Reference',
        'proc'      => 'edit_tran_ref.php',
        'table'     => 'BCS_TRAN_REF',
        'key'       => 'TRAN_REF',
        'keyLabel'  => 'Transaction Reference',
        'newStatus' => 'A',
        // Set once when adding, from the code (as before). SITE_CODE isn't on the form: the old
        // page blanked it on every save; here it is left as it is.
        'insertFromCode' => ['SHORT_DESC'],
        'fields'    => [
            ['col' => 'TRAN_TYPE', 'label' => 'Transaction Type', 'type' => 'select', 'required' => true, 'options' => 'tranSeq'],
            ['col' => 'DESCR',     'label' => 'Description',      'type' => 'text',   'required' => true],
        ],
    ],
    'distorder' => [
        'title'     => 'Distribution Order Type',
        'proc'      => 'edit_distorder_type.php',
        'table'     => 'BCS_DISTORDER_TYPE',
        'key'       => 'ID',
        'autoKey'   => true,
        'listCols'  => ['TRAN_TYPE', 'DESCR'],
        'chgOn'     => 'CHG_DATE',
        'chgBy'     => 'CHG_USER',
        // The old page saved new types as 'N' (as it did on every update; changes here keep the status).
        'newStatus' => 'N',
        'fields'    => [
            ['col' => 'TRAN_TYPE',      'label' => 'Transaction Type',  'type' => 'text',   'required' => true, 'unique' => true],
            ['col' => 'SH_DESCR',       'label' => 'Short Description', 'type' => 'text',   'required' => true],
            ['col' => 'DESCR',          'label' => 'Description',       'type' => 'text',   'required' => true],
            ['col' => 'AUTO_RECEIPT',   'label' => 'Auto Receipt',      'type' => 'select', 'required' => true,  'options' => 'yesNo'],
            ['col' => 'QC_REQD',        'label' => 'QC Required',       'type' => 'select', 'required' => true,  'options' => 'yesNo'],
            ['col' => 'PRICE_LIST',     'label' => 'Price List',        'type' => 'select', 'required' => true,  'options' => 'priceList'],
            ['col' => 'PRICE_LIST_CLG', 'label' => 'CLG Price List',    'type' => 'select', 'required' => true,  'options' => 'priceListClg'],
            ['col' => 'LOC_CODE_GIT',   'label' => 'Location GIT',      'type' => 'select', 'required' => false, 'options' => 'location'],
            ['col' => 'LOC_CODE_GITBF', 'label' => 'Location GITBF',    'type' => 'select', 'required' => false, 'options' => 'location'],
            ['col' => 'LOC_CODE_CONS',  'label' => 'Confirm Location',  'type' => 'select', 'required' => false, 'options' => 'location'],
            ['col' => 'CHG_SITE',       'label' => 'Change Site',       'type' => 'select', 'required' => false, 'options' => 'yesNo'],
        ],
    ],
    'finent' => [
        'title'     => 'Company',
        'proc'      => ['finent.php', 'edit_finent.php'],
        'table'     => 'BCS_FINENT',
        'key'       => 'FIN_ENTITY',
        'keyLabel'  => 'Company Code',
        'newStatus' => 'A',
        // Set once when adding (as before): the short name from the code, the start date today.
        // The old page also reset the start date and the status on every update: not any more.
        'insertFromCode' => ['SH_DESCR'],
        'insertSysdate'  => ['DATE_START'],
        'fields'    => [
            ['col' => 'DESCR',      'label' => 'Company Name', 'type' => 'text',   'required' => true,  'section' => 'General Information', 'wide' => true],
            ['col' => 'CURR_CODE',  'label' => 'Currency',     'type' => 'select', 'required' => true,  'section' => 'General Information', 'options' => 'currency'],
            ['col' => 'CIN_NO',     'label' => 'CIN No',       'type' => 'text',   'required' => false, 'section' => 'General Information'],
            ['col' => 'ADDR1',      'label' => 'Address 1',    'type' => 'text',   'required' => true,  'section' => 'Address'],
            ['col' => 'ADDR2',      'label' => 'Address 2',    'type' => 'text',   'required' => true,  'section' => 'Address'],
            ['col' => 'CITY',       'label' => 'City',         'type' => 'text',   'required' => false, 'section' => 'Address'],
            ['col' => 'PIN',        'label' => 'Pincode',      'type' => 'text',   'required' => false, 'section' => 'Address', 'format' => 'pin'],
            ['col' => 'STATE_CODE', 'label' => 'State',        'type' => 'select', 'required' => false, 'section' => 'Address', 'options' => 'state'],
            ['col' => 'TELE1',      'label' => 'Telephone 1',  'type' => 'text',   'required' => false, 'section' => 'Address'],
            ['col' => 'TELE2',      'label' => 'Telephone 2',  'type' => 'text',   'required' => false, 'section' => 'Address'],
            ['col' => 'TELE3',      'label' => 'Telephone 3',  'type' => 'text',   'required' => false, 'section' => 'Address'],
            ['col' => 'FAX',        'label' => 'Fax',          'type' => 'text',   'required' => false, 'section' => 'Address'],
            ['col' => 'WEB_SITE',   'label' => 'Website',      'type' => 'text',   'required' => false, 'section' => 'Address', 'wide' => true, 'keepCase' => true],
            // The logo file sits on the old EPP server (assets/comp logo/<code>.jpg): shown, not uploaded here.
            ['col' => 'LOGO_URL',   'label' => 'Logo',         'type' => 'text',   'required' => false, 'section' => 'Address', 'readonly' => true],
        ],
    ],
    'site' => [
        'title'     => 'Site',
        'proc'      => ['site.php', 'edit_site.php'],
        'table'     => 'BCS_SITE',
        'key'       => 'SITE_CODE',
        'keyLabel'  => 'Site Code',
        'newStatus' => 'A',
        // The old page blanked MODEM, STAN_CODE, CASH_CODE, HOL_TBLNO, UDF1/2, CHG_TERM, SH_DESCR and
        // SITE_CODE_ACCT on every save (they aren't on the form) and set the status back to A: both are kept now.
        'fields'    => [
            ['col' => 'DESCR',          'label' => 'Description',        'type' => 'text',   'required' => true,  'section' => 'General Information', 'wide' => true],
            ['col' => 'SITE_TYPE',      'label' => 'Site Type',          'type' => 'select', 'required' => true,  'section' => 'General Information', 'options' => 'siteType'],
            ['col' => 'FIN_ENTITY',     'label' => 'Company',            'type' => 'select', 'required' => true,  'section' => 'General Information', 'options' => 'finent', 'wide' => true],
            ['col' => 'DOC_PREFIX',     'label' => 'Document Prefix',    'type' => 'text',   'required' => true,  'section' => 'General Information'],
            ['col' => 'PAY_TABLE',      'label' => 'Pay Table',          'type' => 'select', 'required' => false, 'section' => 'General Information', 'options' => 'payTable'],
            ['col' => 'SITE_CODE_CONS', 'label' => 'Consolidation Site', 'type' => 'select', 'required' => true,  'section' => 'General Information', 'options' => 'consSite'],
            ['col' => 'ADD1',           'label' => 'Address 1',          'type' => 'text',   'required' => true,  'section' => 'Address'],
            ['col' => 'ADD2',           'label' => 'Address 2',          'type' => 'text',   'required' => true,  'section' => 'Address'],
            ['col' => 'ADD3',           'label' => 'Address 3',          'type' => 'text',   'required' => false, 'section' => 'Address'],
            ['col' => 'CITY',           'label' => 'City',               'type' => 'text',   'required' => false, 'section' => 'Address'],
            ['col' => 'PIN',            'label' => 'Pincode',            'type' => 'text',   'required' => false, 'section' => 'Address', 'format' => 'pin'],
            ['col' => 'STATE_CODE',     'label' => 'State',              'type' => 'select', 'required' => true,  'section' => 'Address', 'options' => 'state'],
            ['col' => 'AREA_CODE',      'label' => 'GST State',          'type' => 'select', 'required' => true,  'section' => 'Address', 'options' => 'gstState'],
            ['col' => 'GEO_LOC',        'label' => 'Zone',               'type' => 'select', 'required' => false, 'section' => 'Address', 'options' => 'zone'],
            ['col' => 'TELE1',          'label' => 'Telephone 1',        'type' => 'text',   'required' => true,  'section' => 'Address'],
            ['col' => 'TELE2',          'label' => 'Telephone 2',        'type' => 'text',   'required' => false, 'section' => 'Address'],
            ['col' => 'TELE3',          'label' => 'Telephone 3',        'type' => 'text',   'required' => false, 'section' => 'Address'],
            ['col' => 'EMAIL_ADDR',     'label' => 'Email Address',      'type' => 'text',   'required' => false, 'section' => 'Address', 'keepCase' => true, 'format' => 'email'],
            // FAX is no longer on the form (kept as it is on save).
        ],
    ],
    'location' => [
        'title'     => 'Location',
        'proc'      => 'edit_location.php',
        'table'     => 'BCS_LOCATION',
        'key'       => 'LOC_CODE',
        'keyLabel'  => 'Location Code',
        'newStatus' => 'A',
        'chgName'   => true,
        // Set once when adding (as the old master_data.php did). The old location.php blanked these and the site on
        // every save (they aren't on the form) and set the status back to A: all are kept now.
        'insertFromCode' => ['SH_DESCR'],
        'insertFixed'    => ['LOC_TYPE' => 'N', 'ONE_ITEM' => 'N', 'CAPACITY' => '999999999', 'LOC_GROUP' => 'X', 'TEMP' => 'N'],
        'fields'    => [
            ['col' => 'DESCR',    'label' => 'Description',      'type' => 'text',   'required' => true],
            ['col' => 'INV_STAT', 'label' => 'Inventory Status', 'type' => 'select', 'required' => true, 'options' => 'invStat'],
            ['col' => 'USABLE',   'label' => 'Usable',           'type' => 'select', 'required' => true, 'options' => 'yesNo'],
        ],
    ],
    'pricecat' => [
        'title'    => 'Pricelist Category',
        'proc'     => 'price_cat.php',
        'table'    => 'BCS_PRICE_CATEGORY',
        'key'      => 'CAT_ID',
        'autoKey'  => true,
        'listCols' => ['CAT_CODE', 'CAT_DESCR'],
        'chgName'  => true,
        // As the old page: the code is unique (its checkExist), and can be changed (the pricelists use CAT_ID).
        'fields'   => [
            ['col' => 'CAT_CODE',  'label' => 'Category Code', 'type' => 'text', 'required' => true, 'unique' => true],
            ['col' => 'CAT_DESCR', 'label' => 'Description',   'type' => 'text', 'required' => true, 'keepCase' => true],
        ],
    ],
    'assetloc' => [
        'title'      => 'Asset Location',
        'proc'       => 'asset_location.php',
        'table'      => 'BCS_ASSET_LOCATION',
        'key'        => 'ID',
        'autoKey'    => true,
        'listCols'   => ['ALOC_CODE', 'DESCR'],
        'chgName'    => true,
        // As the old page: new locations are saved 'N' at the EPP site chosen (changes keep both). The asset pages
        // pick a location by its ALOC_CODE, so the code is unique here (the old page didn't check).
        'newStatus'  => 'N',
        'insertSite' => ['SITE_CODE'],
        'fields'     => [
            ['col' => 'ALOC_CODE', 'label' => 'Asset Location', 'type' => 'text', 'required' => true, 'unique' => true],
            ['col' => 'ALOC_TYPE', 'label' => 'Location Type',  'type' => 'text', 'required' => true],
            ['col' => 'DESCR',     'label' => 'Description',    'type' => 'text', 'required' => true, 'keepCase' => true, 'wide' => true],
        ],
    ],
];

/** The kind the request names; 400 when unknown, 403 without the screen. Returns its config. */
function eppCtKind($kind, string $empCode): array
{
    $kind = strtolower(trim((string)$kind));
    if (!isset(EPP_CT_CONFIG[$kind])) {
        apiResponse(false, "Invalid master.", null, 400);
    }
    $cfg = EPP_CT_CONFIG[$kind] + [
        'kind' => $kind, 'autoKey' => false, 'listCols' => null,
        'chgOn' => 'CHG_ON', 'chgBy' => 'CHG_BY', 'newStatus' => 'A', 'insertFromCode' => [], 'insertSysdate' => [],
        'insertFixed' => [], 'chgName' => false, 'insertSite' => [],
    ];

    // The screen's menu proc (or any of them, when more than one name is possible).
    $binds = [':p_emp_code' => $empCode];
    $likes = [];
    foreach ((array)$cfg['proc'] as $i => $proc) {
        $binds[":p_proc{$i}"] = $proc . '%';
        $likes[] = "LOWER(TRIM(F.PROC)) LIKE :p_proc{$i}";
    }
    $access = multiRec(
        "SELECT 1 AS OK
           FROM BCS_USER_RIGHTS B
           JOIN BCS_PROFILE_MENU C ON C.PROFILE_ID = B.PROFILE_ID AND C.STATUS = 'A'
           JOIN BCS_SUBMENU F ON F.ID = C.SUB_MENU_ID AND F.STATUS = 'A'
          WHERE TRIM(B.USER_CODE) = :p_emp_code AND NVL(B.STATUS, 'A') = 'A'
            AND (" . implode(' OR ', $likes) . ")
            AND ROWNUM = 1",
        $binds
    );
    if (empty($access)) {
        apiResponse(false, "You don't have access to {$cfg['title']}.", null, 403);
    }

    return eppCtWithColumns($cfg);
}

/** Adds the dictionary facts (size, NOT NULL) to the key and fields; drops fields not in the table. */
function eppCtWithColumns(array $cfg): array
{
    $cols = [];
    foreach (multiRec(
        "SELECT COLUMN_NAME, DATA_TYPE, CHAR_LENGTH, DATA_PRECISION, DATA_SCALE, NULLABLE FROM ALL_TAB_COLUMNS
          WHERE TABLE_NAME = :p_tab AND OWNER = SYS_CONTEXT('USERENV', 'CURRENT_SCHEMA')",
        [':p_tab' => $cfg['table']]
    ) as $c) {
        $cols[$c['COLUMN_NAME']] = $c;
    }

    $cfg['keyMax'] = (int)($cols[$cfg['key']]['CHAR_LENGTH'] ?? 0) ?: null;
    $cfg['hasChg'] = isset($cols[$cfg['chgOn']], $cols[$cfg['chgBy']]);
    $cfg['hasStatus'] = isset($cols['STATUS']);
    $cfg['chgByMax'] = (int)($cols[$cfg['chgBy']]['CHAR_LENGTH'] ?? 0) ?: null;

    $fields = [];
    foreach ($cfg['fields'] as $f) {
        $c = $cols[$f['col']] ?? null;
        if (!$c) {
            continue;
        }
        $f['required'] = empty($f['readonly']) && ($f['required'] || $c['NULLABLE'] === 'N');
        $f['max'] = (int)$c['CHAR_LENGTH'] ?: null;
        if ($f['type'] === 'number') {
            $f['digits'] = (int)$c['DATA_PRECISION'] ?: ($f['digits'] ?? 10);
            $f['max'] = $f['digits'];
        } elseif ($f['type'] === 'decimal') {
            // Decimals: the column's scale when it has one; whole digits: precision - scale.
            if ($c['DATA_SCALE'] !== null && $c['DATA_SCALE'] !== '' && (int)$c['DATA_PRECISION'] > 0) {
                $f['scale'] = (int)$c['DATA_SCALE'];
                $f['digits'] = max(1, (int)$c['DATA_PRECISION'] - (int)$c['DATA_SCALE']);
            } else {
                $f['digits'] = $f['digits'] ?? 12;
            }
            $f['max'] = $f['digits'] + ($f['scale'] > 0 ? $f['scale'] + 1 : 0);
        }
        $fields[] = $f;
    }
    $cfg['fields'] = $fields;
    $cfg['insertFromCode'] = array_values(array_filter($cfg['insertFromCode'], fn($c) => isset($cols[$c])));
    $cfg['insertFixed'] = array_intersect_key($cfg['insertFixed'], $cols);
    $cfg['insertSysdate'] = array_values(array_filter($cfg['insertSysdate'], fn($c) => isset($cols[$c])));
    $cfg['insertSite'] = array_values(array_filter($cfg['insertSite'], fn($c) => isset($cols[$c])));

    // List label: the configured columns that exist (else the key and DESCR).
    $listCols = array_values(array_filter($cfg['listCols'] ?? [], fn($c) => isset($cols[$c])));
    $cfg['listCols'] = $listCols ?: [$cfg['key'], 'DESCR'];

    return $cfg;
}

/** Records for the picker: [{code, label}]. Codes are kept exactly as stored. */
function eppCtList(array $cfg): array
{
    [$first, $second] = array_pad($cfg['listCols'], 2, null);
    $rows = multiRec(
        "SELECT {$cfg['key']} AS CODE, {$first} AS L1" . ($second ? ", {$second} AS L2" : "") . "
           FROM {$cfg['table']} ORDER BY {$first}, {$cfg['key']}"
    );
    return array_map(function ($r) {
        $l1 = trim((string)$r['L1']);
        $l2 = trim((string)($r['L2'] ?? ''));
        return [
            'code'  => (string)$r['CODE'],
            'label' => ($l1 === '' ? '(blank)' : $l1) . ($l2 !== '' ? ' - ' . $l2 : ''),
        ];
    }, $rows ?: []);
}

/** The finance entity of the EPP site chosen for this login ('' when none). */
function eppCtFinEntity(): string
{
    $site = (string)($_SESSION['epp_context']['site'] ?? '');
    if ($site === '') {
        return '';
    }
    $row = multiRec("SELECT FIN_ENTITY FROM BCS_SITE WHERE SITE_CODE = :p_site", [':p_site' => $site]);
    return trim((string)($row[0]['FIN_ENTITY'] ?? ''));
}

/** Options for the select fields the config uses: {name: [{value, label}]}. */
function eppCtOptions(array $cfg): array
{
    $needed = array_unique(array_filter(array_column($cfg['fields'], 'options')));
    $out = [];
    foreach ($needed as $name) {
        switch ($name) {
            case 'country':
                $rows = multiRec("SELECT COUNT_CODE AS V, DESCR AS D FROM BCS_COUNTRY WHERE STATUS = 'A' ORDER BY COUNT_CODE");
                break;
            case 'currency':
                $rows = multiRec("SELECT CURR_CODE AS V, DESCR AS D FROM BCS_CURRENCY WHERE STATUS = 'A' ORDER BY CURR_CODE");
                break;
            case 'state':
                $rows = multiRec("SELECT STATE_CODE AS V, DESCR AS D FROM BCS_STATE WHERE STATUS = 'A' ORDER BY STATE_CODE");
                break;
            case 'area':
                // BCS_AREA_CODE (listed once per code: it can repeat per finance entity), plus the
                // area codes states already use: the area table may be empty or incomplete (it is
                // empty on EPPTEST, while states use 47 codes), so an existing area stays selectable.
                $rows = multiRec(
                    "SELECT V, MAX(D) AS D FROM (
                         SELECT TRIM(AREA_CODE) AS V, AREA_DESC AS D FROM BCS_AREA_CODE
                         UNION ALL
                         SELECT DISTINCT TRIM(AREA_CODE), NULL FROM BCS_STATE WHERE TRIM(AREA_CODE) IS NOT NULL
                     ) GROUP BY V ORDER BY V"
                );
                break;
            case 'priceList':
            case 'priceListClg':
                // As before: active price lists of the login's finance entity; base D (CLG: B or D).
                $bases = $name === 'priceList' ? "BASE = 'D'" : "BASE IN ('B', 'D')";
                $finEntity = eppCtFinEntity();
                $rows = multiRec(
                    "SELECT DISTINCT PRICE_LIST AS V, NULL AS D FROM BCS_PRICE_LIST
                      WHERE STATUS = 'A' AND {$bases}"
                        . ($finEntity !== '' ? " AND FINENT = :p_fin" : "") . "
                      ORDER BY 1",
                    $finEntity !== '' ? [':p_fin' => $finEntity] : []
                );
                break;
            case 'location':
                $rows = multiRec("SELECT LOC_CODE AS V, SH_DESCR AS D FROM BCS_LOCATION WHERE STATUS = 'A' ORDER BY LOC_CODE");
                break;
            case 'invStat':
                $rows = multiRec("SELECT INV_STAT AS V, DESCR AS D FROM BCS_INVSTAT ORDER BY INV_STAT");
                break;
            case 'tranSeq':
                // Transaction types: the references set up in BCS_TRAN_SEQ (listed once each).
                $rows = multiRec(
                    "SELECT TRIM(TRAN_REF) AS V, MIN(TRAN_DESC) AS D FROM BCS_TRAN_SEQ
                      WHERE TRIM(TRAN_REF) IS NOT NULL GROUP BY TRIM(TRAN_REF) ORDER BY 1"
                );
                break;
            case 'round':
                $rows = [['V' => 'N', 'D' => 'None'], ['V' => 'X', 'D' => 'Next'], ['V' => 'R', 'D' => 'Near'], ['V' => 'P', 'D' => 'Previous']];
                break;
            case 'yesNo':
                $rows = [['V' => 'Y', 'D' => 'Yes'], ['V' => 'N', 'D' => 'No']];
                break;
            case 'finent':
                $rows = multiRec("SELECT FIN_ENTITY AS V, DESCR AS D FROM BCS_FINENT WHERE STATUS = 'A' ORDER BY DESCR");
                break;
            case 'siteType':
                $rows = [['V' => 'B', 'D' => 'Branch'], ['V' => 'D', 'D' => 'DD'], ['V' => 'F', 'D' => 'Factory'],
                         ['V' => 'H', 'D' => 'Head Office'], ['V' => 'M', 'D' => 'MM']];
                break;
            case 'zone':
                $rows = [['V' => 'E', 'D' => 'East'], ['V' => 'W', 'D' => 'West'], ['V' => 'S', 'D' => 'South'], ['V' => 'N', 'D' => 'North']];
                break;
            case 'payTable':
                $rows = multiRec("SELECT PTAB_CODE AS V, PTAB_DESC AS D FROM BCS_PAY_TABLE ORDER BY PTAB_CODE");
                break;
            case 'gstState':
                $rows = multiRec("SELECT GSTAT_CODE AS V, GSTAT_DESC AS D FROM BCS_GST_STATES ORDER BY GSTAT_DESC");
                break;
            case 'consSite':
                // As before: the sites of the login's company (all active sites when it isn't known).
                $finEntity = eppCtFinEntity();
                $rows = multiRec(
                    "SELECT SITE_CODE AS V, DESCR AS D FROM BCS_SITE"
                        . ($finEntity !== '' ? " WHERE FIN_ENTITY = :p_fin" : " WHERE STATUS = 'A'") . " ORDER BY SITE_CODE",
                    $finEntity !== '' ? [':p_fin' => $finEntity] : []
                );
                break;
            default:
                $rows = [];
        }
        $out[$name] = array_map(fn($r) => [
            'value' => trim((string)$r['V']),
            'label' => in_array($name, ['yesNo', 'round'], true)
                ? $r['D']
                : trim((string)$r['V']) . (trim((string)$r['D']) !== '' ? ' - ' . trim((string)$r['D']) : ''),
        ], $rows ?: []);
    }
    return $out;
}

/** A row's field values: {COL: value}, trimmed; decimals as typed (".5" from Oracle -> "0.500000"), as the old page showed them. */
function eppCtValues(array $cfg, array $r): array
{
    $values = [];
    $decimals = array_column(array_filter($cfg['fields'], fn($f) => $f['type'] === 'decimal'), 'scale', 'col');
    foreach (array_column($cfg['fields'], 'col') as $col) {
        $value = trim((string)($r[$col] ?? ''));
        if (isset($decimals[$col]) && $value !== '' && is_numeric($value)) {
            $value = number_format((float)$value, $decimals[$col], '.', '');
        }
        $values[$col] = $value;
    }
    return $values;
}

/** Who changed a record: the user code, or the name when the config asks for it (chgName). */
function eppCtChgBy(array $cfg): string
{
    return $cfg['chgName'] ? "NVL(GET_EMP_NAME({$cfg['chgBy']}), {$cfg['chgBy']})" : $cfg['chgBy'];
}

/** Every record with its values, in the picker's order (the table view): [{code, values, changedOn, changedBy, changedKey}]. */
function eppCtRows(array $cfg): array
{
    $cols = array_column($cfg['fields'], 'col');
    $first = $cfg['listCols'][0];
    $extra = $cfg['hasChg']
        ? ", TO_CHAR({$cfg['chgOn']}, 'DD-Mon-YYYY') AS CHG_ON_TXT, " . eppCtChgBy($cfg) . " AS CHG_BY_TXT,
             TO_CHAR({$cfg['chgOn']}, 'YYYYMMDDHH24MISS') AS CHG_KEY"
        : "";
    $rows = multiRec(
        "SELECT {$cfg['key']} AS CODE" . ($cols ? ", " . implode(', ', $cols) : "") . "{$extra}
           FROM {$cfg['table']} ORDER BY {$first}, {$cfg['key']}"
    );
    return array_map(fn($r) => [
        'code'      => (string)$r['CODE'],
        'values'    => eppCtValues($cfg, $r),
        'changedOn' => (string)($r['CHG_ON_TXT'] ?? ''),
        'changedBy' => trim((string)($r['CHG_BY_TXT'] ?? '')),
        'changedKey' => (string)($r['CHG_KEY'] ?? ''), // sorts by last change
    ], $rows ?: []);
}

/** One record: {code, values: {COL: value}, changedOn, changedBy, status}; null when not found. */
function eppCtGet(array $cfg, string $code): ?array
{
    $cols = array_column($cfg['fields'], 'col');
    $extra = ($cfg['hasChg'] ? ", TO_CHAR({$cfg['chgOn']}, 'DD-Mon-YYYY') AS CHG_ON_TXT, " . eppCtChgBy($cfg) . " AS CHG_BY_TXT" : "")
        . ($cfg['hasStatus'] ? ", STATUS" : "");
    $where = $cfg['autoKey'] ? "TO_CHAR({$cfg['key']}) = :p_code" : "{$cfg['key']} = :p_code";
    $rows = multiRec(
        "SELECT {$cfg['key']} AS CODE" . ($cols ? ", " . implode(', ', $cols) : "") . "{$extra}
           FROM {$cfg['table']} WHERE {$where}",
        [':p_code' => $code]
    );
    if (empty($rows)) {
        return null;
    }
    $r = $rows[0];

    return [
        'code'      => (string)$r['CODE'],
        'values'    => eppCtValues($cfg, $r),
        'changedOn' => (string)($r['CHG_ON_TXT'] ?? ''),
        'changedBy' => trim((string)($r['CHG_BY_TXT'] ?? '')),
        'status'    => trim((string)($r['STATUS'] ?? '')),
    ];
}

/** Runs one bound statement without committing; returns the rows changed. Throws on failure. */
function eppCtExec(string $sql, array &$binds, array $out = []): int
{
    global $sql___func___con;

    $stmt = oci_parse($sql___func___con, $sql);
    if (!$stmt) {
        throw new RuntimeException(oci_error($sql___func___con)['message'] ?? 'Unable to prepare the query.');
    }
    foreach ($binds as $name => $value) {
        oci_bind_by_name($stmt, $name, $binds[$name], in_array($name, $out, true) ? 40 : -1);
    }
    if (!oci_execute($stmt, OCI_NO_AUTO_COMMIT)) {
        $error = oci_error($stmt);
        oci_free_statement($stmt);
        throw new RuntimeException($error['message'] ?? 'Unable to save.');
    }
    $count = oci_num_rows($stmt);
    oci_free_statement($stmt);

    return $count;
}

/** The config as the page needs it (no table / column internals beyond field names). */
function eppCtPublic(array $cfg): array
{
    return [
        'kind'     => $cfg['kind'],
        'title'    => $cfg['title'],
        'autoKey'  => $cfg['autoKey'],
        'keyLabel' => $cfg['keyLabel'] ?? null,
        'keyMax'   => $cfg['keyMax'],
        'fields'   => array_map(fn($f) => [
            'name'     => $f['col'],
            'label'    => $f['label'],
            'type'     => $f['type'],
            'required' => $f['required'],
            'max'      => $f['max'],
            'scale'    => $f['scale'] ?? null,
            'options'  => $f['options'] ?? null,
            'section'  => $f['section'] ?? null,
            'wide'     => !empty($f['wide']),
            'keepCase' => !empty($f['keepCase']),
            'format'   => $f['format'] ?? null,
            'readonly' => !empty($f['readonly']),
        ], $cfg['fields']),
    ];
}
