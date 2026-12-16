<?php
/*
 * EPP > Production > Transaction > Work Order Issue (old work_order_issue.php / work_order_sv.php): issues the materials of one
 * operation of a released work order, lot by lot and bin by bin.
 *
 *   BCS_WORK_ORDER_ISSUE  TRAN_ID (utility_proc.get_tranId(site, year, 'WI')), TRAN_DATE, WORK_ORDER, OPERATION, ITEM_CODE (the
 *                         order's), TRAN_TYPE 'I' ('A' adhoc request, 'R' return: their own pages), REMARKS, DEPT_CODE, TASK_ID (the
 *                         "iss_wo" task), STATUS N new / T sent / A authorized, CONFIRMED N / Y, CONF_ON, CONF_BY.
 *   BCS_WO_ISSUE_DETAILS  one line per item + lot + bin: QUANTITY, CONF_QTY (the same), RATE (the lot's), LOC_CODE (the site
 *                         item's approved location; the rejected one for the item itself of a reprocess order), ACCT_CODE_WP, CCTR_CODE_WP.
 *
 * Flow, as the old page. Authorizing a work order raises one "iss_wo" task per operation. From it: issue date and remark, Get Data
 * shows each material's lots with stock on the date, tick lots and give quantities, at most what the order still needs. Send For
 * Authorization allocates the stock (alloct_stock_bal 'W-ISS') and raises "mat_wo"; rejecting that releases it, back to New.
 * Authorizing (with a confirm date):
 *   - posts the accounts (bcs_gentran.gentran 'W-ISS': each material's inventory account to the order's WIP account, by BCS_ACCT_INST);
 *   - takes the stock out (upd_stock_bal), and adds the issue's value to the rate of the order's lot in WIP;
 *   - closes the "iss_wo" task once the operation is fully issued (else it stays open for the rest), and then makes the BOM's
 *     interim tests of the operation ("intrm_test_release" tasks);
 *   - raises "rec_wo" (receipt), for the item and each by product, once the whole order is issued;
 *   - raises "mat_wo_indent" (who weighed and checked) when the BOM has a process mapping.
 *
 * Changed from the old page:
 * - an issue can also be started from the screen: it lists the open "iss_wo" tasks the user may act on;
 * - quantities are checked against the stock and the order on the server too; a sent issue can't be changed;
 * - returns and adhoc issues no longer count as issued quantity when it checks whether the order is complete;
 * - the item itself of a reprocess order is offered from the rejected location (it showed approved lots, but saved rejected);
 * - the dates can't be in the future, nor the confirm date before the issue date;
 * - contract work orders (type S) can't be authorized here yet: their receipt costing belongs to the Contract page.
 */

require_once __DIR__ . "/workOrderCommon.php";
require_once __DIR__ . "/../vendor/vendorCommon.php"; // eppVndSizes

const EPP_WI_PROC = 'work_order_issue.php';
const EPP_WI_SCREEN = 'Work Order Issue';
const EPP_WI_TASK = 'iss_wo';
const EPP_WI_AUTH = 'mat_wo';
const EPP_WI_STATUS = ['N' => 'New', 'T' => 'Pending Authorization', 'A' => 'Authorized'];

function eppWiAccess(string $empCode, bool $needEdit = false, string $taskGroup = EPP_WI_AUTH): string
{
    return eppItemAccess($empCode, EPP_WI_PROC, EPP_WI_SCREEN, $taskGroup, $needEdit);
}

function eppWiRemarksMax(): int
{
    $n = eppVndSizes(['BCS_WORK_ORDER_ISSUE'])['BCS_WORK_ORDER_ISSUE']['REMARKS'] ?? 0;
    return is_int($n) && $n > 0 ? $n : 60;
}

/** The open "iss_wo" tasks of the site the user may act on: [{ value: task id, label }]. */
function eppWiPending(string $site, string $empCode): array
{
    $master = eppTaskMaster(EPP_WI_TASK);
    if (!$master || !eppTaskHasProfile((string)$master['ID'], $empCode)) {
        return [];
    }
    return array_map(fn($r) => [
        'value' => (string)$r['ID'],
        'label' => eppWoTrim($r['TRAN_CODE']) . ' - Operation ' . eppWoTrim($r['OPR']) . ' - ' . eppWoTrim($r['DESCR']),
    ], multiRec(
        "SELECT TO_CHAR(T.ID) AS ID, T.TRAN_CODE, T.UDF_1 AS OPR, (SELECT MAX(I.DESCR) FROM BCS_ITEM I WHERE I.ITEM_CODE = W.ITEM_CODE) AS DESCR
           FROM BCS_USER_TASKS T JOIN BCS_WORK_ORDER W ON W.WORK_ORDER = T.TRAN_CODE
          WHERE T.TASK_ID = :p_tid AND T.SITE_CODE = :p_site AND T.STATUS = 'O'
            AND ((T.EMP_CODE_FOR IS NULL AND T.CREATED_BY <> :p_me) OR T.EMP_CODE_FOR = :p_me)
          ORDER BY T.TRAN_CODE DESC, T.UDF_1",
        [':p_tid' => (string)$master['ID'], ':p_site' => $site, ':p_me' => mb_strtoupper($empCode)]
    ) ?: []);
}

/** Status of an issue's row: A once confirmed. */
function eppWiStatus(array $r): string
{
    return eppWoTrim($r['CONFIRMED']) === 'Y' ? 'A' : (eppWoTrim($r['STATUS']) === 'T' ? 'T' : 'N');
}

