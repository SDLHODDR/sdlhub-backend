<?php
/*
 * EPP > Production > Transaction > Work Order (Contract) (old subcontrct_wo.php / subcontrct_wo_sv.php): a work order made by
 * a supplier (job work). It becomes a contract work order (BCS_WORK_ORDER type S) once authorized.
 *
 *   BCS_SUB_CONTRACT          ID (trigger), ORD_DATE, SUPP_CODE, REF_ORDER, BOM_CODE, BATCH_QTY, UNIT, PROC_QTY (process quantity),
 *                             REMARKS, SITE_CODE, STATUS N new / T pending authorization / A authorized, CONFIRMED N / Y,
 *                             CONF_DATE, WORK_ORDER (set when authorized).
 *   BCS_SUB_CONTRACT_ISSUE    the materials (REF_ID = the contract's ID): OPERATION 1 the BOM's materials (the item or one of its
 *                             alternates, process quantity x BOM quantity / batch quantity), OPERATION 2 the packing BOMs' materials
 *                             (pack quantity x BOM quantity), with BOM_CODE, ITEM_CODE, QUANTITY, UNIT.
 *   BCS_SUB_CONTRACT_RECPT    the packing BOMs (REF_ID): BOM_CODE, ITEM_CODE (the packed item), QUANTITY (pack quantity),
 *                             UNIT, BATCH_QTY_USED (the process quantity it uses).
 *
 * Flow, as the old page: Work Order tab (date, supplier, reference order, BOM, process quantity, remarks, and per material the
 * item or an alternate with stock); Packing tab (packing BOMs with their pack quantity); Send For Authorization raises the
 * "wo_subcontract" task. Authorizing (with the release date) makes the work order: type S, released, its materials from the
 * contract's, one "iss_wo" task per operation (group CONTRACT), each packed item's pack quantity into its WIP location
 * (upd_stock_bal_recp 'W-ORD', the order as lot). Rejecting sets the contract back to New.
 *
 * Changed from the old page:
 * - the Work Order tab's Save saves the details and the materials together, and replaces the materials saved before (the old
 *   second Save added them again each time); a material left without an item (no stock) isn't saved, as before, but Save says so;
 * - a contract can be changed only while New (the old Save also worked on a sent or authorized one, and set it back to New);
 * - the same packing BOM can't be added twice, and deleting a packing BOM deletes only its own materials (operation 2);
 * - quantities, stock and the BOMs are checked on the server too; NOS quantities are whole numbers (the old Save never rounded).
 */

require_once __DIR__ . "/workOrderCommon.php";
require_once __DIR__ . "/../vendor/vendorCommon.php"; // eppVndSizes

const EPP_SC_PROC = 'subcontrct_wo.php';
const EPP_SC_SCREEN = 'Work Order (Contract)';
const EPP_SC_TASK = 'wo_subcontract';
const EPP_SC_STATUS = ['N' => 'New', 'T' => 'Pending Authorization', 'A' => 'Authorized'];

function eppScAccess(string $empCode, bool $needEdit = false): string
{
    return eppItemAccess($empCode, EPP_SC_PROC, EPP_SC_SCREEN, EPP_SC_TASK, $needEdit);
}

/** Text column length of BCS_SUB_CONTRACT, or $default. */
function eppScSize(string $col, int $default): int
{
    $n = eppVndSizes(['BCS_SUB_CONTRACT'])['BCS_SUB_CONTRACT'][$col] ?? 0;
    return is_int($n) && $n > 0 ? $n : $default;
}

/** The site's active, not black-listed suppliers: [{value, label}] (and $current, when it no longer is one). */
function eppScSuppliers(string $site, string $current = ''): array
{
    $rows = multiRec(
        "SELECT A.SUPP_CODE, A.SUPP_NAME FROM BCS_SUPPLIER A JOIN BCS_SITE_SUPPLIER B ON B.SUPP_CODE = A.SUPP_CODE
          WHERE B.SITE_CODE = :p_site AND A.STATUS = 'A' AND NVL(A.BLACK_LIST, 'N') = 'N'
          ORDER BY A.SH_NAME, A.SUPP_CODE",
        [':p_site' => $site]
    ) ?: [];
    $out = array_map(fn($r) => ['value' => eppWoTrim($r['SUPP_CODE']), 'label' => eppWoTrim($r['SUPP_CODE']) . ' - ' . eppWoTrim($r['SUPP_NAME'])], $rows);
    if ($current !== '' && !in_array($current, array_column($out, 'value'), true)) {
        $name = eppWoTrim(multiRec("SELECT SUPP_NAME FROM BCS_SUPPLIER WHERE SUPP_CODE = :p_c", [':p_c' => $current])[0]['SUPP_NAME'] ?? '');
        $out[] = ['value' => $current, 'label' => $current . ($name !== '' ? " - {$name}" : '')];
    }
    return $out;
}

