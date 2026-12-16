<?php
/*
 * EPP > Production > Transaction > Work Order (old work_order_mfg.php / work_order_sv.php): an order to make a batch of a
 * confirmed BOM.
 *
 *   BCS_WORK_ORDER          WORK_ORDER (utility_proc.get_tranId(site, year, 'WO')), ORDER_TYPE F manufacturing / P packing /
 *                           R reprocess / S contract, ITEM_CODE, BOM_CODE, QUANTITY, ORD_DATE, DUE_DATE (the order date + the
 *                           BOM's operation days), REL_DATE, CURRENT_BATCH_QTY, LAST_OPERATION (the operation it starts from),
 *                           STATUS T pending authorization / R released / C closed / X rejected or closed.
 *   BCS_WORK_ORDER_DETAILS  its materials per operation: ITEM_CODE, QUANTITY (order quantity x BOM quantity / batch quantity;
 *                           whole numbers for NOS), UNIT, ALLOC_QTY 0.
 *
 * Flow, as the old page: choose the BOM, the first operation, date and quantity; Get Data shows the materials with their stock;
 * Create Work Order saves it as pending with its "pnd_wo" task. Authorizing asks for the release date and, per material, the
 * item or one of its alternates; it raises one "iss_wo" task per operation (material issue), puts the order's quantity in the
 * WIP location (store_bin_proc.upd_stock_bal_recp 'W-ORD', the order as lot), raises "wo_proc_template" (BMR, when the BOM has a
 * process mapping) and "ipqc_qc", and releases the order. Rejecting (the old Delete) closes it with the reason.
 *
 * Work Order (Pkg) (old work_order_pkg.php) is the same for type P: BOMs of sellable items, without the shelf life. Both types
 * are authorized through "pnd_wo", which opens work_order_mfg.php.
 *
 * Changed from the old page:
 * - a saved order shows the materials saved with it, not the BOM's of today;
 * - an alternate shows its own unit, stock, quantity in progress and expected date (they were the main item's), and replaces
 *   the material of its own operation only (it replaced the item in every operation);
 * - the BOM, operation, quantity and alternates are checked on the server too;
 * - "iss_wo" tasks expire after their set-up days from the release date (the old page never added them).
 */

require_once __DIR__ . "/../stores/adjIssueCommon.php"; // eppAdi* helpers (site, year, dates, quantities, failures)

/** Per order type: its screen, the items it makes (BCS_SITE_ITEMSER.SELLABLE) and whether OPL items need a shelf life. */
const EPP_WO_TYPES = [
    'F' => ['proc' => 'work_order_mfg.php', 'screen' => 'Work Order', 'sellable' => 'N', 'shelfLife' => true],
    'P' => ['proc' => 'work_order_pkg.php', 'screen' => 'Work Order (Pkg)', 'sellable' => 'Y', 'shelfLife' => false],
];
const EPP_WO_TASK = 'pnd_wo';
const EPP_WO_QTY_MAX = 10; // characters, as the old field

function eppWoType($raw): string
{
    $t = strtoupper(trim((string)$raw));
    return isset(EPP_WO_TYPES[$t]) ? $t : 'F';
}

/** 'edit' for users with the screen, 'view' for authorizers of the task; stops otherwise. */
function eppWoAccess(string $empCode, string $type, bool $needEdit = false): string
{
    return eppItemAccess($empCode, EPP_WO_TYPES[$type]['proc'], EPP_WO_TYPES[$type]['screen'], EPP_WO_TASK, $needEdit);
}

function eppWoTrim($v): string
{
    return trim((string)($v ?? ''));
}

/** A number column as text with a point. */
function eppWoNum(string $col): string
{
    return "TO_CHAR({$col}, 'TM9', 'NLS_NUMERIC_CHARACTERS=''.,''')";
}

/** 12.5 -> "12.500"; null stays null. */
function eppWoQ3($v): ?string
{
    return $v === null || $v === '' ? null : number_format((float)eppPoNumText($v), 3, '.', '');
}

function eppWoStatusText(string $status, string $relDate): string
{
    return ['T' => 'Pending Authorization', 'P' => 'Pending Authorization', 'R' => 'Released', 'C' => 'Closed',
        'X' => $relDate === '' ? 'Rejected' : 'Closed'][$status] ?? $status;
}