/** The site's issues ($type 'R': returns) for the picker (the chosen year), latest first. */
function eppWiList(string $site, string $type = 'I'): array
{
    [, $fr, $to] = eppAdiYear();
    return array_map(fn($r) => [
        'value' => eppWoTrim($r['TRAN_ID']),
        'label' => eppWoTrim($r['TRAN_ID']) . ' - ' . eppWoTrim($r['WORK_ORDER']) . ' - ' . eppWoTrim($r['DESCR']),
    ], $fr === '' || $to === '' ? [] : (multiRec(
        "SELECT I.TRAN_ID, I.WORK_ORDER, (SELECT MAX(M.DESCR) FROM BCS_ITEM M WHERE M.ITEM_CODE = I.ITEM_CODE) AS DESCR
           FROM BCS_WORK_ORDER_ISSUE I
          WHERE I.SITE_CODE = :p_site AND I.TRAN_TYPE = :p_type
            AND I.TRAN_DATE BETWEEN TO_DATE(:p_fr, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD')
          ORDER BY I.TRAN_ID DESC",
        [':p_site' => $site, ':p_type' => $type, ':p_fr' => $fr, ':p_to' => $to]
    ) ?: []));
}

/** The site's issues ($type 'R': returns) of a month (the table view), latest first. */
function eppWiMonth(string $site, string $month, string $type = 'I'): array
{
    return array_map(function ($r) {
        $st = eppWiStatus($r);
        return [
            'issueNo' => eppWoTrim($r['TRAN_ID']), 'date' => (string)$r['DT'], 'workOrder' => eppWoTrim($r['WORK_ORDER']),
            'item' => eppWoTrim($r['ITEM_CODE']) . ' - ' . eppWoTrim($r['DESCR']), 'operation' => eppPoNumText($r['OPR']),
            'remarks' => eppWoTrim($r['REMARKS']), 'confDate' => (string)($r['CONF'] ?? ''), 'status' => $st, 'statusText' => EPP_WI_STATUS[$st],
        ];
    }, multiRec(
        "SELECT I.TRAN_ID, TO_CHAR(I.TRAN_DATE, 'YYYY-MM-DD') AS DT, I.WORK_ORDER, I.ITEM_CODE, TO_CHAR(I.OPERATION) AS OPR, I.REMARKS, I.STATUS,
                I.CONFIRMED, TO_CHAR(I.CONF_ON, 'YYYY-MM-DD') AS CONF, (SELECT MAX(M.DESCR) FROM BCS_ITEM M WHERE M.ITEM_CODE = I.ITEM_CODE) AS DESCR
           FROM BCS_WORK_ORDER_ISSUE I
          WHERE I.SITE_CODE = :p_site AND I.TRAN_TYPE = :p_type AND TRUNC(I.TRAN_DATE, 'MM') = TO_DATE(:p_mon, 'YYYY-MM')
          ORDER BY I.TRAN_DATE DESC, I.TRAN_ID DESC",
        [':p_site' => $site, ':p_type' => $type, ':p_mon' => $month]
    ) ?: []);
}

/** An issue's row, or null. $where: on alias I. */
function eppWiRow(string $where, array $binds): ?array
{
    return multiRec(
        "SELECT * FROM (
            SELECT I.TRAN_ID, TO_CHAR(I.TRAN_DATE, 'YYYY-MM-DD') AS DT, I.WORK_ORDER, TO_CHAR(I.OPERATION) AS OPR, I.SITE_CODE, I.TRAN_TYPE, I.REMARKS,
                   I.STATUS, I.CONFIRMED, TO_CHAR(I.CONF_ON, 'YYYY-MM-DD') AS CONF, TO_CHAR(I.TASK_ID) AS TASK_ID, TO_CHAR(I.ADHOC_REQ_ID) AS ADHOC
              FROM BCS_WORK_ORDER_ISSUE I
             WHERE {$where}
             ORDER BY I.TRAN_ID DESC)
          WHERE ROWNUM = 1",
        $binds
    )[0] ?? null;
}

function eppWiById(string $id): ?array
{
    return $id === '' ? null : eppWiRow("I.TRAN_ID = :p_id", [':p_id' => $id]);
}

/** The operation's issue not authorized yet (one at a time), or null. */
function eppWiOpenIssue(string $wo, string $opr): ?array
{
    return eppWiRow(
        "I.WORK_ORDER = :p_wo AND I.OPERATION = :p_opr AND I.TRAN_TYPE = 'I' AND NVL(I.CONFIRMED, 'N') <> 'Y'",
        [':p_wo' => $wo, ':p_opr' => $opr]
    );
}

/** An issue's lines: item, lot, bin => { quantity, rate, loc, mfgDate, expDate }. */
function eppWiLines(string $id, string $site): array
{
    $last = fn($col) => "(SELECT TO_CHAR(MAX(B.{$col}) KEEP (DENSE_RANK LAST ORDER BY B.ASON_DATE), 'YYYY-MM-DD') FROM BCS_STOCK_BALANCE B
                           WHERE B.ITEM_CODE = D.ITEM_CODE AND B.LOT_NO = D.LOT_NO AND B.SITE_CODE = :p_site AND B.LOC_CODE = D.LOC_CODE)";
    return array_map(fn($r) => [
        'itemCode' => eppWoTrim($r['ITEM_CODE']), 'lot' => eppWoTrim($r['LOT_NO']), 'bin' => eppWoTrim($r['BIN']), 'loc' => eppWoTrim($r['LOC_CODE']),
        'quantity' => eppWoQ3($r['QTY']) ?? '0.000', 'rate' => eppPoNumText($r['RATE']) ?: '0',
        'mfgDate' => (string)($r['MFG'] ?? ''), 'expDate' => (string)($r['EXPD'] ?? ''),
    ], multiRec(
        "SELECT D.ITEM_CODE, D.LOT_NO, NVL(D.BIN_NO, 'NA') AS BIN, D.LOC_CODE, " . eppWoNum('D.CONF_QTY') . " AS QTY, " . eppWoNum('D.RATE') . " AS RATE,
                {$last('MFG_DATE')} AS MFG, {$last('EXP_DATE')} AS EXPD
           FROM BCS_WO_ISSUE_DETAILS D WHERE D.TRAN_ID = :p_id
          ORDER BY D.ITEM_CODE, D.LOT_NO, D.BIN_NO",
        [':p_id' => $id, ':p_site' => $site]
    ) ?: []);
}

/**
 * The materials of the operation (of the adhoc request, for an adhoc issue): what the order needs, what other issues took and what
 * is left: [{ itemCode, descr, unit, loc, woQty, issuedQty, maxQty }].
 */
