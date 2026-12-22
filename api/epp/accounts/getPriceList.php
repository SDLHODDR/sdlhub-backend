<?php
/*
 * Price lists (Price List, Special, Derived, Budgeted): the screens' data.
 * Request:  GET ?kind=base|special|derived|budgeted&view=...
 *   view=setup (default)                       { lists, divisions, listTypes, sizes, baseLists (derived), itemSeries (budgeted) }
 *   view=categories&division=                  [{value, label}]
 *   view=items&list=&division=&category=       { items: [{ itemCode, descr, itemSer, slabs, pending, last }] }   base, special
 *   view=slabs&list=&item=                     { item: {code, descr, itemSer}, slabs: [slab rows], nextSlab }  base, special
 *   view=csv&list=&division=&category=         { rows: [{ itemCode, descr, itemSer, unit, listType, slab, effFrom, effTo, lotFrom, lotTo, rate }] }
 *                                              the slabs valid today, or one empty line for an item with none (a template)
 *   view=derive&list=&base=&division=&category=&ratio=
 *                                              { rows: [{ itemCode, descr, itemSer, slab, lotFrom, lotTo, effFrom, effTo, rate,
 *                                                         current, drvRatio, drvRate, calcRate }] }
 *   view=budget&list=&itemSer=&effFrom=&effTo= { rows: [{ itemCode, descr, unit, rate }] }
 * Dates are "YYYY-MM-DD".
 */

require_once __DIR__ . "/priceListCommon.php";

$kind = eppPlKind($empCode, $_GET['kind'] ?? '');
$view = (string)($_GET['view'] ?? 'setup');
$q = fn($k) => eppItemText($_GET[$k] ?? '');