/**
 * BOMs of the site with an active item and series: [{value, label}]. $pack: the Packing tab's (sellable items, confirmed BOMs),
 * else the Work Order tab's (as the old page, not only confirmed ones).
 */
function eppScBoms(string $site, bool $pack, string $bom = ''): array
{
    $b = [':p_site' => $site];
    if ($bom !== '') {
        $b[':p_bom'] = $bom;
    }
    return array_map(fn($r) => [
        'value' => eppWoTrim($r['BOM_CODE']),
        'label' => eppWoTrim($r['BOM_CODE']) . ' - ' . eppWoTrim($r['DESCR']),
    ], multiRec(
        "SELECT A.BOM_CODE, A.DESCR
           FROM BCS_BOM A
          WHERE A.SITE_CODE = :p_site" . ($pack ? " AND A.CONFIRMED = 'Y'" : '') . ($bom !== '' ? " AND A.BOM_CODE = :p_bom" : '') . "
            AND EXISTS (SELECT 1 FROM BCS_SITE_ITEMS B
                          JOIN BCS_ITEM D ON D.ITEM_CODE = B.ITEM_CODE AND D.STATUS = 'A'
                          JOIN BCS_ITEMSER E ON E.ITEM_SER = B.ITEM_SER AND E.STATUS = 'A'
                          JOIN BCS_SITE_ITEMSER C ON C.ITEM_SER = B.ITEM_SER AND C.SITE_CODE = B.SITE_CODE
                         WHERE B.SITE_CODE = A.SITE_CODE AND B.ITEM_CODE = A.ITEM_CODE" . ($pack ? " AND LOWER(C.SELLABLE) = 'y'" : '') . ")
          ORDER BY A.DESCR, A.BOM_CODE",
        $b
    ) ?: []);
}

/** A BOM for the form, or null: eppWoBom's, blocked only without a batch quantity (operations aren't needed here). */
function eppScBom(string $bom, string $site): ?array
{
    $b = $bom === '' ? null : eppWoBom($bom, $site, 'P');
    if ($b) {
        $b['blocked'] = (float)$b['batchQty'] > 0 ? '' : 'Batch quantity not defined in the BOM';
        unset($b['shelfLife']);
    }
    return $b;
}

/** The BOM's materials (operation 1 on, each item once per operation): [{ id, operation, itemCode, bomQty }]. */
function eppScBomLines(string $bom): array
{
    return array_map(fn($r) => [
        'id' => eppPoNumText($r['OPR']) . '|' . eppWoTrim($r['ITEM_CODE']), 'operation' => eppPoNumText($r['OPR']),
        'itemCode' => eppWoTrim($r['ITEM_CODE']), 'bomQty' => eppPoNumText($r['QTY']),
    ], multiRec(
        "SELECT " . eppWoNum('OPERATION') . " AS OPR, ITEM_CODE, " . eppWoNum('SUM(QTY_PER)') . " AS QTY
           FROM BCS_BOMDET WHERE BOM_CODE = :p_bom AND OPERATION >= 1
          GROUP BY OPERATION, ITEM_CODE ORDER BY OPERATION, ITEM_CODE",
        [':p_bom' => $bom]
    ) ?: []);
}

/** The contract's row, or null. */
function eppScRow(string $id): ?array
{
    if (!ctype_digit($id)) {
        return null;
    }
    return multiRec(
        "SELECT TO_CHAR(ID) AS ID, TO_CHAR(ORD_DATE, 'YYYY-MM-DD') AS ORD_ISO, SUPP_CODE, REF_ORDER, BOM_CODE, " . eppWoNum('BATCH_QTY') . " AS BATCH,
                UNIT, " . eppWoNum('PROC_QTY') . " AS QTY, REMARKS, SITE_CODE, NVL(STATUS, 'N') AS STATUS, WORK_ORDER,
                TO_CHAR(CONF_DATE, 'YYYY-MM-DD') AS CONF_ISO
           FROM BCS_SUB_CONTRACT WHERE ID = TO_NUMBER(:p_id)",
        [':p_id' => $id]
    )[0] ?? null;
}