function eppWiNeeds(array $wo, string $opr, string $exceptId, string $type = 'I', string $adhoc = ''): array
{
    $site = eppWoTrim($wo['SITE_CODE']);
    $no = eppWoTrim($wo['WORK_ORDER']);
    $from = $adhoc !== ''
        ? ["BCS_WO_ADHOC_REQ_DETAILS", " AND N.ADHOC_REQ_ID = :p_adhoc", [':p_adhoc' => $adhoc]]
        : ["BCS_WORK_ORDER_DETAILS", "", []];
    $rows = multiRec(
        "SELECT X.ITEM_CODE, " . eppWoNum('X.QTY') . " AS QTY, S.UNIT, S.LOC_CODE_APRV, S.LOC_CODE_REJ,
                (SELECT MAX(M.DESCR) FROM BCS_ITEM M WHERE M.ITEM_CODE = X.ITEM_CODE) AS DESCR,
                " . eppWoNum("NVL((SELECT SUM(D.CONF_QTY) FROM BCS_WO_ISSUE_DETAILS D JOIN BCS_WORK_ORDER_ISSUE I ON I.TRAN_ID = D.TRAN_ID
                       WHERE I.WORK_ORDER = :p_wo AND I.OPERATION = :p_opr AND I.TRAN_TYPE = :p_type AND I.TRAN_ID <> NVL(:p_id, '-')
                         AND D.ITEM_CODE = X.ITEM_CODE), 0)") . " AS ISSUED
           FROM (SELECT N.ITEM_CODE, SUM(N.QUANTITY) AS QTY FROM {$from[0]} N
                  WHERE N.WORK_ORDER = :p_wo AND N.OPERATION = :p_opr{$from[1]} GROUP BY N.ITEM_CODE) X
           LEFT JOIN BCS_SITE_ITEMS S ON S.ITEM_CODE = X.ITEM_CODE AND S.SITE_CODE = :p_site
          ORDER BY X.ITEM_CODE",
        [':p_wo' => $no, ':p_opr' => $opr, ':p_type' => $type, ':p_id' => $exceptId === '' ? null : $exceptId, ':p_site' => $site] + $from[2]
    ) ?: [];
    return array_map(function ($r) use ($wo) {
        $item = eppWoTrim($r['ITEM_CODE']);
        $qty = round((float)eppPoNumText($r['QTY']), 3);
        $issued = round((float)eppPoNumText($r['ISSUED']), 3);
        $rejected = eppWoTrim($wo['ORDER_TYPE']) === 'R' && $item === eppWoTrim($wo['ITEM_CODE']);
        return [
            'itemCode' => $item, 'descr' => eppWoTrim($r['DESCR']), 'unit' => eppWoTrim($r['UNIT']),
            'loc' => eppWoTrim($rejected ? $r['LOC_CODE_REJ'] : $r['LOC_CODE_APRV']),
            'woQty' => eppWoQ3((string)$qty), 'issuedQty' => eppWoQ3((string)$issued), 'maxQty' => eppWoQ3((string)max(0.0, round($qty - $issued, 3))),
        ];
    }, $rows);
}

function eppWiKey(string $item, string $lot, string $bin): string
{
    return "{$item}|{$lot}|{$bin}";
}

/**
 * The materials with their lots: [{ ...eppWiNeeds, lots: [{ key, lot, bin, mfgDate, expDate, rate, stock, quantity }] }].
 * $dateIso: the lots with stock on it, with the issue's own quantities (editing); '' = only the issue's own lots.
 */
function eppWiItems(array $wo, string $opr, ?array $issue, string $dateIso): array
{
    $site = eppWoTrim($wo['SITE_CODE']);
    $id = $issue ? eppWoTrim($issue['TRAN_ID']) : '';
    $own = [];
    foreach ($id !== '' ? eppWiLines($id, $site) : [] as $l) {
        $own[$l['itemCode']][eppWiKey($l['itemCode'], $l['lot'], $l['bin'])] = $l;
    }
    $out = [];
    foreach (eppWiNeeds($wo, $opr, $id, eppWoTrim($issue['TRAN_TYPE'] ?? 'I') ?: 'I', eppWoTrim($issue['ADHOC'] ?? '')) as $n) {
        $mine = $own[$n['itemCode']] ?? [];
        $lots = [];
        if ($dateIso !== '' && ((float)$n['maxQty'] > 0 || $mine)) {
            foreach (eppAdiItemLots($dateIso, $n['itemCode'], $site, $n['loc']) as $s) {
                $key = eppWiKey($n['itemCode'], $s['lot'], $s['bin']);
                $lots[$key] = ['key' => $key, 'lot' => $s['lot'], 'bin' => $s['bin'], 'mfgDate' => $s['mfgDate'], 'expDate' => $s['expDate'],
                    'rate' => $s['rate'], 'stock' => eppWoQ3($s['balance']), 'quantity' => $mine[$key]['quantity'] ?? ''];
            }
        }
        foreach ($mine as $key => $l) {
            // A saved lot without stock any more stays, to be unticked.
            $lots[$key] ??= ['key' => $key, 'lot' => $l['lot'], 'bin' => $l['bin'], 'mfgDate' => $l['mfgDate'], 'expDate' => $l['expDate'],
                'rate' => $l['rate'], 'stock' => $dateIso !== '' ? '0.000' : null, 'quantity' => $l['quantity']];
        }
        unset($n['loc']);
        $out[] = $n + ['lots' => array_values($lots)];
    }
    return $out;
}

/**
 * What the screen shows: { canEdit, taskId, order: { workOrder, itemName, operation, type }, issue|null, items|null }.
 * $task: the "iss_wo" task (eppTaskLoad) when it is known. $dateIso: Get Data on this date. items null: no date yet.
 */
function eppWiView(array $wo, string $opr, ?array $issue, ?array $task, string $dateIso = ''): array
{
    $st = $issue ? eppWiStatus($issue) : 'N';
    $canEdit = $st === 'N' && $task && $task['canDecide'] && eppWoTrim($wo['SITE_CODE']) === eppTaskSite();
    $item = eppWoTrim($wo['ITEM_CODE']);
    $descr = eppWoTrim(multiRec("SELECT DESCR FROM BCS_ITEM WHERE ITEM_CODE = :p_i", [':p_i' => $item])[0]['DESCR'] ?? '');
    $date = $canEdit ? ($dateIso ?: (string)($issue['DT'] ?? '')) : '';
    return [
        'canEdit' => $canEdit,
        'taskId'  => $task['id'] ?? '',
        'taskOpen' => ($task['status'] ?? '') === 'O',
        'order'   => ['workOrder' => eppWoTrim($wo['WORK_ORDER']), 'itemName' => "{$item} - {$descr}", 'operation' => $opr, 'type' => eppWoTrim($wo['ORDER_TYPE'])],
        'issue'   => $issue ? [
            'issueNo' => eppWoTrim($issue['TRAN_ID']), 'date' => (string)$issue['DT'], 'remarks' => eppWoTrim($issue['REMARKS']),
            'confDate' => (string)($issue['CONF'] ?? ''), 'status' => $st, 'statusText' => EPP_WI_STATUS[$st], 'adhoc' => eppWoTrim($issue['ADHOC']) !== '',
        ] : null,
        'items'   => $issue || $date !== '' ? eppWiItems($wo, $opr, $issue, $date) : null,
    ];
}