try {
    if ($view === 'setup') {
        $out = [
            'lists'     => eppPlLists($empCode, $kind),
            'divisions' => in_array($kind, ['base', 'special', 'derived'], true) ? eppPlDivisions() : [],
            'listTypes' => EPP_PL_LIST_TYPES,
            'sizes'     => ['PRICE_LIST' => eppPlSizes()['BCS_PRICE_LIST']['PRICE_LIST'] ?? 5],
        ];
        if ($kind === 'derived') {
            $out['baseLists'] = eppItemOpts(multiRec(
                "SELECT H.PRICE_LIST AS V, MAX(N.PLST_DESC) AS D FROM BCS_PRICE_LIST H
                   LEFT JOIN BCS_PLIST_NAMES N ON N.PLST_CODE = H.PRICE_LIST
                  WHERE H.BASE = 'B' AND H.STATUS = 'A' AND H.CONFIRM = 'Y' GROUP BY H.PRICE_LIST ORDER BY 1"
            ));
        }
        if ($kind === 'budgeted') {
            $out['itemSeries'] = eppItemOpts(multiRec(
                "SELECT DISTINCT A.ITEM_SER AS V, B.DESCR AS D FROM BCS_SITE_ITEMSER A JOIN BCS_ITEMSER B ON B.ITEM_SER = A.ITEM_SER ORDER BY 2"
            ));
        }
        apiResponse(true, "Price list", $out);
    }

    if ($view === 'categories') {
        apiResponse(true, "Categories", eppPlCategories($q('division')));
    }

    $list = eppPlList($empCode, $kind, $_GET['list'] ?? '')['value'];

    if (($view === 'items' || $view === 'csv') && in_array($kind, ['base', 'special'], true)) {
        $division = $q('division');
        if ($division === '') {
            apiResponse(false, "Please select the division.", null, 400, ['division' => "Please select the division."]);
        }
        $category = $q('category');
        if ($view === 'items') {
            apiResponse(true, "Items", ['items' => eppPlItems($empCode, $kind, $list, $division, $category)]);
        }
        // CSV: the items of the grid with their slabs valid today (one empty line for an item with none).
        $items = eppPlItems($empCode, $kind, $list, $division, $category);
        $current = [];
        foreach (multiRec(
            "SELECT D.ITEM_CODE, " . EPP_PL_SLAB_COLS . " FROM BCS_PRICE_LIST_DETAILS D
              WHERE D.PRICE_LIST = :p_pl AND TRUNC(SYSDATE) BETWEEN D.EFF_FROM AND NVL(D.EFF_TO, " . EPP_PL_FAR . ")
              ORDER BY D.ITEM_CODE, D.SLAB_NO",
            [':p_pl' => $list]
        ) ?: [] as $r) {
            $current[trim((string)$r['ITEM_CODE'])][] = eppPlSlabRow($r);
        }
        $rows = [];
        foreach ($items as $it) {
            $base = ['itemCode' => $it['itemCode'], 'descr' => $it['descr'], 'itemSer' => $it['itemSer']];
            foreach ($current[$it['itemCode']] ?? [null] as $s) {
                $rows[] = $base + ($s ? [
                    'unit' => $s['unit'], 'listType' => $s['listType'], 'slab' => $s['slab'], 'effFrom' => $s['effFrom'],
                    'effTo' => $s['effTo'], 'lotFrom' => $s['lotFrom'], 'lotTo' => $s['lotTo'], 'rate' => $s['rate'],
                ] : [
                    'unit' => $kind === 'special' ? $it['unit'] : '', 'listType' => '', 'slab' => '',
                    'effFrom' => '', 'effTo' => '', 'lotFrom' => '', 'lotTo' => '', 'rate' => '',
                ]);
            }
        }
        apiResponse(true, "Price list rows", ['rows' => $rows]);
    }

    if ($view === 'slabs' && in_array($kind, ['base', 'special'], true)) {
        $item = $q('item');
        $row = multiRec("SELECT ITEM_CODE, DESCR, ITEM_SER FROM BCS_ITEM WHERE ITEM_CODE = :p_item", [':p_item' => $item])[0] ?? null;
        if (!$row) {
            apiResponse(false, "This item no longer exists. Please reload.", null, 404);
        }
        $slabs = eppPlSlabs($list, $item);
        apiResponse(true, "Slabs", [
            'item'     => ['code' => trim((string)$row['ITEM_CODE']), 'descr' => trim((string)$row['DESCR']), 'itemSer' => trim((string)($row['ITEM_SER'] ?? ''))],
            'slabs'    => $slabs,
            'nextSlab' => (string)(($slabs ? max(array_map(fn($s) => (int)$s['slab'], $slabs)) : 0) + 1),
        ]);
    }

    if ($view === 'derive' && $kind === 'derived') {
        $base = $q('base');
        $division = $q('division');
        $ratio = trim((string)($_GET['ratio'] ?? ''));
        $errors = [];
        if ($base === '' || empty(multiRec(
            "SELECT 1 AS OK FROM BCS_PRICE_LIST WHERE PRICE_LIST = :p_b AND BASE = 'B' AND STATUS = 'A' AND CONFIRM = 'Y'",
            [':p_b' => $base]
        ))) {
            $errors['base'] = "Please select the base price list.";
        }
        if ($division === '') {
            $errors['division'] = "Please select the division.";
        }
        if ($ratio === '') {
            $errors['ratio'] = "Please enter the ratio.";
        } elseif ($err = eppItemNumError($ratio, [15, 4], 'ratio')) {
            $errors['ratio'] = $err;
        }
        if ($errors) {
            apiResponse(false, reset($errors), null, 400, $errors);
        }
        $rows = multiRec(
            "SELECT B.ITEM_CODE, I.DESCR, I.ITEM_SER, B.SLAB_NO, B.LOT_NO_FROM, B.LOT_NO_TO,
                    TO_CHAR(B.EFF_FROM, 'YYYY-MM-DD') AS EFF_FROM, TO_CHAR(B.EFF_TO, 'YYYY-MM-DD') AS EFF_TO, B.RATE,
                    CASE WHEN TRUNC(SYSDATE) BETWEEN B.EFF_FROM AND NVL(B.EFF_TO, " . EPP_PL_FAR . ") THEN 'Y' ELSE 'N' END AS CUR,
                    V.RATIO AS DRV_RATIO, V.RATE AS DRV_RATE
               FROM BCS_PRICE_LIST_DETAILS B
               JOIN BCS_ITEM I ON I.ITEM_CODE = B.ITEM_CODE
               LEFT JOIN (SELECT ITEM_CODE, SLAB_NO, MAX(RATIO) AS RATIO, MAX(RATE) AS RATE FROM BCS_PRICE_LIST_DETAILS
                           WHERE PRICE_LIST = :p_drv GROUP BY ITEM_CODE, SLAB_NO) V
                      ON V.ITEM_CODE = B.ITEM_CODE AND V.SLAB_NO = B.SLAB_NO
              WHERE B.PRICE_LIST = :p_base AND B.STATUS = 'A'
                AND TRIM(I.PHY_ATTRIB_4) = :p_div AND (:p_cat IS NULL OR TRIM(I.PHY_ATTRIB_2) = :p_cat)
                AND EXISTS (SELECT 1 FROM BCS_SITE_ITEMS S WHERE S.ITEM_CODE = B.ITEM_CODE)
              ORDER BY B.ITEM_CODE, B.SLAB_NO DESC",
            [':p_drv' => $list, ':p_base' => $base, ':p_div' => $division, ':p_cat' => $q('category')]
        );
        $r100 = (float)$ratio;
        apiResponse(true, "Derived rows", ['rows' => array_map(fn($r) => [
            'itemCode' => trim((string)$r['ITEM_CODE']),
            'descr'    => trim((string)$r['DESCR']),
            'itemSer'  => trim((string)($r['ITEM_SER'] ?? '')),
            'slab'     => (string)$r['SLAB_NO'],
            'lotFrom'  => (string)($r['LOT_NO_FROM'] ?? ''),
            'lotTo'    => (string)($r['LOT_NO_TO'] ?? ''),
            'effFrom'  => (string)($r['EFF_FROM'] ?? ''),
            'effTo'    => (string)($r['EFF_TO'] ?? ''),
            'rate'     => eppPlNum($r['RATE'] ?? ''),
            'current'  => $r['CUR'] === 'Y',
            'drvRatio' => eppPlNum($r['DRV_RATIO'] ?? ''),
            'drvRate'  => eppPlNum($r['DRV_RATE'] ?? ''),
            'calcRate' => number_format(round((float)$r['RATE'] - ((float)$r['RATE'] * $r100 / 100), 2), 2, '.', ''),
        ], $rows ?: [])]);
    }

    if ($view === 'budget' && $kind === 'budgeted') {
        $ser = $q('itemSer');
        $from = eppPlDate($_GET['effFrom'] ?? '');
        $to = eppPlDate($_GET['effTo'] ?? '');
        $errors = [];
        if ($ser === '') {
            $errors['itemSer'] = "Please select the item series.";
        }
        if (!$from) {
            $errors['effFrom'] = "Please enter the effective from date.";
        }
        if (!$to) {
            $errors['effTo'] = "Please enter the effective to date.";
        } elseif ($from && $to < $from) {
            $errors['effTo'] = "Effective to can't be before effective from.";
        }
        if ($errors) {
            apiResponse(false, reset($errors), null, 400, $errors);
        }
        $rows = multiRec(
            "SELECT A.ITEM_CODE, MAX(B.DESCR) AS DESCR, MAX(A.UNIT) AS UNIT, MAX(C.RATE) AS RATE
               FROM BCS_SITE_ITEMS A
               JOIN BCS_ITEM B ON B.ITEM_CODE = A.ITEM_CODE
               LEFT JOIN BCS_PRICE_LIST_DETAILS C ON C.ITEM_CODE = A.ITEM_CODE AND C.PRICE_LIST = :p_pl
                     AND C.EFF_FROM = TO_DATE(:p_from, 'YYYY-MM-DD') AND C.EFF_TO = TO_DATE(:p_to, 'YYYY-MM-DD')
              WHERE A.ITEM_SER = :p_ser
              GROUP BY A.ITEM_CODE
              ORDER BY 2, 1",
            [':p_pl' => $list, ':p_from' => $from, ':p_to' => $to, ':p_ser' => $ser]
        );
        apiResponse(true, "Budget rows", ['rows' => array_map(fn($r) => [
            'itemCode' => trim((string)$r['ITEM_CODE']),
            'descr'    => trim((string)($r['DESCR'] ?? '')),
            'unit'     => trim((string)($r['UNIT'] ?? '')),
            'rate'     => eppPlNum($r['RATE'] ?? ''),
        ], $rows ?: [])]);
    }

    apiResponse(false, "Unknown request.", null, 400);
} catch (Throwable $e) {
    eppAcFail($e, "getPriceList", "Unable to load the price list. Please try again.");
}