/** The saved materials: [{ operation, bomCode, itemCode, quantity, unit }]. $opr: only that operation. */
function eppScIssue(string $id, ?string $opr = null): array
{
    $b = [':p_id' => $id];
    if ($opr !== null) {
        $b[':p_opr'] = $opr;
    }
    return array_map(fn($r) => [
        'operation' => eppPoNumText($r['OPR']), 'bomCode' => eppWoTrim($r['BOM_CODE']), 'itemCode' => eppWoTrim($r['ITEM_CODE']),
        'quantity' => eppWoQ3($r['QTY']) ?? '0.000', 'unit' => eppWoTrim($r['UNIT']),
    ], multiRec(
        "SELECT " . eppWoNum('OPERATION') . " AS OPR, BOM_CODE, ITEM_CODE, " . eppWoNum('QUANTITY') . " AS QTY, UNIT
           FROM BCS_SUB_CONTRACT_ISSUE WHERE REF_ID = TO_NUMBER(:p_id)" . ($opr !== null ? " AND OPERATION = TO_NUMBER(:p_opr)" : '') . "
          ORDER BY OPERATION, BOM_CODE, ROWID",
        $b
    ) ?: []);
}

/**
 * The Work Order tab's materials of the BOM for a process quantity: eppWoMaterials's lines, each with `chosen` (the saved item:
 * the material or an alternate; '' when none was saved). $saved: eppScIssue(id, '1') of a saved contract, else null (new: the
 * material when it has stock, else its only alternate with stock).
 */
function eppScMaterials(string $bom, string $qty, string $batchQty, string $site, string $dateIso, ?array $saved): array
{
    $lines = eppWoMaterials(eppScBomLines($bom), $bom, $qty, $batchQty, $site, $dateIso);
    $savedCodes = $saved === null ? null : array_column($saved, 'itemCode');
    foreach ($lines as &$l) {
        $codes = array_merge([$l['itemCode']], array_column($l['alts'], 'itemCode'));
        if ($savedCodes !== null) {
            $l['chosen'] = array_values(array_intersect($codes, $savedCodes))[0] ?? '';
            continue;
        }
        $withStock = array_values(array_filter($l['alts'], fn($a) => !$a['short']));
        $l['chosen'] = !$l['short'] ? $l['itemCode'] : (count($withStock) === 1 ? $withStock[0]['itemCode'] : '');
    }
    unset($l);
    return $lines;
}

/** The packing BOMs with their materials (stock on $dateIso): [{ id, bomCode, bomDescr, itemCode, itemName, quantity, used, unit, lines }]. */
function eppScPacks(string $id, string $site, string $dateIso): array
{
    $packs = multiRec(
        "SELECT TO_CHAR(R.ID) AS ID, R.BOM_CODE, R.ITEM_CODE, " . eppWoNum('R.QUANTITY') . " AS QTY, " . eppWoNum('R.BATCH_QTY_USED') . " AS USED, R.UNIT,
                (SELECT MAX(B.DESCR) FROM BCS_BOM B WHERE B.BOM_CODE = R.BOM_CODE) AS BOM_DESCR,
                (SELECT MAX(I.DESCR) FROM BCS_ITEM I WHERE I.ITEM_CODE = R.ITEM_CODE) AS ITEM_DESCR
           FROM BCS_SUB_CONTRACT_RECPT R WHERE R.REF_ID = TO_NUMBER(:p_id) ORDER BY R.ID",
        [':p_id' => $id]
    ) ?: [];
    $issue = eppScIssue($id, '2');
    $items = eppWoItems($site, $dateIso, array_column($issue, 'itemCode'));
    $per = [];
    foreach ($packs as $p) {
        foreach (multiRec(
            "SELECT ITEM_CODE, " . eppWoNum('SUM(QTY_PER)') . " AS QTY FROM BCS_BOMDET WHERE BOM_CODE = :p_bom AND OPERATION >= 1 GROUP BY ITEM_CODE",
            [':p_bom' => eppWoTrim($p['BOM_CODE'])]
        ) ?: [] as $r) {
            $per[eppWoTrim($p['BOM_CODE'])][eppWoTrim($r['ITEM_CODE'])] = eppWoQ3($r['QTY']) ?? '';
        }
    }
    return array_map(function ($p) use ($issue, $items, $per) {
        $bom = eppWoTrim($p['BOM_CODE']);
        $lines = [];
        foreach ($issue as $n => $l) {
            if ($l['bomCode'] !== $bom) {
                continue;
            }
            $i = $items[$l['itemCode']] ?? ['descr' => '', 'stock' => null, 'inProgress' => '0.000', 'expectedOn' => ''];
            $lines[] = [
                'key' => "{$bom}|{$n}", 'itemCode' => $l['itemCode'], 'descr' => $i['descr'], 'unit' => $l['unit'],
                'bomQty' => $per[$bom][$l['itemCode']] ?? '', 'required' => $l['quantity'], 'stock' => $i['stock'],
                'short' => $i['stock'] === null || (float)$l['quantity'] > (float)$i['stock'],
                'inProgress' => $i['inProgress'], 'expectedOn' => $i['expectedOn'],
            ];
        }
        return [
            'id' => (string)$p['ID'], 'bomCode' => $bom, 'bomDescr' => eppWoTrim($p['BOM_DESCR']), 'itemCode' => eppWoTrim($p['ITEM_CODE']),
            'itemName' => eppWoTrim($p['ITEM_CODE']) . ' - ' . eppWoTrim($p['ITEM_DESCR']), 'quantity' => eppWoQ3($p['QTY']) ?? '0.000',
            'used' => eppWoQ3($p['USED']) ?? '0.000', 'unit' => eppWoTrim($p['UNIT']), 'lines' => $lines,
        ];
    }, $packs);
}