/** BOMs work orders of the type can be made of: confirmed, of active items and series. [{value, label}] */
function eppWoBoms(string $site, string $type, string $bom = ''): array
{
    $b = [':p_site' => $site, ':p_sell' => EPP_WO_TYPES[$type]['sellable']];
    if ($bom !== '') {
        $b[':p_bom'] = $bom;
    }
    return array_map(fn($r) => [
        'value' => eppWoTrim($r['BOM_CODE']),
        'label' => eppWoTrim($r['BOM_CODE']) . ' - ' . eppWoTrim($r['DESCR']),
    ], multiRec(
        "SELECT A.BOM_CODE, A.DESCR
           FROM BCS_BOM A
          WHERE A.SITE_CODE = :p_site AND A.CONFIRMED = 'Y'" . ($bom !== '' ? " AND A.BOM_CODE = :p_bom" : '') . "
            AND EXISTS (SELECT 1 FROM BCS_SITE_ITEMS B
                          JOIN BCS_ITEM D ON D.ITEM_CODE = B.ITEM_CODE AND D.STATUS = 'A'
                          JOIN BCS_ITEMSER E ON E.ITEM_SER = B.ITEM_SER AND E.STATUS = 'A'
                          JOIN BCS_SITE_ITEMSER C ON C.ITEM_SER = B.ITEM_SER AND C.SITE_CODE = B.SITE_CODE
                         WHERE B.SITE_CODE = A.SITE_CODE AND B.ITEM_CODE = A.ITEM_CODE AND C.SELLABLE = :p_sell)
          ORDER BY A.BOM_CODE, A.DESCR",
        $b
    ) ?: []);
}

/** A BOM for the form, or null: { bomCode, descr, itemCode, itemName, batchQty, unit, shelfLife, itemSer, operations, days, blocked }. */
function eppWoBom(string $bom, string $site, string $type): ?array
{
    $r = multiRec(
        "SELECT A.BOM_CODE, A.DESCR, A.ITEM_CODE, " . eppWoNum('A.BATCH_QTY') . " AS BATCH, A.UNIT,
                (SELECT MAX(I.DESCR) FROM BCS_ITEM I WHERE I.ITEM_CODE = A.ITEM_CODE) AS ITEM_DESCR,
                (SELECT " . eppWoNum('MAX(NVL(I.SHELF_LIFE, 0))') . " FROM BCS_ITEM I WHERE I.ITEM_CODE = A.ITEM_CODE) AS SHELF,
                (SELECT MAX(S.ITEM_SER) FROM BCS_SITE_ITEMS S WHERE S.ITEM_CODE = A.ITEM_CODE AND S.SITE_CODE = :p_site) AS ITEM_SER,
                (SELECT MAX(S.FIN_ENTITY) FROM BCS_SITE S WHERE S.SITE_CODE = :p_site) AS FE
           FROM BCS_BOM A WHERE A.BOM_CODE = :p_bom",
        [':p_bom' => $bom, ':p_site' => $site]
    )[0] ?? null;
    if (!$r) {
        return null;
    }
    $days = 0.0;
    $operations = [];
    foreach (multiRec(
        "SELECT " . eppWoNum('OPERATION') . " AS OPR, " . eppWoNum('NVL(OPR_DAYS, 0)') . " AS DAYS FROM BCS_BOM_TIMESPAN WHERE BOM_CODE = :p_bom ORDER BY OPERATION",
        [':p_bom' => $bom]
    ) ?: [] as $o) {
        $days += (float)eppPoNumText($o['DAYS']);
        $operations[] = eppPoNumText($o['OPR']);
    }
    $shelf = (float)eppPoNumText($r['SHELF']);
    $blocked = '';
    if (EPP_WO_TYPES[$type]['shelfLife'] && $shelf <= 0 && eppWoTrim($r['FE']) === 'OPL') {
        $blocked = 'Shelf Life not defined';
    } elseif ((float)eppPoNumText($r['BATCH']) <= 0) {
        $blocked = 'Batch quantity not defined in the BOM';
    } elseif (!$operations) {
        $blocked = 'Operations not defined in the BOM (Process Time)';
    }
    return [
        'bomCode'    => eppWoTrim($r['BOM_CODE']),
        'descr'      => eppWoTrim($r['DESCR']),
        'itemCode'   => eppWoTrim($r['ITEM_CODE']),
        'itemName'   => eppWoTrim($r['ITEM_CODE']) . ' - ' . eppWoTrim($r['ITEM_DESCR']),
        'itemDescr'  => eppWoTrim($r['ITEM_DESCR']),
        'batchQty'   => eppWoQ3($r['BATCH']) ?? '0.000',
        'unit'       => eppWoTrim($r['UNIT']),
        'shelfLife'  => EPP_WO_TYPES[$type]['shelfLife'] ? (eppPoNumText($r['SHELF']) ?: '0') : null, // null: not shown
        'itemSer'    => eppWoTrim($r['ITEM_SER']),
        'operations' => array_values(array_unique($operations)),
        'days'       => $days,
        'blocked'    => $blocked,
    ];
}