/** The "iss_wo" task with its order: [task, order row, operation]; stops when it isn't one the user may see (or act on). */
function eppWiFromTask(string $taskId, string $empCode, bool $act = false): array
{
    $task = eppTaskLoad($taskId, $empCode);
    if (!$task || $task['group'] !== EPP_WI_TASK) {
        apiResponse(false, "This work order issue task wasn't found.", null, 404);
    }
    $wo = eppWoRow($task['tranCode']);
    $opr = eppWoTrim(multiRec("SELECT UDF_1 FROM BCS_USER_TASKS WHERE ID = TO_NUMBER(:p_id)", [':p_id' => $taskId])[0]['UDF_1'] ?? '');
    if (!$wo || $opr === '') {
        apiResponse(false, "This task's work order or operation wasn't found.", null, 404);
    }
    if ($act) {
        $site = eppWoTrim($wo['SITE_CODE']);
        if ($site !== eppTaskSite()) {
            apiResponse(false, "This work order belongs to {$site}. Please choose that company to issue it.", null, 400);
        }
        if ($task['status'] !== 'O') {
            apiResponse(false, "The materials of this operation are already issued.", null, 409);
        }
        if (!$task['canDecide']) {
            apiResponse(false, "You can't issue the materials of this work order.", null, 403);
        }
        if (eppWoTrim($wo['STATUS']) !== 'R') {
            apiResponse(false, "This work order is " . eppWoStatusText(eppWoTrim($wo['STATUS']), (string)($wo['REL_ISO'] ?? '')) . ", not released.", null, 409);
        }
    }
    return [$task, $wo, $opr];
}

/** Runs a store_bin_proc call for each line: 'alloc', 'dealloc' (on the issue date) or 'issue' (on $dateIso). Stops when one fails. */
function eppWiStock(string $kind, string $id, string $site, string $issueDate, array $lines, string $dateIso = ''): void
{
    $q = eppItemNumSql(':p_qty');
    $tail = ":p_item, :p_site, :p_lot, :p_bin, {$q}, :p_loc";
    $d = "TO_DATE(:p_date, 'YYYY-MM-DD')";
    $call = [
        'alloc'   => "store_bin_proc.alloct_stock_bal({$d}, {$tail}, :p_id, 'W-ISS')",
        'dealloc' => "store_bin_proc.dealloct_stock_bal({$d}, {$tail}, :p_id, 'W-ISS')",
        'issue'   => "store_bin_proc.upd_stock_bal(TO_DATE(:p_conf, 'YYYY-MM-DD'), {$tail}, 'W-ISS', :p_id, {$d})",
    ][$kind];
    $what = ['alloc' => 'allocate', 'dealloc' => 'release', 'issue' => 'issue'][$kind];
    foreach ($lines as $l) {
        $k = eppWoTrim(eppPurPlsql("BEGIN :o_k := TO_CHAR({$call}); END;", [
            ':p_date' => $issueDate, ':p_item' => $l['itemCode'], ':p_site' => $site, ':p_lot' => $l['lot'], ':p_bin' => $l['bin'],
            ':p_qty' => $l['quantity'], ':p_loc' => $l['loc'] === '' ? null : $l['loc'], ':p_id' => $id,
        ] + ($kind === 'issue' ? [':p_conf' => $dateIso] : []), [':o_k'])[':o_k']);
        if ($k === '-1') {
            eppAdiFail("Unable to {$what} the stock of {$l['itemCode']} (lot {$l['lot']}, bin {$l['bin']}).");
        }
        if ($k === '-8' || $k === '-9') {
            eppAdiFail("The stock of {$l['itemCode']} (lot {$l['lot']}, bin {$l['bin']}) would go negative.");
        }
    }
}

/* ---------- the "mat_wo" task ---------- */

/** Stops unless the issue can be decided now. $extra: { confDate }. Returns { issue, wo, opr, confDate, lines } for eppWiDecided. */
function eppWiCheckDecide(string $id, string $decision, array $extra): array
{
    $i = eppWiById($id);
    $wo = $i ? eppWoRow(eppWoTrim($i['WORK_ORDER'])) : null;
    if (!$i || !$wo) {
        apiResponse(false, "This issue or its work order no longer exists.", null, 404);
    }
    $st = eppWiStatus($i);
    if ($st !== 'T') {
        apiResponse(false, "This issue is " . EPP_WI_STATUS[$st] . ", not pending authorization.", null, 409);
    }
    $site = eppWoTrim($i['SITE_CODE']);
    if ($site !== eppTaskSite()) {
        apiResponse(false, "This issue belongs to {$site}. Please choose that company to authorize it.", null, 400);
    }
    $out = ['issue' => $i, 'wo' => $wo, 'opr' => eppWoTrim($i['OPR']), 'confDate' => '', 'lines' => eppWiLines($id, $site)];
    if ($decision !== 'C') {
        return $out;
    }
    if (eppWoTrim($wo['ORDER_TYPE']) === 'S') {
        apiResponse(false, "Issues of contract work orders can't be authorized in SDL Hub yet. Please authorize this one in the old EPP.", null, 400);
    }
    if (!$out['lines']) {
        apiResponse(false, "This issue has no materials.", null, 400);
    }
    $date = eppAdiDate($extra['confDate'] ?? '');
    $error = eppWiDateError($date, 'confirm date');
    if ($error === '' && $date < (string)$i['DT']) {
        $error = "The confirm date can't be before the issue date.";
    }
    if ($error !== '') {
        apiResponse(false, $error, null, 400, ['confDate' => $error]);
    }
    $out['confDate'] = $date;
    return $out;
}