/** { contract, bom, lines (Work Order tab), issued (its saved materials, with names), packs } for the screen, or null. */
function eppScLoad(string $id): ?array
{
    $r = eppScRow($id);
    if (!$r) {
        return null;
    }
    $site = eppWoTrim($r['SITE_CODE']);
    $status = eppWoTrim($r['STATUS']);
    $date = (string)$r['ORD_ISO'];
    $bomCode = eppWoTrim($r['BOM_CODE']);
    $bom = eppScBom($bomCode, $site);
    $qty = eppPoNumText($r['QTY']);
    $saved = eppScIssue($id, '1');
    $names = eppWoItems($site, $date, array_column($saved, 'itemCode'));
    $supp = eppWoTrim($r['SUPP_CODE']);
    $suppName = $supp === '' ? '' : eppWoTrim(multiRec("SELECT SUPP_NAME FROM BCS_SUPPLIER WHERE SUPP_CODE = :p_c", [':p_c' => $supp])[0]['SUPP_NAME'] ?? '');
    return [
        'contract' => [
            'id'         => (string)$r['ID'],
            'site'       => $site,
            'date'       => $date,
            'suppCode'   => $supp,
            'suppName'   => $suppName,
            'refOrder'   => eppWoTrim($r['REF_ORDER']),
            'bomCode'    => $bomCode,
            'bomDescr'   => (string)($bom['descr'] ?? ''),
            'batchQty'   => eppWoQ3($r['BATCH']) ?? '0.000',
            'unit'       => eppWoTrim($r['UNIT']),
            'quantity'   => eppWoQ3($qty) ?? '',
            'remarks'    => eppWoTrim($r['REMARKS']),
            'status'     => $status,
            'statusText' => EPP_SC_STATUS[$status] ?? $status,
            'workOrder'  => eppWoTrim($r['WORK_ORDER']),
            'relDate'    => $r['WORK_ORDER'] ? (string)(multiRec(
                "SELECT TO_CHAR(REL_DATE, 'YYYY-MM-DD') AS D FROM BCS_WORK_ORDER WHERE WORK_ORDER = :p_no",
                [':p_no' => eppWoTrim($r['WORK_ORDER'])]
            )[0]['D'] ?? '') : '',
        ],
        'bom'    => $bom,
        'lines'  => $status === 'N' && $bom ? eppScMaterials($bomCode, $qty, $bom['batchQty'], $site, $date, $saved) : [],
        'issued' => array_map(fn($l) => $l + ['descr' => $names[$l['itemCode']]['descr'] ?? ''], $saved),
        'packs'  => eppScPacks($id, $site, $date),
    ];
}