/** The BOM's materials from an operation on, valid on the date: [{ operation, itemCode, bomQty }]. */
function eppWoBomLines(string $bom, string $operation, string $dateIso): array
{
    return array_map(fn($r) => [
        'operation' => eppPoNumText($r['OPR']), 'itemCode' => eppWoTrim($r['ITEM_CODE']), 'bomQty' => eppPoNumText($r['QTY']),
    ], multiRec(
        "SELECT " . eppWoNum('D.OPERATION') . " AS OPR, D.ITEM_CODE, " . eppWoNum('D.QTY_PER') . " AS QTY
           FROM BCS_BOMDET D
          WHERE D.BOM_CODE = :p_bom AND D.OPERATION >= TO_NUMBER(:p_opr)
            AND TO_DATE(:p_date, 'YYYY-MM-DD') BETWEEN NVL(D.EFF_FROM, TO_DATE('2022-04-01', 'YYYY-MM-DD')) AND NVL(D.VALID_UPTO, TO_DATE('3000-01-01', 'YYYY-MM-DD'))
          ORDER BY D.OPERATION, D.ROWID",
        [':p_bom' => $bom, ':p_opr' => $operation, ':p_date' => $dateIso]
    ) ?: []);
}

/** The BOM's alternates: { item: [{ itemCode, bomQty }] }. */
function eppWoAlts(string $bom): array
{
    $alts = [];
    foreach (multiRec(
        "SELECT ITEM_CODE, ITEM_CODE_ALT, " . eppWoNum('QUANTITY') . " AS QTY FROM BCS_BOM_ALT
          WHERE BOM_CODE = :p_bom AND ITEM_CODE_ALT IS NOT NULL AND NVL(CONFIRMED, 'Y') <> 'D' ORDER BY ITEM_CODE, ITEM_CODE_ALT",
        [':p_bom' => $bom]
    ) ?: [] as $r) {
        $alts[eppWoTrim($r['ITEM_CODE'])][] = ['itemCode' => eppWoTrim($r['ITEM_CODE_ALT']), 'bomQty' => eppPoNumText($r['QTY'])];
    }
    return $alts;
}

/** Order quantity x BOM quantity / batch quantity: whole for NOS, else 3 decimals. */
function eppWoRequired(string $qty, string $bomQty, string $batchQty, string $unit): string
{
    $batch = (float)$batchQty;
    $q = $batch > 0 ? (float)$qty * (float)$bomQty / $batch : 0.0;
    return number_format($unit === 'NOS' ? round($q) : round($q, 3), 3, '.', '');
}

/**
 * The site's items by code: { descr, unit, stock (approved location, on the date; null when it couldn't be read), inProgress,
 * expectedOn }. In progress: the latest released work order of items made by a BOM, the latest undecided QC order of others.
 */
function eppWoItems(string $site, string $dateIso, array $codes): array
{
    $codes = array_values(array_unique($codes));
    if (!$codes) {
        return [];
    }
    $in = [];
    foreach ($codes as $i => $c) {
        $in[":p_i{$i}"] = $c;
    }
    $list = implode(', ', array_keys($in));
    $sb = $in + [':p_site' => $site];
    $items = [];
    foreach (multiRec(
        "SELECT I.ITEM_CODE, I.DESCR, S.UNIT, NVL(E.BOM_ENABLE, 'N') AS BOM_ENABLE
           FROM BCS_ITEM I LEFT JOIN BCS_SITE_ITEMS S ON S.ITEM_CODE = I.ITEM_CODE AND S.SITE_CODE = :p_site
           LEFT JOIN BCS_ITEMSER E ON E.ITEM_SER = S.ITEM_SER
          WHERE I.ITEM_CODE IN ({$list})",
        $sb
    ) ?: [] as $r) {
        $items[eppWoTrim($r['ITEM_CODE'])] = [
            'descr' => eppWoTrim($r['DESCR']), 'unit' => eppWoTrim($r['UNIT']), 'made' => eppWoTrim($r['BOM_ENABLE']) === 'Y',
            'stock' => null, 'inProgress' => '0.000', 'expectedOn' => '',
        ];
    }
    foreach (multiRec(
        "SELECT S.ITEM_CODE, " . eppWoNum("NVL(production_proc.get_item_stock(TO_DATE(:p_date, 'YYYY-MM-DD'), S.ITEM_CODE, S.SITE_CODE, S.LOC_CODE_APRV), 0)") . " AS QTY
           FROM BCS_SITE_ITEMS S WHERE S.SITE_CODE = :p_site AND S.ITEM_CODE IN ({$list})",
        $sb + [':p_date' => $dateIso]
    ) ?: [] as $r) {
        $c = eppWoTrim($r['ITEM_CODE']);
        if (isset($items[$c])) {
            $items[$c]['stock'] = eppWoQ3($r['QTY']);
        }
    }
    $orders = multiRec(
        "SELECT ITEM_CODE, QTY, EXP_ISO
           FROM (SELECT W.ITEM_CODE, " . eppWoNum('W.QUANTITY') . " AS QTY,
                        TO_CHAR(W.ORD_DATE + NVL((SELECT SUM(T.OPR_DAYS) FROM BCS_BOM_TIMESPAN T WHERE T.BOM_CODE = W.BOM_CODE), 0)
                                + NVL((SELECT MAX(S.QC_LEAD_TIME) FROM BCS_SITE_ITEMS S WHERE S.ITEM_CODE = W.ITEM_CODE AND S.SITE_CODE = W.SITE_CODE), 0), 'YYYY-MM-DD') AS EXP_ISO,
                        ROW_NUMBER() OVER (PARTITION BY W.ITEM_CODE ORDER BY W.ORD_DATE DESC, W.WORK_ORDER DESC) AS RN
                   FROM BCS_WORK_ORDER W
                  WHERE W.SITE_CODE = :p_site AND W.STATUS = 'R' AND W.ITEM_CODE IN ({$list}))
          WHERE RN = 1",
        $sb
    ) ?: [];
    $qcs = multiRec(
        "SELECT ITEM_CODE, QTY, EXP_ISO
           FROM (SELECT Q.ITEM_CODE, " . eppWoNum('Q.QUANTITY') . " AS QTY, TO_CHAR(Q.DUE_DATE, 'YYYY-MM-DD') AS EXP_ISO,
                        ROW_NUMBER() OVER (PARTITION BY Q.ITEM_CODE ORDER BY Q.QORDER_DATE DESC, Q.QORDER_NO DESC) AS RN
                   FROM BCS_QC_ORDER Q
                  WHERE Q.SITE_CODE = :p_site AND Q.STATUS = 'U' AND Q.QTY_PASSED = 0 AND Q.QTY_REJECTED = 0 AND Q.ITEM_CODE IN ({$list}))
          WHERE RN = 1",
        $sb
    ) ?: [];
    foreach ([[true, $orders], [false, $qcs]] as [$made, $rows]) {
        foreach ($rows as $r) {
            $c = eppWoTrim($r['ITEM_CODE']);
            if (isset($items[$c]) && $items[$c]['made'] === $made) {
                $items[$c]['inProgress'] = eppWoQ3($r['QTY']) ?? '0.000';
                $items[$c]['expectedOn'] = (string)($r['EXP_ISO'] ?? '');
            }
        }
    }
    return $items;
}

