<?php
/*
 * EPP > Accounts > Masters: the price lists (BCS_PRICE_LIST headers, BCS_PRICE_LIST_DETAILS slabs,
 * BCS_PLIST_NAMES descriptions; the IDs come from the tables' triggers).
 *
 *   kind      old page                  BASE  slabs
 *   base      price_list.php            B     added Unconfirmed (N), Confirm makes them Active
 *   special   price_list_special.php    S     added Active
 *   derived   derived_price_list.php    D     made from a base list by utility_proc.gen_base_drv_plist
 *   budgeted  budgeted_price_list.php   G     one List slab per item (lots 00-ZZ)
 *
 * The old Special and Budgeted pages saved new headers as 'D' and 'P', which their own pickers
 * (S, G) never listed; here each kind saves its own code.
 * Base lists are the ones named in BCS_FINENT_PARAMS 'MRP_PLIST' for the companies of the user's
 * sites, and their items are the items of the user's sites, as the old page.
 * Access: the user's EPP profiles have the kind's screen.
 */

require_once __DIR__ . "/acctCommon.php";

const EPP_PL_KINDS = [
    'base'     => ['proc' => 'price_list.php', 'screen' => 'Price List', 'base' => 'B'],
    'special'  => ['proc' => 'price_list_special.php', 'screen' => 'Special Price List', 'base' => 'S'],
    'derived'  => ['proc' => 'derived_price_list.php', 'screen' => 'Derived Price List', 'base' => 'D'],
    'budgeted' => ['proc' => 'budgeted_price_list.php', 'screen' => 'Budgeted Price List', 'base' => 'G'],
];
const EPP_PL_LIST_TYPES = [['value' => 'B', 'label' => 'Batch'], ['value' => 'L', 'label' => 'List']];
const EPP_PL_TABLES = ['BCS_PRICE_LIST', 'BCS_PRICE_LIST_DETAILS'];
const EPP_PL_FAR = "DATE '3000-12-31'";

/** The request's kind (stops when unknown) after checking the user's access to its screen. */
function eppPlKind(string $empCode, $kind): string
{
    $kind = (string)$kind;
    if (!isset(EPP_PL_KINDS[$kind])) {
        apiResponse(false, "Unknown price list screen.", null, 400);
    }
    eppItemAccess($empCode, EPP_PL_KINDS[$kind]['proc'], EPP_PL_KINDS[$kind]['screen']);
    return $kind;
}

function eppPlSizes(): array
{
    static $sizes = null;
    return $sizes ??= eppAcSizes(EPP_PL_TABLES);
}

/** The user's active sites (codes). */
function eppPlUserSites(string $empCode): array
{
    return array_map(fn($r) => trim((string)$r['SITE_CODE']), multiRec(
        "SELECT DISTINCT U.SITE_CODE FROM BCS_USER_SITE U JOIN BCS_SITE S ON S.SITE_CODE = U.SITE_CODE
          WHERE TRIM(U.USER_ID) = :p_emp AND NVL(U.STATUS, 'A') = 'A' AND S.STATUS = 'A'",
        [':p_emp' => $empCode]
    ) ?: []);
}

/** "S.SITE_CODE IN (:p_s0, ...)" with its binds, for the user's sites ("1 = 0" when none). */
function eppPlSiteFilter(string $empCode, string $col, array &$binds): string
{
    $sites = eppPlUserSites($empCode);
    if (!$sites) {
        return "1 = 0";
    }
    $names = [];
    foreach ($sites as $i => $s) {
        $binds[":p_s{$i}"] = $s;
        $names[] = ":p_s{$i}";
    }
    return "{$col} IN (" . implode(', ', $names) . ")";
}

/**
 * Price lists of a kind: [{ value, label, saved, ratio, status }]. saved = it has a header.
 * Base: the MRP lists of the companies of the user's sites, saved or not.
 */