/** '' when the date is in the chosen year and not in the future, else the message. */
function eppWiDateError(string $date, string $what): string
{
    [, $fr, $to] = eppAdiYear();
    if ($date === '') {
        return "Please enter the {$what}.";
    }
    if (($fr !== '' && $date < $fr) || ($to !== '' && $date > $to)) {
        return "The {$what} must be in the chosen year.";
    }
    return $date > date('Y-m-d') ? "The {$what} can't be in the future." : '';
}

/**
 * The accounts of the issue ('W-ISS', by BCS_ACCT_INST of the order's item series): each material's inventory account is one of
 * P6..P20, the series' WIP account one of P1..P5 and gets their total. As the old page, a material series without inventory
 * account, or with one among P1..P5, isn't posted.
 */
function eppWiPost(string $id, string $confDate, string $site, string $item, array $lines, string $empCode, string $ref = 'W-ISS'): void
{
    $ser = multiRec(
        "SELECT S.ITEM_SER, E.ACCT_CODE_WP FROM BCS_SITE_ITEMS S JOIN BCS_ITEMSER E ON E.ITEM_SER = S.ITEM_SER
          WHERE S.ITEM_CODE = :p_item AND S.SITE_CODE = :p_site",
        [':p_item' => $item, ':p_site' => $site]
    )[0] ?? [];
    $itemSer = eppWoTrim($ser['ITEM_SER'] ?? '');
    $inst = [];
    foreach (multiRec(
        "SELECT ACCT_CODE, PARAM_ID FROM BCS_ACCT_INST WHERE TRAN_REF = :p_ref AND SITE_CODE = :p_site AND ITEM_SER = :p_ser",
        [':p_ref' => $ref, ':p_site' => $site, ':p_ser' => $itemSer]
    ) ?: [] as $r) {
        $inst[eppWoTrim($r['ACCT_CODE'])] = strtoupper(eppWoTrim($r['PARAM_ID']));
    }
    $wip = $inst[eppWoTrim($ser['ACCT_CODE_WP'] ?? '')] ?? '';

    $value = [];
    foreach ($lines as $l) {
        $value[$l['itemCode']] = ($value[$l['itemCode']] ?? 0.0) + (float)$l['quantity'] * (float)$l['rate'];
    }
    $sum = array_fill(1, 20, 0.0);
    $missing = [];
    foreach ($value as $code => $amount) {
        $code = (string)$code;
        $acct = eppWoTrim(multiRec(
            "SELECT E.ACCT_CODE_IN FROM BCS_SITE_ITEMS S JOIN BCS_ITEMSER E ON E.ITEM_SER = S.ITEM_SER WHERE S.ITEM_CODE = :p_item AND S.SITE_CODE = :p_site",
            [':p_item' => $code, ':p_site' => $site]
        )[0]['ACCT_CODE_IN'] ?? '');
        if ($acct === '') {
            error_log("eppWiPost: {$id}: {$code} has no inventory account, its value isn't posted");
            continue;
        }
        if (!isset($inst[$acct])) {
            $missing[$acct] = true;
            continue;
        }
        $n = (int)substr($inst[$acct], 1);
        if ($n >= 6 && $n <= 20) {
            $sum[$n] += round($amount, 3);
        }
    }
    if ($missing) {
        eppAdiFail("The account instruction ({$ref}) isn't defined for account " . implode(', ', array_keys($missing)) . " (item series {$itemSer}).");
    }
    if ($wip === '') {
        eppAdiFail("The account instruction ({$ref}) or the WIP account isn't defined for item series {$itemSer}.");
    }
    $w = (int)substr($wip, 1);
    if ($w >= 1 && $w <= 5) {
        $sum[$w] = array_sum(array_slice($sum, 5, null, true));
    }

    $year = eppAdiYear()[0];
    $prd = eppWoTrim(multiRec(
        "SELECT P.CODE FROM BCS_PERIOD P WHERE TO_DATE(:p_date, 'YYYY-MM-DD') BETWEEN P.FR_DATE AND P.TO_DATE AND P.ACCT_PRD = :p_yr AND ROWNUM = 1",
        [':p_date' => $confDate, ':p_yr' => $year]
    )[0]['CODE'] ?? '');
    if ($prd === '') {
        eppAdiFail("No accounting period of year {$year} covers the date.");
    }
    $curr = eppWoTrim(multiRec(
        "SELECT F.CURR_CODE FROM BCS_SITE S JOIN BCS_FINENT F ON F.FIN_ENTITY = S.FIN_ENTITY WHERE S.SITE_CODE = :p_site",
        [':p_site' => $site]
    )[0]['CURR_CODE'] ?? '');
    $binds = [
        ':p_ref' => $ref, ':p_id' => $id, ':p_date' => $confDate, ':p_site' => $site, ':p_ser' => $itemSer, ':p_yr' => $year, ':p_prd' => $prd, ':p_curr' => $curr,
        ':p_user' => mb_substr(mb_strtoupper($empCode), 0, 10),
    ];
    $args = [];
    foreach ($sum as $n => $v) {
        $args[] = eppItemNumSql(":p_v{$n}");
        $binds[":p_v{$n}"] = number_format($v, 3, '.', '');
    }
    $k = eppWoTrim(eppPurPlsql(
        "DECLARE l_res NUMBER;
         BEGIN
             bcs_gentran.gentran(:p_ref, :p_id, TO_DATE(:p_date, 'YYYY-MM-DD'), :p_site, :p_ser, :p_yr, :p_prd, NULL, NULL, :p_curr, NULL, NULL,
                                 :p_user, " . implode(', ', $args) . ", l_res);
             :o_res := TO_CHAR(l_res);
         END;",
        $binds,
        [':o_res']
    )[':o_res']);
    if ($k === '0' || $k === '-1' || $k === '') {
        eppAdiFail($k === '-1' ? "The accounts weren't posted: debit and credit don't tally ({$ref})." : "The accounts weren't posted ({$ref}).");
    }
}

