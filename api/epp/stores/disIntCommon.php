<?php
/*
 * EPP > Stores > Transaction > Dis-Integration (menu edit_dis_integration.php; task "dis_int_rcp", "Dis-Integration Receipt"):
 * lots of one raw material are broken down (ground) and received back as one new lot of the same item.
 *
 *   BCS_DISINTEGRITY          the dis-integration: TRAN_ID (utility_proc.get_tranId(site, year, 'DM')), TRAN_DATE, SITE_CODE, the
 *                             receipt RCP_DATE / RCP_LOT_NO / RCP_QTY / RCP_RATE, CONFIRMED N new / T sent for authorization /
 *                             Y authorized (STATUS is kept the same), CONF_DATE, CHG_ON / CHG_BY (who made it).
 *   BCS_DISINTEGRITY_DETAILS  the lots used: ITEM_SER, ITEM_CODE, QUANTITY, UNIT, RATE (the lot's), LOT_NO, LOC_CODE (the site
 *                             item's approved location).
 *
 * THE OLD PAGE'S CODE IS NOT AVAILABLE. This is worked out from its tables, task and only two records (2020, never
 * authorized). Assumed, to be confirmed by the stores team:
 * - the new lot is of the same item as the lots used, and goes to the approved location, not to QC;
 * - its rate is the value of the lots used / the quantity received, so the weight lost goes into the rate;
 * - no accounts are posted (the value stays in the item);
 * - the quantity received can't be above the quantity used.
 *
 * Flow: save the date, the item and its lots with quantities; the receipt can be entered then or later, but is needed
 * to send. Sending allocates the lots ('DISISS') and raises the task. Authorizing issues them (upd_stock_bal) and
 * receives the new lot (upd_stock_bal_recp, 'DISRCP'); rejecting releases them and sets it back to New.
 *
 * The tables have no bin or manufacturing / expiry dates: the lots are taken from the bins that have them, and the new
 * lot goes into the bin most of them came from, with the earliest of their dates.
 */

require_once __DIR__ . "/lotBins.php"; // eppLotStock; with adjIssueCommon: eppAdi* (site, year, dates, series, items, lots, fail)

const EPP_DIN_PROC = 'edit_dis_integration.php';
const EPP_DIN_SCREEN = 'Dis-Integration';
const EPP_DIN_TASK = 'dis_int_rcp';
const EPP_DIN_SERIES = 'DM';
const EPP_DIN_REF_ISS = 'DISISS';
const EPP_DIN_REF_RCP = 'DISRCP';
const EPP_DIN_LOT_MAX = 10; // RCP_LOT_NO

/** 'edit' for users with the screen, 'view' for authorizers of the task; stops otherwise. */
function eppDinAccess(string $empCode, bool $needEdit = false): string
{
    return eppItemAccess($empCode, EPP_DIN_PROC, EPP_DIN_SCREEN, EPP_DIN_TASK, $needEdit);
}