/**
 * The materials table: each line with its alternates:
 * [{ id, operation, itemCode, descr, unit, bomQty, required, stock, short, inProgress, expectedOn, alts: [same, without alts] }].
 * $lines: [{ id?, operation, itemCode, bomQty, required?, unit? }]; a saved order's keep their own required quantity and unit.
 */
function eppWoMaterials(array $lines, string $bom, string $qty, string $batchQty, string $site, string $dateIso): array
{
    $alts = eppWoAlts($bom);
    $codes = array_column($lines, 'itemCode');
    foreach ($lines as $l) {
        $codes = array_merge($codes, array_column($alts[$l['itemCode']] ?? [], 'itemCode'));
    }
    $items = eppWoItems($site, $dateIso, $codes);
    if ($codes && !$items) {
        throw new RuntimeException("the materials' items couldn't be read"); // or they would be saved without unit and rounding
    }
    $row = function (array $l) use ($items, $qty, $batchQty): array {
        $i = $items[$l['itemCode']] ?? ['descr' => '', 'unit' => '', 'stock' => null, 'inProgress' => '0.000', 'expectedOn' => ''];
        $unit = ($l['unit'] ?? '') !== '' ? $l['unit'] : $i['unit'];
        $required = $l['required'] ?? eppWoRequired($qty, $l['bomQty'], $batchQty, $unit);
        return [
            'itemCode' => $l['itemCode'], 'descr' => $i['descr'], 'unit' => $unit, 'bomQty' => eppWoQ3($l['bomQty']) ?? '',
            'required' => $required, 'stock' => $i['stock'], 'short' => $i['stock'] === null || (float)$required > (float)$i['stock'],
            'inProgress' => $i['inProgress'], 'expectedOn' => $i['expectedOn'],
        ];
    };
    $out = [];
    foreach ($lines as $n => $l) {
        $out[] = ['id' => $l['id'] ?? (string)$n, 'operation' => $l['operation']] + $row($l)
            + ['alts' => array_map($row, $alts[$l['itemCode']] ?? [])];
    }
    return $out;
}