/** The "mat_wo" task was decided (see the top of this file). $c: from eppWiCheckDecide. Runs in the caller's transaction. */
function eppWiDecided(string $id, string $decision, array $task, array $c, string $empCode): void
{
    $i = $c['issue'];
    $site = eppWoTrim($i['SITE_CODE']);
    $issueDate = (string)$i['DT'];
    $b = [':p_id' => $id];
    if ($decision !== 'C') {
        eppWiStock('dealloc', $id, $site, $issueDate, $c['lines']);
        eppTaskExec("UPDATE BCS_WORK_ORDER_ISSUE SET STATUS = 'N' WHERE TRAN_ID = :p_id", $b);
        return;
    }
    $wo = $c['wo'];
    $no = eppWoTrim($wo['WORK_ORDER']);
    $opr = $c['opr'];
    $item = eppWoTrim($wo['ITEM_CODE']);
    $conf = $c['confDate'];
    $adhoc = eppWoTrim($i['ADHOC']);
    $by = mb_substr(mb_strtoupper($empCode), 0, 10);
    $num = fn($bind) => eppItemNumSql($bind);

    // One authorization of the order at a time: the checks below add up all its issues.
    $lb = [':p_no' => $no];
    eppTaskExec("UPDATE BCS_WORK_ORDER SET WORK_ORDER = WORK_ORDER WHERE WORK_ORDER = :p_no", $lb);

    eppWiPost($id, $conf, $site, $item, $c['lines'], $empCode);
    $b = [':p_id' => $id, ':p_conf' => $conf, ':p_by' => $by];
    eppTaskExec(
        "UPDATE BCS_WORK_ORDER_ISSUE SET CONFIRMED = 'Y', STATUS = 'A', CONF_ON = TO_DATE(:p_conf, 'YYYY-MM-DD'), CONF_BY = :p_by WHERE TRAN_ID = :p_id",
        $b
    );
    eppWiStock('issue', $id, $site, $issueDate, $c['lines'], $conf);
    foreach ($c['lines'] as $l) {
        // The excise tax credit, kept with the order's item as parent (the old page sent the word 'Array'; the amount doesn't use it).
        $k = eppWoTrim(eppPurPlsql(
            "DECLARE l_res NUMBER; BEGIN calc_item_txamt(:p_id, :p_item, :p_lot, :p_site, {$num(':p_qty')}, :p_parent, l_res); :o_k := TO_CHAR(l_res); END;",
            [':p_id' => $id, ':p_item' => $l['itemCode'], ':p_lot' => $l['lot'], ':p_site' => $site, ':p_qty' => $l['quantity'], ':p_parent' => $item],
            [':o_k']
        )[':o_k']);
        if ($k === '-1') {
            eppAdiFail("Unable to calculate the tax of {$l['itemCode']} (lot {$l['lot']}).");
        }
    }

    // The value issued goes into the rate of the order's lot in WIP, without the BOM's rate item (EFF_COST 'N') and its alternates.
    $bom = eppWoTrim($wo['BOM_CODE']);
    $value = (float)eppPoNumText(multiRec(
        "SELECT " . eppWoNum("ROUND(SUM(A.CONF_QTY * A.RATE), 3)") . " AS V
           FROM BCS_WO_ISSUE_DETAILS A
          WHERE A.TRAN_ID = :p_id
            AND A.ITEM_CODE NOT IN (SELECT D.ITEM_CODE FROM BCS_BOMDET D WHERE D.BOM_CODE = :p_bom AND D.OPERATION = :p_opr AND D.EFF_COST = 'N'
                                    UNION
                                    SELECT T.ITEM_CODE_ALT FROM BCS_BOM_ALT T JOIN BCS_BOMDET D ON D.BOM_CODE = T.BOM_CODE AND D.ITEM_CODE = T.ITEM_CODE
                                     WHERE T.BOM_CODE = :p_bom AND D.OPERATION = :p_opr AND D.EFF_COST = 'N' AND T.ITEM_CODE_ALT IS NOT NULL)",
        [':p_id' => $id, ':p_bom' => $bom, ':p_opr' => $opr]
    )[0]['V'] ?? '');
    eppWiWipRate($wo, $value, 1);

    $ser = eppWoTrim(multiRec(
        "SELECT ITEM_SER FROM BCS_SITE_ITEMS WHERE ITEM_CODE = :p_item AND SITE_CODE = :p_site",
        [':p_item' => $item, ':p_site' => $site]
    )[0]['ITEM_SER'] ?? '');
    $name = fn($code) => eppWoTrim(multiRec("SELECT DESCR FROM BCS_ITEM WHERE ITEM_CODE = :p_i", [':p_i' => $code])[0]['DESCR'] ?? '');
    $descr = $name($item);

    // The operation (or the adhoc request) fully issued: its issue task is done.
    if (eppWiComplete($no, $opr, $adhoc)) {
        $tid = eppWoTrim($i['TASK_ID']);
        $tb = [':p_by' => $by, ':p_id' => $tid];
        if ($tid !== '' && eppTaskExec("UPDATE BCS_USER_TASKS SET STATUS = 'C', AUTH_BY = :p_by, AUTH_ON = SYSDATE WHERE ID = TO_NUMBER(:p_id) AND STATUS = 'O'", $tb)) {
            $typeId = eppWoTrim(multiRec("SELECT TO_CHAR(TASK_ID) AS T FROM BCS_USER_TASKS WHERE ID = TO_NUMBER(:p_id)", [':p_id' => $tid])[0]['T'] ?? '');
            eppTaskLog($tid, $typeId, $no, $site, 'C', null, $empCode);
        }
        if ($adhoc === '') {
            eppWiInterimTests($no, $bom, $opr, $conf, $ser, "{$descr} - {$no}", $empCode);
        }
    }
    if ($adhoc === '' && eppWiComplete($no)) {
        eppWiReceiptTasks($no, $item, $descr, $bom, $conf, $ser, $site, $empCode, $name);
    }
    if (multiRec("SELECT 1 AS OK FROM BCS_BOM_PROCESS_MAP WHERE BOM_CODE = :p_bom AND ROWNUM = 1", [':p_bom' => $bom])) {
        eppWiRaise('mat_wo_indent', $id, "{$descr} - {$no}, Operation : {$opr}", $ser, (string)$task['id'], $empCode);
    }
}