function eppPlLists(string $empCode, string $kind): array
{
    if ($kind === 'base') {
        $binds = [];
        $sites = eppPlSiteFilter($empCode, 'S.SITE_CODE', $binds);
        $rows = multiRec(
            "SELECT DISTINCT TRIM(P.PARAM_VALUE) AS CODE, N.PLST_DESC, H.PRICE_LIST AS SAVED, H.RATIO, H.STATUS
               FROM BCS_FINENT_PARAMS P
               JOIN BCS_SITE S ON TRIM(S.FIN_ENTITY) = TRIM(P.FIN_ENTITY)
               LEFT JOIN BCS_PLIST_NAMES N ON N.PLST_CODE = TRIM(P.PARAM_VALUE)
               LEFT JOIN BCS_PRICE_LIST H ON H.PRICE_LIST = TRIM(P.PARAM_VALUE)
              WHERE P.PARAM_NAME = 'MRP_PLIST' AND {$sites}
              ORDER BY 1",
            $binds
        );
    } else {
        $rows = multiRec(
            "SELECT H.PRICE_LIST AS CODE, N.PLST_DESC, H.PRICE_LIST AS SAVED, H.RATIO, H.STATUS
               FROM BCS_PRICE_LIST H
               LEFT JOIN (SELECT PLST_CODE, MAX(PLST_DESC) AS PLST_DESC FROM BCS_PLIST_NAMES GROUP BY PLST_CODE) N ON N.PLST_CODE = H.PRICE_LIST
              WHERE H.BASE = :p_base
              ORDER BY 1",
            [':p_base' => EPP_PL_KINDS[$kind]['base']]
        );
    }
    $out = [];
    foreach ($rows ?: [] as $r) {
        $code = trim((string)$r['CODE']);
        if ($code === '' || isset($out[$code])) {
            continue;
        }
        $desc = trim((string)($r['PLST_DESC'] ?? ''));
        $out[$code] = [
            'value'  => $code,
            'label'  => $code . ($desc !== '' ? " - {$desc}" : ''),
            'saved'  => trim((string)($r['SAVED'] ?? '')) !== '',
            'ratio'  => $r['RATIO'] === null ? '' : eppPlNum($r['RATIO']),
            'status' => trim((string)($r['STATUS'] ?? '')),
        ];
    }
    return array_values($out);
}

/** The list of the kind, or stops (404) when it is not one of the kind's lists. */
function eppPlList(string $empCode, string $kind, $code): array
{
    $code = eppItemText($code);
    foreach (eppPlLists($empCode, $kind) as $l) {
        if ($l['value'] === $code) {
            return $l;
        }
    }
    apiResponse(false, "This price list isn't available here. Please reload.", null, 404);
}

/** Oracle number as text: "12.5", ".5" -> "0.5". */
function eppPlNum($n): string
{
    $s = (string)$n;
    if ($s === '') {
        return '';
    }
    if ($s[0] === '.') {
        $s = '0' . $s;
    } elseif (strpos($s, '-.') === 0) {
        $s = '-0' . substr($s, 1);
    }
    return $s;
}

/** Divisions (BCS_ITEM.PHY_ATTRIB_4): [{value, label}]. */
function eppPlDivisions(): array
{
    return array_map(fn($r) => ['value' => $r['V'], 'label' => $r['V']], multiRec(
        "SELECT DISTINCT TRIM(PHY_ATTRIB_4) AS V FROM BCS_ITEM WHERE TRIM(PHY_ATTRIB_4) IS NOT NULL ORDER BY 1"
    ) ?: []);
}

/** Categories of a division (TRIM(PHY_ATTRIB_2)): [{value, label}]. */
function eppPlCategories(string $division): array
{
    return array_map(fn($r) => ['value' => $r['V'], 'label' => $r['V']], multiRec(
        "SELECT DISTINCT TRIM(PHY_ATTRIB_2) AS V FROM BCS_ITEM
          WHERE TRIM(PHY_ATTRIB_4) = :p_div AND TRIM(PHY_ATTRIB_2) IS NOT NULL ORDER BY 1",
        [':p_div' => $division]
    ) ?: []);
}

/** A "YYYY-MM-DD" date, or '' when $value is empty; false when it is not a valid date. */
function eppPlDate($value)
{
    $value = trim((string)$value);
    if ($value === '') {
        return '';
    }
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
        return false;
    }
    return $value;
}

/** SQL for a "YYYY-MM-DD" bind (empty = NULL). */
function eppPlDateSql(string $bind): string
{
    return "TO_DATE({$bind}, 'YYYY-MM-DD')";
}

/** A slab row as the screens use it. */
function eppPlSlabRow(array $r): array
{
    return [
        'id'       => (string)$r['ID'],
        'slab'     => (string)$r['SLAB_NO'],
        'listType' => trim((string)$r['LIST_TYPE']),
        'effFrom'  => (string)($r['EFF_FROM'] ?? ''),
        'effTo'    => (string)($r['EFF_TO'] ?? ''),
        'lotFrom'  => (string)($r['LOT_NO_FROM'] ?? ''),
        'lotTo'    => (string)($r['LOT_NO_TO'] ?? ''),
        'rate'     => eppPlNum($r['RATE'] ?? ''),
        'unit'     => trim((string)($r['UNIT'] ?? '')),
        'status'   => trim((string)($r['STATUS'] ?? '')),
    ];
}