/** The type's work orders of the chosen year for the picker, latest first: [{value, label}]. */
function eppWoList(string $site, string $type): array
{
    [, $fr, $to] = eppAdiYear();
    if ($fr === '' || $to === '') {
        return [];
    }
    return array_map(fn($r) => [
        'value' => eppWoTrim($r['WORK_ORDER']),
        'label' => eppWoTrim($r['WORK_ORDER']) . ' - ' . eppWoTrim($r['BOM_CODE']) . ' - ' . eppWoTrim($r['DESCR']),
    ], multiRec(
        "SELECT W.WORK_ORDER, W.BOM_CODE, (SELECT MAX(B.DESCR) FROM BCS_BOM B WHERE B.BOM_CODE = W.BOM_CODE) AS DESCR
           FROM BCS_WORK_ORDER W
          WHERE W.SITE_CODE = :p_site AND W.ORDER_TYPE = :p_type
            AND W.ORD_DATE BETWEEN TO_DATE(:p_fr, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD')
          ORDER BY W.WORK_ORDER DESC",
        [':p_site' => $site, ':p_type' => $type, ':p_fr' => $fr, ':p_to' => $to]
    ) ?: []);
}

/** The type's work orders of a month (the table view), latest first. */
function eppWoMonth(string $site, string $type, string $month): array
{
    return array_map(fn($r) => [
        'workOrder'  => eppWoTrim($r['WORK_ORDER']),
        'date'       => (string)$r['ORD_ISO'],
        'bom'        => eppWoTrim($r['BOM_CODE']) . ' - ' . eppWoTrim($r['DESCR']),
        'quantity'   => eppWoQ3($r['QTY']) ?? '',
        'unit'       => eppWoTrim($r['UNIT']),
        'dueDate'    => (string)($r['DUE_ISO'] ?? ''),
        'relDate'    => (string)($r['REL_ISO'] ?? ''),
        'status'     => eppWoTrim($r['STATUS']),
        'statusText' => eppWoStatusText(eppWoTrim($r['STATUS']), (string)($r['REL_ISO'] ?? '')),
    ], multiRec(
        "SELECT W.WORK_ORDER, W.BOM_CODE, " . eppWoNum('W.QUANTITY') . " AS QTY, W.STATUS, TO_CHAR(W.ORD_DATE, 'YYYY-MM-DD') AS ORD_ISO,
                TO_CHAR(W.DUE_DATE, 'YYYY-MM-DD') AS DUE_ISO, TO_CHAR(W.REL_DATE, 'YYYY-MM-DD') AS REL_ISO,
                (SELECT MAX(B.DESCR) FROM BCS_BOM B WHERE B.BOM_CODE = W.BOM_CODE) AS DESCR,
                (SELECT MAX(B.UNIT) FROM BCS_BOM B WHERE B.BOM_CODE = W.BOM_CODE) AS UNIT
           FROM BCS_WORK_ORDER W
          WHERE W.SITE_CODE = :p_site AND W.ORDER_TYPE = :p_type AND TRUNC(W.ORD_DATE, 'MM') = TO_DATE(:p_mon, 'YYYY-MM')
          ORDER BY W.ORD_DATE DESC, W.WORK_ORDER DESC",
        [':p_site' => $site, ':p_type' => $type, ':p_mon' => $month]
    ) ?: []);
}

/** The work order's row, or null. */
function eppWoRow(string $no): ?array
{
    return $no === '' ? null : (multiRec(
        "SELECT W.WORK_ORDER, W.ORDER_TYPE, W.ITEM_CODE, W.BOM_CODE, W.SITE_CODE, W.STATUS, W.COMMENTS, " . eppWoNum('W.QUANTITY') . " AS QTY,
                " . eppWoNum('W.LAST_OPERATION') . " AS OPR, TO_CHAR(W.ORD_DATE, 'YYYY-MM-DD') AS ORD_ISO,
                TO_CHAR(W.DUE_DATE, 'YYYY-MM-DD') AS DUE_ISO, TO_CHAR(W.REL_DATE, 'YYYY-MM-DD') AS REL_ISO
           FROM BCS_WORK_ORDER W WHERE W.WORK_ORDER = :p_no",
        [':p_no' => $no]
    )[0] ?? null);
}

/** The order's saved materials: [{ id, operation, itemCode, required, unit, bomQty }] (an alternate's BOM quantity is the alternate's). */
function eppWoLines(string $no): array
{
    return array_map(fn($r) => [
        'id' => (string)$r['ID'], 'operation' => eppPoNumText($r['OPR']), 'itemCode' => eppWoTrim($r['ITEM_CODE']),
        'required' => eppWoQ3($r['QTY']) ?? '0.000', 'unit' => eppWoTrim($r['UNIT']), 'bomQty' => eppPoNumText($r['PER']),
    ], multiRec(
        "SELECT ROWIDTOCHAR(D.ROWID) AS ID, " . eppWoNum('D.OPERATION') . " AS OPR, D.ITEM_CODE, " . eppWoNum('D.QUANTITY') . " AS QTY, D.UNIT,
                " . eppWoNum("NVL((SELECT MAX(B.QTY_PER) FROM BCS_BOMDET B WHERE B.BOM_CODE = W.BOM_CODE AND B.OPERATION = D.OPERATION AND B.ITEM_CODE = D.ITEM_CODE),
                                  (SELECT MAX(A.QUANTITY) FROM BCS_BOM_ALT A WHERE A.BOM_CODE = W.BOM_CODE AND A.ITEM_CODE_ALT = D.ITEM_CODE))") . " AS PER
           FROM BCS_WORK_ORDER_DETAILS D JOIN BCS_WORK_ORDER W ON W.WORK_ORDER = D.WORK_ORDER
          WHERE D.WORK_ORDER = :p_no
          ORDER BY D.OPERATION, D.ROWID",
        [':p_no' => $no]
    ) ?: []);
}

/** { order, bom, lines } for the screen, or null. */
function eppWoLoad(string $no): ?array
{
    $w = eppWoRow($no);
    if (!$w) {
        return null;
    }
    $site = eppWoTrim($w['SITE_CODE']);
    $type = eppWoTrim($w['ORDER_TYPE']);
    $bom = eppWoBom(eppWoTrim($w['BOM_CODE']), $site, eppWoType($type));
    $qty = eppPoNumText($w['QTY']);
    $status = eppWoTrim($w['STATUS']);
    return [
        'order' => [
            'workOrder'  => eppWoTrim($w['WORK_ORDER']),
            'type'       => $type,
            'site'       => $site,
            'bomCode'    => eppWoTrim($w['BOM_CODE']),
            'operation'  => eppPoNumText($w['OPR']),
            'date'       => (string)$w['ORD_ISO'],
            'quantity'   => eppWoQ3($qty) ?? '',
            'dueDate'    => (string)($w['DUE_ISO'] ?? ''),
            'relDate'    => (string)($w['REL_ISO'] ?? ''),
            'status'     => $status,
            'statusText' => eppWoStatusText($status, (string)($w['REL_ISO'] ?? '')),
            'comments'   => eppWoTrim($w['COMMENTS']),
        ],
        'bom'   => $bom,
        'lines' => eppWoMaterials(eppWoLines($no), eppWoTrim($w['BOM_CODE']), $qty, $bom['batchQty'] ?? '0', $site, (string)$w['ORD_ISO']),
    ];
}

/**
 * Checks what the form asks for; stops on errors. Returns [bom, operation, date, quantity].
 * $in: { bomCode, operation, date, quantity }
 */
function eppWoCheck(array $in, string $site, string $type): array
{
    $code = eppWoTrim($in['bomCode'] ?? '');
    $opr = eppWoTrim($in['operation'] ?? '');
    $date = eppAdiDate($in['date'] ?? '');
    $qty = eppAdiQty($in['quantity'] ?? '');
    [, $fr, $to] = eppAdiYear();

    $errors = [];
    $bom = $code !== '' && eppWoBoms($site, $type, $code) ? eppWoBom($code, $site, $type) : null;
    if ($code === '') {
        $errors['bomCode'] = "Please select the BOM.";
    } elseif (!$bom) {
        $errors['bomCode'] = "This BOM can't be used for a work order (not confirmed, or its item isn't active).";
    } elseif ($bom['blocked'] !== '') {
        $errors['bomCode'] = $bom['blocked'] . '.';
    } elseif (!in_array($opr, $bom['operations'], true)) {
        $errors['operation'] = "Please select the operation.";
    }
    if ($date === '') {
        $errors['date'] = "Please enter the date.";
    } elseif (($fr !== '' && $date < $fr) || ($to !== '' && $date > $to)) {
        $errors['date'] = "The date must be in the chosen year.";
    }
    if ($qty === '') {
        $errors['quantity'] = "Please enter a quantity above 0 (up to 3 decimals).";
    } elseif (strlen($qty) > EPP_WO_QTY_MAX) {
        $errors['quantity'] = "The quantity can be at most " . EPP_WO_QTY_MAX . " characters.";
    }
    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }
    return [$bom, $opr, $date, $qty];
}