/** Adds the value issued to ($sign 1), or takes the value returned from (-1), the rate of the order's lot in WIP. */
function eppWiWipRate(array $wo, float $value, int $sign): void
{
    $woQty = (float)eppPoNumText($wo['QTY']);
    if ($value <= 0 || $woQty <= 0) {
        return;
    }
    $num = fn($bind) => eppItemNumSql($bind);
    $item = eppWoTrim($wo['ITEM_CODE']);
    $loc = eppWoTrim(multiRec(
        "SELECT LOC_CODE_APRB FROM BCS_SITE_ITEMS WHERE ITEM_CODE = :p_item AND SITE_CODE = :p_site",
        [':p_item' => $item, ':p_site' => eppWoTrim($wo['SITE_CODE'])]
    )[0]['LOC_CODE_APRB'] ?? '');
    $op = $sign < 0 ? '-' : '+';
    $b = [':p_rate' => number_format($value / $woQty, 3, '.', ''), ':p_item' => $item, ':p_no' => eppWoTrim($wo['WORK_ORDER']), ':p_loc' => $loc];
    eppTaskExec("UPDATE BCS_STOCK_BALANCE SET RATE = NVL(RATE, 0) {$op} {$num(':p_rate')} WHERE ITEM_CODE = :p_item AND LOT_NO = :p_no AND LOC_CODE = :p_loc", $b);
    $b[':p_amt'] = number_format($value, 3, '.', '');
    eppTaskExec(
        "UPDATE BCS_STOCK_MOVEMENT SET RATE = NVL(RATE, 0) {$op} {$num(':p_rate')}, AMOUNT = NVL(AMOUNT, 0) {$op} {$num(':p_amt')}
          WHERE ITEM_CODE = :p_item AND LOT_NO = :p_no AND LOC_CODE = :p_loc",
        $b
    );
}

/** Adds a BCS_WORK_ORDER_ISSUE row, status New: $h { date, wo (row), opr, remarks, type, taskId }. Returns its number; stops without one. */
function eppWiInsert(array $h, string $site, string $empCode): string
{
    [$year] = eppAdiYear();
    $id = eppWoTrim(multiRec("SELECT utility_proc.get_tranId(:p_site, :p_yr, 'WI') AS NO FROM DUAL", [':p_site' => $site, ':p_yr' => $year])[0]['NO'] ?? '');
    if ($id === '') {
        error_log("eppWiInsert: utility_proc.get_tranId('{$site}', '{$year}', 'WI') returned no number");
        eppAdiFail("Unable to generate the number for {$site} (transaction series WI). Please check its number series set-up.");
    }
    $b = [
        ':p_id' => $id, ':p_dt' => $h['date'], ':p_wo' => eppWoTrim($h['wo']['WORK_ORDER']), ':p_opr' => $h['opr'], ':p_item' => eppWoTrim($h['wo']['ITEM_CODE']),
        ':p_site' => $site, ':p_rem' => $h['remarks'], ':p_type' => $h['type'], ':p_task' => $h['taskId'], ':p_by' => mb_substr(mb_strtoupper($empCode), 0, 10),
        ':p_dept' => eppWoTrim(multiRec("SELECT DEPT_CODE FROM BCS_EMPLOYEE WHERE EMP_CODE = :p_emp", [':p_emp' => $empCode])[0]['DEPT_CODE'] ?? '') ?: null,
    ];
    eppTaskExec(
        "INSERT INTO BCS_WORK_ORDER_ISSUE (TRAN_ID, TRAN_DATE, WORK_ORDER, OPERATION, ITEM_CODE, SITE_CODE, REMARKS, TRAN_TYPE, STATUS, DEPT_CODE,
                                           CONFIRMED, TASK_ID, CHG_ON, CHG_BY)
         VALUES (:p_id, TO_DATE(:p_dt, 'YYYY-MM-DD'), :p_wo, :p_opr, :p_item, :p_site, :p_rem, :p_type, 'N', :p_dept, 'N', TO_NUMBER(:p_task), SYSDATE, :p_by)",
        $b
    );
    return $id;
}

/** Replaces the lines: [{ itemCode, loc, lot, bin, quantity, rate }]. A return's QUANTITY is negative, its CONF_QTY isn't. */
function eppWiSaveLines(string $id, string $site, array $lines, bool $return = false): void
{
    $b = [':p_id' => $id];
    eppTaskExec("DELETE FROM BCS_WO_ISSUE_DETAILS WHERE TRAN_ID = :p_id", $b);
    $num = fn($bind) => eppItemNumSql($bind);
    $sign = $return ? '-1 * ' : '';
    $acct = fn($col) => "(SELECT MAX(E.{$col}) FROM BCS_SITE_ITEMS S JOIN BCS_ITEMSER E ON E.ITEM_SER = S.ITEM_SER WHERE S.ITEM_CODE = :p_item AND S.SITE_CODE = :p_site)";
    foreach ($lines as $l) {
        $b = [
            ':p_id' => $id, ':p_item' => $l['itemCode'], ':p_loc' => $l['loc'] === '' ? null : $l['loc'], ':p_lot' => $l['lot'], ':p_bin' => $l['bin'],
            ':p_qty' => $l['quantity'], ':p_rate' => $l['rate'], ':p_site' => $site,
        ];
        eppTaskExec(
            "INSERT INTO BCS_WO_ISSUE_DETAILS (TRAN_ID, ITEM_CODE, LOC_CODE, LOT_NO, BIN_NO, QUANTITY, CONF_QTY, RATE, ACCT_CODE_WP, CCTR_CODE_WP)
             VALUES (:p_id, :p_item, :p_loc, :p_lot, :p_bin, {$sign}{$num(':p_qty')}, {$num(':p_qty')}, {$num(':p_rate')}, {$acct('ACCT_CODE_WP')}, {$acct('CCTR_CODE_WP')})",
            $b
        );
    }
}

/** Raises one task with its item series; stops when its type isn't set up. */
function eppWiRaise(string $group, string $code, string $desc, string $ser, ?string $ref, string $empCode): string
{
    $id = eppTaskRaise($group, $code, $desc, $empCode);
    if ($id === null) {
        eppAdiFail("The \"{$group}\" task isn't set up (BCS_TASK_MASTER).");
    }
    eppWoTaskMore($id, $ser, $ref);
    return $id;
}