const EPP_PL_SLAB_COLS = "D.ID, D.SLAB_NO, D.LIST_TYPE, TO_CHAR(D.EFF_FROM, 'YYYY-MM-DD') AS EFF_FROM, TO_CHAR(D.EFF_TO, 'YYYY-MM-DD') AS EFF_TO,
                          D.LOT_NO_FROM, D.LOT_NO_TO, D.RATE, D.UNIT, D.STATUS";

/** Every slab of an item in a list, by slab: [slab rows]. */
function eppPlSlabs(string $list, string $item): array
{
    return array_map('eppPlSlabRow', multiRec(
        "SELECT " . EPP_PL_SLAB_COLS . " FROM BCS_PRICE_LIST_DETAILS D
          WHERE D.PRICE_LIST = :p_pl AND D.ITEM_CODE = :p_item ORDER BY D.SLAB_NO, D.ID",
        [':p_pl' => $list, ':p_item' => $item]
    ) ?: []);
}

/**
 * Items of the screen for a division (and category): the user's site items (base) or every
 * site item (special), each with its latest slab in the list, its slab count and unconfirmed count.
 * [{ itemCode, descr, itemSer, unit (at the chosen site, else any), slabs, pending, last: slab row | null }]
 */
function eppPlItems(string $empCode, string $kind, string $list, string $division, string $category): array
{
    $binds = [':p_pl' => $list, ':p_div' => $division, ':p_cat' => $category, ':p_site' => (string)($_SESSION['epp_context']['site'] ?? '')];
    $siteCond = $kind === 'base' ? eppPlSiteFilter($empCode, 'S.SITE_CODE', $binds) : '1 = 1';
    $rows = multiRec(
        "SELECT A.ITEM_CODE, A.DESCR, A.ITEM_SER, A.SITE_UNIT, " . EPP_PL_SLAB_COLS . ", NVL(C.CNT, 0) AS CNT, NVL(C.PENDING, 0) AS PENDING
           FROM (SELECT I.ITEM_CODE, MAX(I.DESCR) AS DESCR, MAX(I.ITEM_SER) AS ITEM_SER,
                        NVL(MAX(CASE WHEN S.SITE_CODE = :p_site THEN S.UNIT END), MAX(S.UNIT)) AS SITE_UNIT
                   FROM BCS_SITE_ITEMS S JOIN BCS_ITEM I ON I.ITEM_CODE = S.ITEM_CODE
                  WHERE {$siteCond} AND TRIM(I.PHY_ATTRIB_4) = :p_div
                    AND (:p_cat IS NULL OR TRIM(I.PHY_ATTRIB_2) = :p_cat)
                  GROUP BY I.ITEM_CODE) A
           LEFT JOIN (SELECT X.*, ROW_NUMBER() OVER (PARTITION BY X.ITEM_CODE ORDER BY X.SLAB_NO DESC, X.ID DESC) AS RN
                        FROM BCS_PRICE_LIST_DETAILS X WHERE X.PRICE_LIST = :p_pl) D
                  ON D.ITEM_CODE = A.ITEM_CODE AND D.RN = 1
           LEFT JOIN (SELECT ITEM_CODE, COUNT(*) AS CNT, SUM(CASE WHEN STATUS = 'N' THEN 1 ELSE 0 END) AS PENDING
                        FROM BCS_PRICE_LIST_DETAILS WHERE PRICE_LIST = :p_pl GROUP BY ITEM_CODE) C
                  ON C.ITEM_CODE = A.ITEM_CODE
          ORDER BY A.DESCR, A.ITEM_CODE",
        $binds
    );
    return array_map(fn($r) => [
        'itemCode' => trim((string)$r['ITEM_CODE']),
        'descr'    => trim((string)($r['DESCR'] ?? '')),
        'itemSer'  => trim((string)($r['ITEM_SER'] ?? '')),
        'unit'     => trim((string)($r['SITE_UNIT'] ?? '')),
        'slabs'    => (int)$r['CNT'],
        'pending'  => (int)$r['PENDING'],
        'last'     => $r['ID'] === null ? null : eppPlSlabRow($r),
    ], $rows ?: []);
}