/** Adds what eppTaskRaise doesn't keep: the item series the task list groups by, and the task it came from. */
function eppWoTaskMore(string $taskId, string $itemSer, ?string $refTask = null): void
{
    $b = [':p_g' => $itemSer === '' ? null : $itemSer, ':p_ref' => $refTask, ':p_id' => $taskId];
    eppTaskExec("UPDATE BCS_USER_TASKS SET TASK_GRP_DESC = :p_g, REF_TASK_ID = :p_ref WHERE ID = TO_NUMBER(:p_id)", $b);
}

/**
 * A new task dated $dateIso, for the types a work order has several of (eppTaskRaise keeps one per type and record).
 * $more: ref (the task it came from), udf1 (operation), udf2 (item). Returns its ID.
 */
function eppWoTaskAdd(array $master, string $no, string $desc, string $dateIso, string $group, string $site, string $empCode, array $more = []): string
{
    $b = [
        ':p_tid' => (string)$master['ID'], ':p_dt' => $dateIso, ':p_days' => (string)(int)($master['EXPIRY_DAYS'] ?? 0),
        ':p_by' => mb_substr(mb_strtoupper($empCode), 0, 10), ':p_code' => $no, ':p_desc' => mb_substr(mb_strtoupper($desc), 0, 120),
        ':p_grp' => $group === '' ? null : $group, ':p_site' => $site, ':p_ref' => $more['ref'] ?? null, ':p_udf1' => $more['udf1'] ?? null,
        ':p_udf2' => $more['udf2'] ?? null, ':p_new' => '',
    ];
    eppTaskExec(
        "INSERT INTO BCS_USER_TASKS (TASK_ID, CREATED_ON, CREATED_BY, EXPIRE_ON, STATUS, TRAN_CODE, TASK_TYPE, TRAN_DESC, TASK_GRP_DESC,
                                     SITE_CODE, REF_TASK_ID, UDF_1, UDF_2)
         VALUES (:p_tid, TO_DATE(:p_dt, 'YYYY-MM-DD'), :p_by, TO_DATE(:p_dt, 'YYYY-MM-DD') + TO_NUMBER(:p_days), 'O', :p_code, 'A', :p_desc, :p_grp,
                 :p_site, :p_ref, :p_udf1, :p_udf2)
         RETURNING TO_CHAR(ID) INTO :p_new",
        $b,
        [':p_new']
    );
    eppTaskLog((string)$b[':p_new'], (string)$master['ID'], $no, $site, 'O', null, $empCode);
    return (string)$b[':p_new'];
}