/** The site's contracts of the chosen year for the picker, latest first: [{value, label}]. */
function eppScList(string $site): array
{
    [, $fr, $to] = eppAdiYear();
    if ($fr === '' || $to === '') {
        return [];
    }
    return array_map(fn($r) => [
        'value' => (string)$r['ID'],
        'label' => eppWoTrim($r['REF_ORDER']) . ' - ' . eppWoTrim($r['BOM_CODE']) . ' - ' . eppWoTrim($r['DESCR']),
    ], multiRec(
        "SELECT TO_CHAR(W.ID) AS ID, W.REF_ORDER, W.BOM_CODE, (SELECT MAX(B.DESCR) FROM BCS_BOM B WHERE B.BOM_CODE = W.BOM_CODE) AS DESCR
           FROM BCS_SUB_CONTRACT W
          WHERE W.SITE_CODE = :p_site AND W.ORD_DATE BETWEEN TO_DATE(:p_fr, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD')
          ORDER BY W.ID DESC",
        [':p_site' => $site, ':p_fr' => $fr, ':p_to' => $to]
    ) ?: []);
}

/** The site's contracts of a month (the table view), latest first. */
function eppScMonth(string $site, string $month): array
{
    return array_map(fn($r) => [
        'id'         => (string)$r['ID'],
        'date'       => (string)$r['ORD_ISO'],
        'refOrder'   => eppWoTrim($r['REF_ORDER']),
        'supplier'   => trim(eppWoTrim($r['SUPP_CODE']) . ' - ' . eppWoTrim($r['SUPP_NAME']), ' -'),
        'bom'        => eppWoTrim($r['BOM_CODE']) . ' - ' . eppWoTrim($r['DESCR']),
        'quantity'   => eppWoQ3($r['QTY']) ?? '',
        'unit'       => eppWoTrim($r['UNIT']),
        'workOrder'  => eppWoTrim($r['WORK_ORDER']),
        'status'     => eppWoTrim($r['STATUS']),
        'statusText' => EPP_SC_STATUS[eppWoTrim($r['STATUS'])] ?? eppWoTrim($r['STATUS']),
    ], multiRec(
        "SELECT TO_CHAR(W.ID) AS ID, TO_CHAR(W.ORD_DATE, 'YYYY-MM-DD') AS ORD_ISO, W.REF_ORDER, W.SUPP_CODE, W.BOM_CODE, W.UNIT,
                " . eppWoNum('W.PROC_QTY') . " AS QTY, W.WORK_ORDER, NVL(W.STATUS, 'N') AS STATUS,
                (SELECT MAX(S.SUPP_NAME) FROM BCS_SUPPLIER S WHERE S.SUPP_CODE = W.SUPP_CODE) AS SUPP_NAME,
                (SELECT MAX(B.DESCR) FROM BCS_BOM B WHERE B.BOM_CODE = W.BOM_CODE) AS DESCR
           FROM BCS_SUB_CONTRACT W
          WHERE W.SITE_CODE = :p_site AND TRUNC(W.ORD_DATE, 'MM') = TO_DATE(:p_mon, 'YYYY-MM')
          ORDER BY W.ORD_DATE DESC, W.ID DESC",
        [':p_site' => $site, ':p_mon' => $month]
    ) ?: []);
}

/** Locks the contract for a change; stops unless it is the site's and still New. Returns its row. */
function eppScEditable(string $id, string $site): array
{
    $r = eppScRow($id);
    if (!$r || eppWoTrim($r['SITE_CODE']) !== $site) {
        apiResponse(false, "This work order (contract) wasn't found for the chosen company.", null, 404);
    }
    $b = [':p_id' => $id];
    eppTaskExec("UPDATE BCS_SUB_CONTRACT SET STATUS = STATUS WHERE ID = TO_NUMBER(:p_id)", $b); // waits for another change of it
    $r = eppScRow($id);
    if (eppWoTrim($r['STATUS']) !== 'N') {
        apiResponse(false, "This work order (contract) is " . (EPP_SC_STATUS[eppWoTrim($r['STATUS'])] ?? eppWoTrim($r['STATUS'])) . " and can't be changed.", null, 409);
    }
    return $r;
}

/** Pack quantity x BOM quantity: whole for NOS, else 3 decimals (the packing BOMs' materials, as the old page). */
function eppScPackQty(string $qty, string $bomQty, string $unit): string
{
    $q = (float)$qty * (float)$bomQty;
    return number_format($unit === 'NOS' ? round($q) : round($q, 3), 3, '.', '');
}

/* ---------- the "wo_subcontract" task ---------- */

/** Stops unless the contract can be decided now. $extra: { relDate }. Returns { row, relDate } for eppScDecided. */
function eppScCheckDecide(string $id, string $decision, array $extra): array
{
    $r = eppScRow($id);
    if (!$r) {
        apiResponse(false, "This work order (contract) no longer exists.", null, 404);
    }
    if (eppWoTrim($r['STATUS']) !== 'T') {
        apiResponse(false, "This work order (contract) is " . (EPP_SC_STATUS[eppWoTrim($r['STATUS'])] ?? eppWoTrim($r['STATUS'])) . ", not pending authorization.", null, 409);
    }
    $site = eppWoTrim($r['SITE_CODE']);
    if ($site !== eppTaskSite()) {
        apiResponse(false, "This work order (contract) belongs to {$site}. Please choose that company to authorize it.", null, 400);
    }
    if ($decision !== 'C') {
        return ['row' => $r, 'relDate' => ''];
    }
    $rel = eppAdiDate($extra['relDate'] ?? '');
    [, $fr, $to] = eppAdiYear();
    $error = $rel === '' ? "Please enter the release date."
        : (($fr !== '' && $rel < $fr) || ($to !== '' && $rel > $to) ? "The release date must be in the chosen year." : '');
    if ($error !== '') {
        apiResponse(false, $error, null, 400, ['relDate' => $error]);
    }
    if (!eppScIssue($id, '1') || !multiRec("SELECT 1 AS OK FROM BCS_SUB_CONTRACT_RECPT WHERE REF_ID = TO_NUMBER(:p_id) AND ROWNUM = 1", [':p_id' => $id])) {
        apiResponse(false, "This work order (contract) has no materials or no packing.", null, 400);
    }
    return ['row' => $r, 'relDate' => $rel];
}

/** The "wo_subcontract" task was decided (see the top of this file). Runs in the caller's transaction. */
function eppScDecided(string $id, string $decision, array $task, array $checked, string $empCode): void
{
    $r = $checked['row'];
    $by = mb_substr(mb_strtoupper($empCode), 0, 10);
    $b = [':p_id' => $id];
    if ($decision !== 'C') {
        eppTaskExec("UPDATE BCS_SUB_CONTRACT SET STATUS = 'N' WHERE ID = TO_NUMBER(:p_id) AND STATUS = 'T'", $b);
        return;
    }

    $site = eppWoTrim($r['SITE_CODE']);
    $rel = $checked['relDate'];
    $bomCode = eppWoTrim($r['BOM_CODE']);
    $bom = eppScBom($bomCode, $site);
    if (!$bom) {
        eppAdiFail("The BOM {$bomCode} no longer exists.");
    }
    [$year] = eppAdiYear();
    $no = eppWoTrim(multiRec("SELECT utility_proc.get_tranId(:p_site, :p_yr, 'WO') AS NO FROM DUAL", [':p_site' => $site, ':p_yr' => $year])[0]['NO'] ?? '');
    if ($no === '') {
        error_log("eppScDecided: utility_proc.get_tranId('{$site}', '{$year}', 'WO') returned no order number");
        eppAdiFail("Unable to generate the work order number for {$site} (transaction series WO). Please check its number series set-up.");
    }
    $num = fn($bind) => eppItemNumSql($bind);

    $b = [
        ':p_no' => $no, ':p_item' => $bom['itemCode'], ':p_site' => $site, ':p_qty' => eppPoNumText($r['QTY']), ':p_date' => (string)$r['ORD_ISO'],
        ':p_rel' => $rel, ':p_days' => (string)$bom['days'], ':p_bom' => $bomCode, ':p_by' => $by, ':p_batch' => $bom['batchQty'],
    ];
    eppTaskExec(
        "INSERT INTO BCS_WORK_ORDER (WORK_ORDER, ORDER_TYPE, ITEM_CODE, SITE_CODE, QUANTITY, ORD_DATE, REL_DATE, DUE_DATE, STATUS, STATUS_DATE,
                                     BOM_CODE, CHG_ON, CHG_BY, CURRENT_BATCH_QTY, COMMENTS, LAST_OPERATION)
         VALUES (:p_no, 'S', :p_item, :p_site, {$num(':p_qty')}, TO_DATE(:p_date, 'YYYY-MM-DD'), TO_DATE(:p_rel, 'YYYY-MM-DD'),
                 TO_DATE(:p_date, 'YYYY-MM-DD') + {$num(':p_days')}, 'R', TRUNC(SYSDATE), :p_bom, SYSDATE, :p_by, {$num(':p_batch')},
                 'SUBCONTARCT WO', 1)",
        $b
    );
    $issue = eppScIssue($id);
    foreach ($issue as $l) {
        $b = [
            ':p_no' => $no, ':p_opr' => $l['operation'], ':p_item' => $l['itemCode'], ':p_qty' => $l['quantity'],
            ':p_unit' => $l['unit'] === '' ? null : $l['unit'], ':p_site' => $site, ':p_by' => $by,
        ];
        eppTaskExec(
            "INSERT INTO BCS_WORK_ORDER_DETAILS (WORK_ORDER, OPERATION, ITEM_CODE, QUANTITY, UNIT, ALLOC_QTY, SITE_CODE, CHG_ON, CHG_BY)
             VALUES (:p_no, {$num(':p_opr')}, :p_item, {$num(':p_qty')}, :p_unit, 0, :p_site, SYSDATE, :p_by)",
            $b
        );
    }

    // One material issue task per operation, grouped as CONTRACT (as the old page).
    $master = eppTaskMaster('iss_wo');
    if (!$master) {
        eppAdiFail("The \"iss_wo\" task isn't set up (BCS_TASK_MASTER).");
    }
    foreach (array_unique(array_column($issue, 'operation')) as $opr) {
        eppWoTaskAdd($master, $no, "{$bom['descr']} - OPERATION-{$opr}", $rel, 'CONTRACT', $site, $empCode, ['ref' => (string)$task['id'], 'udf1' => $opr]);
    }

    // Each packed item's pack quantity goes into its WIP location (BCS_SITE_ITEMS.LOC_CODE_APRB), the work order as its lot.
    foreach (multiRec(
        "SELECT R.ITEM_CODE, " . eppWoNum('R.QUANTITY') . " AS QTY, S.LOC_CODE_APRB
           FROM BCS_SUB_CONTRACT_RECPT R LEFT JOIN BCS_SITE_ITEMS S ON S.ITEM_CODE = R.ITEM_CODE AND S.SITE_CODE = :p_site
          WHERE R.REF_ID = TO_NUMBER(:p_id) ORDER BY R.ID",
        [':p_id' => $id, ':p_site' => $site]
    ) ?: [] as $p) {
        $item = eppWoTrim($p['ITEM_CODE']);
        $loc = eppWoTrim($p['LOC_CODE_APRB']);
        $res = eppPurPlsql(
            "BEGIN :o_k := TO_CHAR(store_bin_proc.upd_stock_bal_recp(TO_DATE(:p_date, 'YYYY-MM-DD'), :p_item, :p_site, :p_no, 'NA', {$num(':p_qty')},
                 :p_loc, 'W-ORD', :p_no, 0, NULL, NULL)); END;",
            [':p_date' => $rel, ':p_item' => $item, ':p_site' => $site, ':p_no' => $no, ':p_qty' => eppPoNumText($p['QTY']), ':p_loc' => $loc === '' ? null : $loc],
            [':o_k']
        );
        $k = eppWoTrim($res[':o_k']);
        if (in_array($k, ['-1', '-8', '-9'], true)) {
            error_log("eppScDecided: upd_stock_bal_recp returned {$k} for {$no} ({$item}, location '{$loc}')");
            eppAdiFail("Unable to put {$item} in the WIP stock" . ($loc === '' ? " (the site item has no WIP location)" : '') . '.');
        }
    }

    $b = [':p_no' => $no, ':p_id' => $id];
    eppTaskExec("UPDATE BCS_SUB_CONTRACT SET WORK_ORDER = :p_no, STATUS = 'A', CONFIRMED = 'Y', CONF_DATE = SYSDATE WHERE ID = TO_NUMBER(:p_id)", $b);
    $b = [':p_no' => $no, ':p_id' => $id];
    eppTaskExec("UPDATE BCS_SUB_CONTRACT_ISSUE SET WORK_ORDER = :p_no WHERE REF_ID = TO_NUMBER(:p_id)", $b);
    $b = [':p_no' => $no, ':p_id' => $id];
    eppTaskExec("UPDATE BCS_SUB_CONTRACT_RECPT SET WORK_ORDER = :p_no WHERE REF_ID = TO_NUMBER(:p_id)", $b);
}