/** The item is one the screen may price (base: an item of the user's sites; else any site item). */
function eppPlItemAllowed(string $empCode, string $kind, string $item, string $finEntity = ''): bool
{
    $binds = [':p_item' => $item];
    $cond = '1 = 1';
    if ($kind === 'base') {
        $cond = eppPlSiteFilter($empCode, 'S.SITE_CODE', $binds);
        if ($finEntity !== '') {
            $cond .= " AND TRIM(T.FIN_ENTITY) = :p_fin";
            $binds[':p_fin'] = $finEntity;
        }
    }
    return !empty(multiRec(
        "SELECT 1 AS OK FROM BCS_SITE_ITEMS S JOIN BCS_SITE T ON T.SITE_CODE = S.SITE_CODE
          WHERE S.ITEM_CODE = :p_item AND {$cond} AND ROWNUM = 1",
        $binds
    ));
}

/** Company of a list: its header's, else its BCS_PLIST_NAMES row's. */
function eppPlFinEntity(string $list): string
{
    $row = multiRec(
        "SELECT NVL((SELECT MAX(TRIM(FINENT)) FROM BCS_PRICE_LIST WHERE PRICE_LIST = :p_pl),
                    (SELECT MAX(TRIM(FIN_ENTITY)) FROM BCS_PLIST_NAMES WHERE PLST_CODE = :p_pl)) AS F FROM DUAL",
        [':p_pl' => $list]
    );
    return (string)($row[0]['F'] ?? '');
}

/** Unit of an item at a site (BCS_SITE_ITEMS.UNIT), else at any site. */
function eppPlSiteUnit(string $item, string $site): string
{
    $row = multiRec(
        "SELECT NVL(MAX(CASE WHEN SITE_CODE = :p_site THEN UNIT END), MAX(UNIT)) AS U FROM BCS_SITE_ITEMS WHERE ITEM_CODE = :p_item",
        [':p_item' => $item, ':p_site' => $site]
    );
    return trim((string)($row[0]['U'] ?? ''));
}

/**
 * Checks a slab {listType, effFrom, effTo, lotFrom, lotTo, rate}; returns [clean values, errors by field].
 */
function eppPlCheckSlab(array $in): array
{
    $sizes = eppPlSizes()['BCS_PRICE_LIST_DETAILS'] ?? [];
    $s = [
        'listType' => eppItemText($in['listType'] ?? ''),
        'effFrom'  => eppPlDate($in['effFrom'] ?? ''),
        'effTo'    => eppPlDate($in['effTo'] ?? ''),
        'lotFrom'  => eppItemText($in['lotFrom'] ?? ''),
        'lotTo'    => eppItemText($in['lotTo'] ?? ''),
        'rate'     => trim((string)($in['rate'] ?? '')),
    ];
    $e = [];
    if (!in_array($s['listType'], ['B', 'L'], true)) {
        $e['listType'] = "Please select the list type.";
    }
    if ($s['effFrom'] === false) {
        $e['effFrom'] = "Please enter a valid date.";
    } elseif ($s['effFrom'] === '') {
        $e['effFrom'] = "Please enter the from date.";
    }
    if ($s['effTo'] === false) {
        $e['effTo'] = "Please enter a valid date.";
    } elseif ($s['effTo'] !== '' && is_string($s['effFrom']) && $s['effFrom'] !== '' && $s['effTo'] < $s['effFrom']) {
        $e['effTo'] = "To date can't be before the from date.";
    }
    foreach (['lotFrom' => 'LOT_NO_FROM', 'lotTo' => 'LOT_NO_TO'] as $k => $col) {
        if (mb_strlen($s[$k]) > ($sizes[$col] ?? 15)) {
            $e[$k] = "Lot can be at most " . ($sizes[$col] ?? 15) . " characters.";
        }
    }
    if ($s['listType'] === 'B' && $s['lotFrom'] === '' && !isset($e['lotFrom'])) {
        $e['lotFrom'] = "Please enter the from lot of a batch slab.";
    }
    if ($s['rate'] === '') {
        $e['rate'] = "Please enter the rate.";
    } elseif ($err = eppItemNumError($s['rate'], [15, 4], 'rate')) {
        $e['rate'] = $err;
    }
    return [$s, $e];
}

/** Lot "DU222404" -> "DU222403": every run of digits one less, keeping its zero padding (as the old upload). */
function eppPlPrevLot(string $lot): string
{
    return preg_replace_callback('/\d+/', function ($m) {
        $n = (int)$m[0] - 1;
        return $n < 0 ? $m[0] : str_pad((string)$n, strlen($m[0]), '0', STR_PAD_LEFT);
    }, $lot);
}