/* ---------- the "pnd_wo" task ---------- */

/**
 * Stops unless the order can be decided now: pending, from its company; to authorize also the release date and the alternates
 * chosen. $extra: { relDate, choices: { lineId: alternate's item code } }.
 * Returns { row, relDate, replace: [{ id, operation, itemCode, altCode, quantity, unit }] } for eppWoDecided.
 */
function eppWoCheckDecide(string $no, string $decision, array $extra): array
{
    $w = eppWoRow($no);
    if (!$w) {
        apiResponse(false, "This work order no longer exists.", null, 404);
    }
    if (!in_array(eppWoTrim($w['STATUS']), ['T', 'P'], true)) {
        $what = eppWoStatusText(eppWoTrim($w['STATUS']), (string)($w['REL_ISO'] ?? ''));
        apiResponse(false, "This work order is {$what}, not pending authorization.", null, 409);
    }
    $site = eppWoTrim($w['SITE_CODE']);
    if ($site !== eppTaskSite()) {
        apiResponse(false, "This work order belongs to {$site}. Please choose that company to authorize it.", null, 400);
    }
    $out = ['row' => $w, 'relDate' => '', 'replace' => []];
    if ($decision !== 'C') {
        return $out;
    }
    $rel = eppAdiDate($extra['relDate'] ?? '');
    [, $fr, $to] = eppAdiYear();
    $error = $rel === '' ? "Please enter the release date."
        : (($fr !== '' && $rel < $fr) || ($to !== '' && $rel > $to) ? "The release date must be in the chosen year." : '');
    if ($error !== '') {
        apiResponse(false, $error, null, 400, ['relDate' => $error]);
    }
    $out['relDate'] = $rel;

    $choices = is_array($extra['choices'] ?? null) ? $extra['choices'] : [];
    $used = [];
    $lines = eppWoLoad($no)['lines'] ?? [];
    if (!$lines) {
        apiResponse(false, "This work order has no materials.", null, 400);
    }
    foreach ($lines as $l) {
        $alt = eppWoTrim($choices[$l['id']] ?? '');
        if ($alt !== '' && $alt !== $l['itemCode']) {
            $a = array_values(array_filter($l['alts'], fn($x) => $x['itemCode'] === $alt))[0] ?? null;
            if (!$a) {
                apiResponse(false, "{$alt} isn't an alternate of {$l['itemCode']} any more. Please reload.", null, 409);
            }
            if ($a['short']) {
                apiResponse(false, "Stock not available for {$alt} (operation {$l['operation']}).", null, 400);
            }
            $out['replace'][] = ['id' => $l['id'], 'operation' => $l['operation'], 'itemCode' => $l['itemCode'], 'altCode' => $alt,
                'quantity' => $a['required'], 'unit' => $a['unit']];
        }
        $used[$l['operation']][] = $alt !== '' ? $alt : $l['itemCode'];
    }
    foreach ($out['replace'] as $r) {
        if (count(array_keys($used[$r['operation']], $r['altCode'], true)) > 1) {
            apiResponse(false, "{$r['altCode']} is already used in operation {$r['operation']}. Please choose another item.", null, 400);
        }
    }
    return $out;
}