/** Whether authorized issues cover the operation ('' = the whole order), or the adhoc request. */
function eppWiComplete(string $no, string $opr = '', string $adhoc = ''): bool
{
    $b = [':p_no' => $no] + ($opr !== '' ? [':p_opr' => $opr] : []) + ($adhoc !== '' ? [':p_adhoc' => $adhoc] : []);
    $o = fn($a) => $opr !== '' ? " AND {$a}.OPERATION = :p_opr" : " AND {$a}.OPERATION > 0";
    $r = multiRec(
        "SELECT " . eppWoNum("(SELECT NVL(SUM(W.QUANTITY), 0) FROM " . ($adhoc !== '' ? 'BCS_WO_ADHOC_REQ_DETAILS' : 'BCS_WORK_ORDER_DETAILS') . " W
                                WHERE W.WORK_ORDER = :p_no{$o('W')}" . ($adhoc !== '' ? " AND W.ADHOC_REQ_ID = :p_adhoc" : '') . ")") . " AS NEED,
                " . eppWoNum("(SELECT NVL(SUM(D.CONF_QTY), 0) FROM BCS_WO_ISSUE_DETAILS D JOIN BCS_WORK_ORDER_ISSUE I ON I.TRAN_ID = D.TRAN_ID
                                WHERE I.WORK_ORDER = :p_no{$o('I')} AND I.CONFIRMED = 'Y'"
                                    . ($adhoc !== '' ? " AND I.ADHOC_REQ_ID = :p_adhoc" : " AND I.TRAN_TYPE = 'I' AND I.ADHOC_REQ_ID IS NULL") . ")") . " AS DONE
           FROM DUAL",
        $b
    )[0] ?? null;
    if (!$r) {
        throw new RuntimeException("the quantities issued of {$no} couldn't be read");
    }
    return round((float)eppPoNumText($r['DONE']) - (float)eppPoNumText($r['NEED']), 3) >= 0;
}

/** The BOM's interim tests of the operation (BCS_INTRM_TEST) become the order's, each with its "intrm_test_release" task. */
function eppWiInterimTests(string $no, string $bom, string $opr, string $conf, string $ser, string $desc, string $empCode): void
{
    foreach (multiRec(
        "SELECT DISTINCT TO_CHAR(B.INTRM_ID) AS ID, (SELECT MAX(S.STG_DESC) FROM BCS_INTRM_TEST T JOIN BCS_INTRM_STAGES S ON S.STG_CODE = T.STAGE WHERE T.ID = B.INTRM_ID) AS STG
           FROM BCS_BOM_INTRM_TEST B WHERE B.BOM_CODE = :p_bom AND B.OPERATION = :p_opr",
        [':p_bom' => $bom, ':p_opr' => $opr]
    ) ?: [] as $t) {
        $res = eppPurPlsql(
            "DECLARE
                 r BCS_INTRM_TEST%ROWTYPE;
                 l_id BCS_WO_INTRM_TEST.ID%TYPE;
                 l_on DATE;
             BEGIN
                 SELECT * INTO r FROM BCS_INTRM_TEST WHERE ID = TO_NUMBER(:p_tid);
                 l_on := TO_DATE(:p_date, 'YYYY-MM-DD') + NVL(r.NO_OF_DAYS, 0);
                 INSERT INTO BCS_WO_INTRM_TEST (REQUEST_LABEL, REQUEST_DATE, WORK_ORDER, DMSTC_EXPRT, STAGE, CNTNR_QTY, SMPL_QTY, SMPL_DATE,
                                                REMARKS, STATUS, UNIT, CHG_ON, CHG_BY)
                 VALUES (r.REQUEST_LABEL, l_on, :p_no, r.DMSTC_EXPRT, r.STAGE, r.CNTNR_QTY, r.SMPL_QTY, l_on, r.REMARKS, 'N', r.UNIT, SYSDATE, :p_by)
                 RETURNING ID INTO l_id;
                 INSERT INTO BCS_WO_INTRM_TEST_DET (INTRM_ID, TEST_DATE, SPEC_CODE, EXPECTED_RESULT, CHG_ON, CHG_BY)
                 SELECT l_id, l_on, D.SPEC_CODE, D.EXPECTED_RESULT, SYSDATE, :p_by FROM BCS_INTRM_TEST_DET D WHERE D.INTRM_ID = r.ID;
                 :o_id := TO_CHAR(l_id);
             END;",
            [':p_tid' => (string)$t['ID'], ':p_date' => $conf, ':p_no' => $no, ':p_by' => mb_substr(mb_strtoupper($empCode), 0, 10)],
            [':o_id']
        );
        eppWiRaise('intrm_test_release', (string)$res[':o_id'], "{$desc}, Stage : " . eppWoTrim($t['STG']), $ser, null, $empCode);
    }
}

/** The receipt tasks ("rec_wo"), once per order: for its item and each by product of the BOM (UDF_2 the item). */
function eppWiReceiptTasks(string $no, string $item, string $descr, string $bom, string $conf, string $ser, string $site, string $empCode, callable $name): void
{
    $master = eppTaskMaster('rec_wo');
    if (!$master) {
        eppAdiFail("The \"rec_wo\" task isn't set up (BCS_TASK_MASTER).");
    }
    if (multiRec(
        "SELECT 1 AS OK FROM BCS_USER_TASKS WHERE TASK_ID = :p_tid AND TRAN_CODE = :p_no AND SITE_CODE = :p_site AND ROWNUM = 1",
        [':p_tid' => (string)$master['ID'], ':p_no' => $no, ':p_site' => $site]
    )) {
        return;
    }
    eppWoTaskAdd($master, $no, "{$item} - {$descr}", $conf, $ser, $site, $empCode, ['udf2' => $item]);
    foreach (multiRec(
        "SELECT B.ITEM_CODE, (SELECT MAX(S.ITEM_SER) FROM BCS_SITE_ITEMS S WHERE S.ITEM_CODE = B.ITEM_CODE AND S.SITE_CODE = :p_site) AS SER
           FROM BCS_BOM_BY B WHERE B.BOM_CODE = :p_bom ORDER BY B.ITEM_CODE",
        [':p_bom' => $bom, ':p_site' => $site]
    ) ?: [] as $r) {
        $code = eppWoTrim($r['ITEM_CODE']);
        eppWoTaskAdd($master, $no, "By Product : {$code} - " . $name($code), $conf, eppWoTrim($r['SER']), $site, $empCode, ['udf2' => $code]);
    }
}