/** The site's dis-integrations of the chosen year for the picker, latest first: [{value, label}]. */
function eppDinList(string $site): array
{
    [, $fr, $to] = eppAdiYear();
    if ($fr === '' || $to === '') {
        return [];
    }
    return array_map(fn($r) => [
        'value' => trim((string)$r['TRAN_ID']),
        'label' => trim((string)$r['TRAN_ID']) . ' - ' . $r['DT'] . ' - ' . trim((string)$r['DESCR']),
    ], multiRec(
        "SELECT A.TRAN_ID, TO_CHAR(A.TRAN_DATE, 'DD-Mon-YYYY') AS DT,
                (SELECT MAX(I.DESCR) FROM BCS_DISINTEGRITY_DETAILS D JOIN BCS_ITEM I ON I.ITEM_CODE = D.ITEM_CODE WHERE D.TRAN_ID = A.TRAN_ID) AS DESCR
           FROM BCS_DISINTEGRITY A
          WHERE A.SITE_CODE = :p_site
            AND A.TRAN_DATE BETWEEN TO_DATE(:p_fr, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD')
          ORDER BY A.ID DESC",
        [':p_site' => $site, ':p_fr' => $fr, ':p_to' => $to]
    ) ?: []);
}

/** The site's dis-integrations of a month (the list), latest first. */
function eppDinMonth(string $site, string $month): array
{
    $n = fn($c) => eppLotNumSql($c);
    return array_map(fn($r) => [
        'tranId'     => trim((string)$r['TRAN_ID']),
        'date'       => (string)$r['DT'],
        'item'       => trim((string)$r['ITEM_CODE']) . ' - ' . trim((string)$r['DESCR']),
        'lots'       => (int)$r['LOTS'],
        'quantity'   => eppPoNumText($r['QTY']),
        'rcpDate'    => (string)$r['RCP_DT'],
        'rcpLot'     => trim((string)$r['RCP_LOT_NO']),
        'rcpQty'     => eppPoNumText($r['RCP_QTY']),
        'rcpRate'    => eppPoNumText($r['RCP_RATE']),
        'madeBy'     => trim((string)($r['BY_NAME'] ?? '')),
        'status'     => trim((string)$r['ST']),
        'statusText' => EPP_ADI_STATUS[trim((string)$r['ST'])] ?? trim((string)$r['ST']),
    ], multiRec(
        "SELECT A.TRAN_ID, TO_CHAR(A.TRAN_DATE, 'YYYY-MM-DD') AS DT, TO_CHAR(A.RCP_DATE, 'YYYY-MM-DD') AS RCP_DT, A.RCP_LOT_NO,
                {$n('A.RCP_QTY')} AS RCP_QTY, {$n('A.RCP_RATE')} AS RCP_RATE, NVL(TRIM(A.CONFIRMED), 'N') AS ST,
                NVL(GET_EMP_NAME(A.CHG_BY), A.CHG_BY) AS BY_NAME, D.ITEM_CODE, D.LOTS, {$n('D.QTY')} AS QTY,
                (SELECT MAX(I.DESCR) FROM BCS_ITEM I WHERE I.ITEM_CODE = D.ITEM_CODE) AS DESCR
           FROM BCS_DISINTEGRITY A
           LEFT JOIN (SELECT TRAN_ID, MAX(ITEM_CODE) AS ITEM_CODE, COUNT(*) AS LOTS, SUM(QUANTITY) AS QTY
                        FROM BCS_DISINTEGRITY_DETAILS GROUP BY TRAN_ID) D ON D.TRAN_ID = A.TRAN_ID
          WHERE A.SITE_CODE = :p_site AND TRUNC(A.TRAN_DATE, 'MM') = TO_DATE(:p_mon, 'YYYY-MM')
          ORDER BY A.TRAN_DATE DESC, A.ID DESC",
        [':p_site' => $site, ':p_mon' => $month]
    ) ?: []);
}

/** The header row, or null. */
function eppDinRow(string $id): ?array
{
    if ($id === '') {
        return null;
    }
    $rows = multiRec(
        "SELECT A.TRAN_ID, A.SITE_CODE, NVL(TRIM(A.CONFIRMED), 'N') AS STATUS, TO_CHAR(A.TRAN_DATE, 'YYYY-MM-DD') AS DT_ISO,
                TO_CHAR(A.RCP_DATE, 'YYYY-MM-DD') AS RCP_ISO, A.RCP_LOT_NO, " . eppLotNumSql('A.RCP_QTY') . " AS RCP_QTY,
                " . eppLotNumSql('A.RCP_RATE') . " AS RCP_RATE, NVL(GET_EMP_NAME(A.CHG_BY), A.CHG_BY) AS BY_NAME
           FROM BCS_DISINTEGRITY A
          WHERE A.TRAN_ID = :p_id",
        [':p_id' => $id]
    );
    return $rows[0] ?? null;
}

/** The dis-integration if the company's and still New; stops otherwise. */
function eppDinEditable(string $id, string $site): array
{
    $a = eppDinRow($id);
    if (!$a || trim((string)$a['SITE_CODE']) !== $site) {
        apiResponse(false, "This dis-integration wasn't found for the chosen company.", null, 404);
    }
    if ($a['STATUS'] !== 'N') {
        $what = EPP_ADI_STATUS[$a['STATUS']] ?? $a['STATUS'];
        apiResponse(false, "This dis-integration is {$what} and can't be changed.", null, 409);
    }
    return $a;
}

/** The lots used (raw). */
function eppDinRawLines(string $id): array
{
    return multiRec(
        "SELECT D.ITEM_SER, D.ITEM_CODE, D.UNIT, D.LOT_NO, D.LOC_CODE, " . eppLotNumSql('D.QUANTITY') . " AS QTY,
                " . eppLotNumSql('NVL(D.RATE, 0)') . " AS RATE,
                (SELECT MAX(I.DESCR) FROM BCS_ITEM I WHERE I.ITEM_CODE = D.ITEM_CODE) AS DESCR,
                (SELECT MAX(S.DESCR) FROM BCS_ITEMSER S WHERE S.ITEM_SER = D.ITEM_SER) AS SER_DESCR
           FROM BCS_DISINTEGRITY_DETAILS D
          WHERE D.TRAN_ID = :p_id
          ORDER BY D.ID",
        [':p_id' => $id]
    ) ?: [];
}

/**
 * The site's active items of a series with free approved stock on the date, with that quantity: [{value, label}].
 * Only items that ever had stock there are asked for (the stock function runs once per item).
 */
function eppDinItems(string $site, string $ser, string $dateIso): array
{
    $d = "TO_DATE(:p_date, 'YYYY-MM-DD')";
    return array_map(fn($r) => [
        'value' => trim((string)$r['ITEM_CODE']),
        'label' => trim((string)$r['ITEM_CODE']) . ' - ' . trim((string)$r['DESCR'])
            . ' (' . number_format((float)eppPoNumText($r['QTY']), 3, '.', '') . ' ' . trim((string)$r['UNIT']) . ')',
    ], multiRec(
        "SELECT ITEM_CODE, DESCR, UNIT, " . eppLotNumSql('QTY') . " AS QTY
           FROM (SELECT S.ITEM_CODE, I.DESCR, S.UNIT, ROWNUM AS RN,
                        store_bin_proc.get_item_stock({$d}, S.ITEM_CODE, S.SITE_CODE, S.LOC_CODE_APRV) AS QTY
                   FROM BCS_SITE_ITEMS S JOIN BCS_ITEM I ON I.ITEM_CODE = S.ITEM_CODE
                  WHERE S.SITE_CODE = :p_site AND S.ITEM_SER = :p_ser AND S.STATUS = 'A' AND I.STATUS = 'A'
                    AND EXISTS (SELECT 1 FROM BCS_STOCK_BALANCE B
                                 WHERE B.SITE_CODE = S.SITE_CODE AND B.ITEM_CODE = S.ITEM_CODE AND B.LOC_CODE = S.LOC_CODE_APRV
                                   AND B.BALANCE > 0 AND B.ASON_DATE < {$d} + 1))
          WHERE QTY > 0
          ORDER BY DESCR, ITEM_CODE",
        [':p_date' => $dateIso, ':p_site' => $site, ':p_ser' => $ser]
    ) ?: []);
}

/**
 * The item's lots with free stock at the location on the date, its bins together: lot => { key, lot, bins, balance, rate
 * (the bins' average), mfgDate, expDate (the earliest) }.
 */
function eppDinLots(string $site, string $item, string $loc, string $dateIso): array
{
    $by = [];
    foreach (eppAdiItemLots($dateIso, $item, $site, $loc) as $r) {
        $by[(string)$r['lot']][] = $r;
    }
    $first = fn(array $v) => ($v = array_filter($v)) ? min($v) : '';
    $out = [];
    foreach ($by as $lot => $rows) {
        $bal = array_sum(array_map(fn($r) => (float)$r['balance'], $rows));
        $val = array_sum(array_map(fn($r) => (float)$r['balance'] * (float)$r['rate'], $rows));
        $out[$lot] = [
            'key'     => (string)$lot,
            'lot'     => (string)$lot,
            'bins'    => implode(', ', array_column($rows, 'bin')),
            'balance' => number_format($bal, 3, '.', ''),
            'rate'    => number_format($val / $bal, 4, '.', ''),
            'mfgDate' => $first(array_column($rows, 'mfgDate')),
            'expDate' => $first(array_column($rows, 'expDate')),
        ];
    }
    return $out;
}

/** The new lot's rate: the value of the lots used over the quantity received, 4 decimals ('' when not known yet). */
function eppDinRate(array $lines, string $rcpQty): string
{
    if ((float)$rcpQty <= 0) {
        return '';
    }
    $value = array_sum(array_map(fn($l) => (float)$l['quantity'] * (float)$l['rate'], $lines));
    return number_format($value / (float)$rcpQty, 4, '.', '');
}

/** Whether the site already has stock rows of the item's lot (any location): a new lot can't be mixed into one. */
function eppDinLotExists(string $site, string $item, string $lot): bool
{
    return !empty(multiRec(
        "SELECT 1 AS OK FROM BCS_STOCK_BALANCE WHERE SITE_CODE = :p_site AND ITEM_CODE = :p_item AND UPPER(TRIM(LOT_NO)) = :p_lot AND ROWNUM = 1",
        [':p_site' => $site, ':p_item' => $item, ':p_lot' => $lot]
    ));
}

/** Another dis-integration of the item that isn't authorized and has this new lot number, or ''. */
function eppDinLotTaken(string $site, string $item, string $lot, string $id): string
{
    $r = multiRec(
        "SELECT MAX(A.TRAN_ID) AS NO FROM BCS_DISINTEGRITY A
          WHERE A.SITE_CODE = :p_site AND A.RCP_LOT_NO = :p_lot AND NVL(TRIM(A.CONFIRMED), 'N') IN ('N', 'T') AND A.TRAN_ID <> NVL(:p_id, '#')
            AND EXISTS (SELECT 1 FROM BCS_DISINTEGRITY_DETAILS D WHERE D.TRAN_ID = A.TRAN_ID AND D.ITEM_CODE = :p_item)",
        [':p_site' => $site, ':p_lot' => $lot, ':p_id' => $id === '' ? null : $id, ':p_item' => $item]
    );
    return trim((string)($r[0]['NO'] ?? ''));
}

/** { rec, lines } for the screen, or null. While New the lines are all the item's lots; once sent, only those used. */
function eppDinLoad(string $id): ?array
{
    $a = eppDinRow($id);
    if (!$a) {
        return null;
    }
    $site = trim((string)$a['SITE_CODE']);
    $raw = eppDinRawLines($id);
    $f = $raw[0] ?? [];
    $ser = trim((string)($f['ITEM_SER'] ?? ''));
    $item = trim((string)($f['ITEM_CODE'] ?? ''));
    $lines = [];
    foreach ($raw as $l) {
        $lot = trim((string)$l['LOT_NO']);
        $lines[$lot] = [
            'key' => $lot, 'lot' => $lot, 'bins' => '', 'balance' => '0', 'rate' => eppPoNumText($l['RATE']), 'mfgDate' => '', 'expDate' => '',
            'quantity' => eppPoNumText($l['QTY']),
        ];
    }
    if ($a['STATUS'] === 'N' && $item !== '') {
        // Its own lots first (also one with no stock any more), then the item's others.
        foreach (eppDinLots($site, $item, trim((string)($f['LOC_CODE'] ?? '')), (string)$a['DT_ISO']) as $lot => $s) {
            $lines[$lot] = $s + ['quantity' => $lines[$lot]['quantity'] ?? ''];
        }
    }
    return [
        'rec' => [
            'tranId'      => trim((string)$a['TRAN_ID']),
            'site'        => $site,
            'tranDate'    => (string)$a['DT_ISO'],
            'itemSer'     => $ser,
            'itemSerName' => $ser . ' - ' . trim((string)($f['SER_DESCR'] ?? '')),
            'itemCode'    => $item,
            'itemName'    => $item . ' - ' . trim((string)($f['DESCR'] ?? '')),
            'unit'        => trim((string)($f['UNIT'] ?? '')),
            'rcpDate'     => (string)$a['RCP_ISO'],
            'rcpLot'      => trim((string)$a['RCP_LOT_NO']),
            'rcpQty'      => eppPoNumText($a['RCP_QTY']),
            'rcpRate'     => eppPoNumText($a['RCP_RATE']),
            'madeBy'      => trim((string)($a['BY_NAME'] ?? '')),
            'status'      => $a['STATUS'],
            'statusText'  => EPP_ADI_STATUS[$a['STATUS']] ?? $a['STATUS'],
        ],
        'lines' => array_values($lines),
    ];
}

/** The stock of the lots used: 'alloc' / 'dealloc' / 'issue' (lotBins.php). Returns the bins used: bin => quantity. */
function eppDinStock(string $kind, string $id, string $site, string $dateIso): array
{
    $bins = [];
    foreach (eppDinRawLines($id) as $l) {
        $share = eppLotStock($kind, EPP_DIN_REF_ISS, $id, $site, trim((string)$l['ITEM_CODE']), trim((string)$l['LOT_NO']),
            trim((string)$l['LOC_CODE']), (float)eppPoNumText($l['QTY']), $dateIso);
        foreach ($share as $bin => $q) {
            $bins[$bin] = ($bins[$bin] ?? 0) + $q;
        }
    }
    return $bins;
}

/** Stops unless the "dis_int_rcp" task may be decided now: pending, from the dis-integration's company. */
function eppDinCheckDecide(string $id): void
{
    $a = eppDinRow($id);
    if (!$a) {
        apiResponse(false, "This dis-integration no longer exists.", null, 404);
    }
    if ($a['STATUS'] !== 'T') {
        $what = EPP_ADI_STATUS[$a['STATUS']] ?? $a['STATUS'];
        apiResponse(false, "This dis-integration is {$what}, not pending authorization.", null, 409);
    }
    $site = trim((string)$a['SITE_CODE']);
    if ($site !== eppTaskSite()) {
        apiResponse(false, "This dis-integration belongs to {$site}. Please choose that company to authorize it.", null, 400);
    }
}

/**
 * The "dis_int_rcp" task was decided. Authorize ('C'): the lots are issued and the new lot received. Reject ('X'): the
 * lots are released, back to New. Runs inside the caller's transaction.
 */
function eppDinDecided(string $id, string $decision, string $empCode): void
{
    $a = eppDinRow($id);
    $site = trim((string)$a['SITE_CODE']);
    $date = (string)$a['DT_ISO'];
    $b = [':p_id' => $id];
    $set = $decision === 'C' ? "CONFIRMED = 'Y', STATUS = 'Y', CONF_DATE = SYSDATE" : "CONFIRMED = 'N', STATUS = 'N'";
    // Only one of two authorizers gets past this.
    if (eppTaskExec("UPDATE BCS_DISINTEGRITY SET {$set} WHERE TRAN_ID = :p_id AND CONFIRMED = 'T'", $b) !== 1) {
        eppAdiFail("This dis-integration isn't pending authorization any more.");
    }
    if ($decision !== 'C') {
        eppDinStock('dealloc', $id, $site, $date);
        return;
    }
    $lines = eppDinRawLines($id);
    $lot = trim((string)$a['RCP_LOT_NO']);
    $qty = eppPoNumText($a['RCP_QTY']);
    if (!$lines || $lot === '' || (float)$qty <= 0 || (string)$a['RCP_ISO'] === '') {
        eppAdiFail("This dis-integration has no lots or no receipt.");
    }
    $item = trim((string)$lines[0]['ITEM_CODE']);
    $loc = trim((string)$lines[0]['LOC_CODE']);
    if (eppDinLotExists($site, $item, $lot)) {
        eppAdiFail("Lot {$lot} of {$item} exists already. Please reject it and give another lot number.");
    }

    // The earliest dates of the lots used, for the new lot.
    $mfg = [];
    $exp = [];
    foreach ($lines as $l) {
        $r = multiRec(
            "SELECT TO_CHAR(MIN(MFG_DATE), 'YYYY-MM-DD') AS MFG, TO_CHAR(MIN(EXP_DATE), 'YYYY-MM-DD') AS EXP FROM BCS_STOCK_BALANCE
              WHERE SITE_CODE = :p_site AND ITEM_CODE = :p_item AND LOT_NO = :p_lot AND LOC_CODE = :p_loc",
            [':p_site' => $site, ':p_item' => $item, ':p_lot' => trim((string)$l['LOT_NO']), ':p_loc' => $loc]
        )[0] ?? [];
        $mfg[] = (string)($r['MFG'] ?? '');
        $exp[] = (string)($r['EXP'] ?? '');
    }
    $mfg = array_filter($mfg);
    $exp = array_filter($exp);

    $bins = eppDinStock('issue', $id, $site, $date);
    arsort($bins);
    $res = eppPurPlsql(
        "BEGIN :o_k := TO_CHAR(store_bin_proc.upd_stock_bal_recp(TO_DATE(:p_date, 'YYYY-MM-DD'), :p_item, :p_site, :p_lot, :p_bin,
             " . eppItemNumSql(':p_qty') . ", :p_loc, :p_ref, :p_id, " . eppItemNumSql(':p_rate') . ",
             TO_DATE(:p_mfg, 'YYYY-MM-DD'), TO_DATE(:p_exp, 'YYYY-MM-DD'))); END;",
        [
            ':p_date' => (string)$a['RCP_ISO'], ':p_item' => $item, ':p_site' => $site, ':p_lot' => $lot, ':p_bin' => (string)array_key_first($bins),
            ':p_qty' => $qty, ':p_loc' => $loc, ':p_ref' => EPP_DIN_REF_RCP, ':p_id' => $id, ':p_rate' => eppPoNumText($a['RCP_RATE']) ?: '0',
            ':p_mfg' => $mfg ? min($mfg) : null, ':p_exp' => $exp ? min($exp) : null,
        ],
        [':o_k']
    );
    if (in_array(trim((string)$res[':o_k']), ['-1', '-8', '-9'], true)) {
        eppAdiFail("Unable to receive the new lot {$lot} of {$item}.");
    }
}