/** The "pnd_wo" task was decided (see the top of this file). $checked: from eppWoCheckDecide. Runs in the caller's transaction. */
function eppWoDecided(string $no, string $decision, string $remarks, array $task, array $checked, string $empCode): void
{
    $w = $checked['row'];
    $by = mb_substr(mb_strtoupper($empCode), 0, 10);
    if ($decision !== 'C') {
        $size = (int)(multiRec(
            "SELECT CHAR_LENGTH AS N FROM ALL_TAB_COLUMNS
              WHERE OWNER = SYS_CONTEXT('USERENV', 'CURRENT_SCHEMA') AND TABLE_NAME = 'BCS_WORK_ORDER' AND COLUMN_NAME = 'COMMENTS'"
        )[0]['N'] ?? 0) ?: 60;
        $b = [':p_rem' => mb_substr(mb_strtoupper($remarks), 0, $size), ':p_by' => $by, ':p_no' => $no];
        eppTaskExec(
            "UPDATE BCS_WORK_ORDER SET COMMENTS = :p_rem, STATUS = 'X', STATUS_DATE = SYSDATE, CHG_ON = SYSDATE, CHG_BY = :p_by WHERE WORK_ORDER = :p_no",
            $b
        );
        return;
    }

    $site = eppWoTrim($w['SITE_CODE']);
    $item = eppWoTrim($w['ITEM_CODE']);
    $rel = $checked['relDate'];
    $num = fn($bind) => eppItemNumSql($bind);
    $bom = eppWoBom(eppWoTrim($w['BOM_CODE']), $site, eppWoType($w['ORDER_TYPE']));
    $ser = (string)($bom['itemSer'] ?? '');

    // The alternates chosen replace their materials.
    foreach ($checked['replace'] as $r) {
        $b = [':p_alt' => $r['altCode'], ':p_qty' => $r['quantity'], ':p_unit' => $r['unit'] === '' ? null : $r['unit'], ':p_by' => $by, ':p_no' => $no, ':p_id' => $r['id']];
        if (eppTaskExec(
            "UPDATE BCS_WORK_ORDER_DETAILS SET ITEM_CODE = :p_alt, QUANTITY = {$num(':p_qty')}, UNIT = :p_unit, CHG_ON = SYSDATE, CHG_BY = :p_by
              WHERE WORK_ORDER = :p_no AND ROWID = CHARTOROWID(:p_id)",
            $b
        ) !== 1) {
            eppAdiFail("The materials were changed meanwhile. Please reload.");
        }
    }

    // One material issue task per operation (several per order, so not through eppTaskRaise).
    $master = eppTaskMaster('iss_wo');
    if (!$master) {
        eppAdiFail("The \"iss_wo\" task isn't set up (BCS_TASK_MASTER).");
    }
    foreach (array_unique(array_column(eppWoLines($no), 'operation')) as $opr) {
        $desc = ($bom['descr'] ?? '') . '-' . (eppWoTrim($w['ORDER_TYPE']) === 'R' ? ' (REPROCESS) ' : '') . "Operation-{$opr}";
        eppWoTaskAdd($master, $no, $desc, $rel, $ser, $site, $empCode, ['ref' => (string)$task['id'], 'udf1' => $opr]);
    }

    // The quantity being made goes into the WIP location (BCS_SITE_ITEMS.LOC_CODE_APRB), the work order as its lot.
    $loc = eppWoTrim(multiRec(
        "SELECT LOC_CODE_APRB FROM BCS_SITE_ITEMS WHERE ITEM_CODE = :p_item AND SITE_CODE = :p_site",
        [':p_item' => $item, ':p_site' => $site]
    )[0]['LOC_CODE_APRB'] ?? '');
    $res = eppPurPlsql(
        "BEGIN :o_k := TO_CHAR(store_bin_proc.upd_stock_bal_recp(TO_DATE(:p_date, 'YYYY-MM-DD'), :p_item, :p_site, :p_no, 'NA', {$num(':p_qty')},
             :p_loc, 'W-ORD', :p_no, 0, NULL, NULL)); END;",
        [':p_date' => $rel, ':p_item' => $item, ':p_site' => $site, ':p_no' => $no, ':p_qty' => eppPoNumText($w['QTY']), ':p_loc' => $loc === '' ? null : $loc],
        [':o_k']
    );
    $k = eppWoTrim($res[':o_k']);
    if (in_array($k, ['-1', '-8', '-9'], true)) {
        error_log("eppWoDecided: upd_stock_bal_recp returned {$k} for {$no} ({$item}, location '{$loc}')");
        eppAdiFail("Unable to put {$item} in the WIP stock" . ($loc === '' ? " (the site item has no WIP location)" : '') . '.');
    }

    $b = [':p_rel' => $rel, ':p_by' => $by, ':p_no' => $no];
    eppTaskExec(
        "UPDATE BCS_WORK_ORDER SET REL_DATE = TO_DATE(:p_rel, 'YYYY-MM-DD'), STATUS = 'R', STATUS_DATE = SYSDATE, CHG_ON = SYSDATE, CHG_BY = :p_by
          WHERE WORK_ORDER = :p_no",
        $b
    );

    // The BMR task, for who made the order, when the BOM has a process mapping; then in-process QC.
    $name = (string)($bom['itemDescr'] ?? '');
    $next = [['ipqc_qc', "{$item} - {$name}", $empCode]];
    if (multiRec("SELECT 1 AS OK FROM BCS_BOM_PROCESS_MAP WHERE BOM_CODE = :p_bom AND ROWNUM = 1", [':p_bom' => eppWoTrim($w['BOM_CODE'])])) {
        array_unshift($next, ['wo_proc_template', $name, $task['createdBy'] !== '' ? $task['createdBy'] : $empCode]);
    }
    foreach ($next as [$group, $desc, $for]) {
        $id = eppTaskRaise($group, $no, $desc, $for);
        if ($id === null) {
            eppAdiFail("The \"{$group}\" task isn't set up (BCS_TASK_MASTER).");
        }
        eppWoTaskMore($id, $ser, (string)$task['id']);
    }
}
