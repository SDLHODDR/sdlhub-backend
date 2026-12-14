<?php
/*
 * EPP > Stores > Transaction > Adjustment Issue (old adj_issue.php / adj_issue_receipt_sv.php / adj_issue_receipt_details.php):
 * takes stock out of the site's approved location, lot by lot and bin by bin.
 *
 *   BCS_ADJ_ISSUE_RECEIPT      the adjustment: TRAN_ID (utility_proc.get_tranId(site, year, 'AI')), TRAN_DATE, TRAN_TYPE 'I',
 *                              SITE_CODE, ITEM_SER, REMARKS, CONFIRMED N new / T sent for authorization / Y authorized,
 *                              CONF_DATE, CHG_ON / CHG_BY (who made it).
 *   BCS_ADJ_ISSU_RECP_DETAILS  its lines, one per item + lot + bin: UNIT, QUANTITY, RATE / MFG_DATE / EXP_DATE (the lot's,
 *                              from BCS_STOCK_BALANCE), LOC_CODE (the site item's approved location), AMOUNT.
 *
 * Flow, as the old page: save the header (date, item series, remark); pick an item and tick its lots / bins with
 * stock on the date, with the quantity to issue; Send For Authorization allocates the stock
 * (store_bin_proc.alloct_stock_bal, 'ADJISS') and raises the "ai_conf" task. Authorizing issues it
 * (store_bin_proc.upd_stock_bal); rejecting releases the allocation (dealloct_stock_bal) and sets it back to New.
 *
 * Not carried over from the old page:
 * - deleting a line deleted that item / lot / bin from every adjustment; rejecting passed the number as the date;
 * - saving an item's lots again added them twice (now they replace the item's lines);
 * - the quantity is checked against the bin's stock on the server too; an adjustment can only change while New;
 * - the item series are the site's (the old list had every series; other series have no site items);
 * - the date must be in the chosen year and not after today; the remark is required (as the old form), 120 max.
 *
 * Adjustment Receipt (old adj_receipt.php) shares the tables and most of this ($type 'R': TRAN_TYPE 'R', number 'AR',
 * task "ar_conf"): its lines are the item's existing lots (receipt quantity, the lot's rate / dates) and new lots
 * (lot, bin, rate, dates, quantity; SUNDRY_TYPE 'N'). Sending raises the task (no allocation); authorizing puts the
 * stock in (store_bin_proc.upd_stock_bal_recp, 'ADJRCP'); rejecting sets it back to New.
 * Not carried over: the old authorize never checked the stock call's result; deleting a line deleted that item / lot
 * from every adjustment; a new lot could repeat one of the item's existing lot + bin.
 */

require_once __DIR__ . "/../purchase/poCommon.php"; // eppPurPlsql(), eppPoNumText(); with itemCommon + eppTaskFlow

const EPP_ADI_PROC = 'adj_issue.php';
const EPP_ADI_TASK = 'ai_conf';
const EPP_ADI_REF = 'ADJISS';
const EPP_ADI_REMARKS_MAX = 120;
const EPP_ADI_STATUS = [
    'N' => 'New',
    'T' => 'Pending Authorization',
    'Y' => 'Authorized',
];

/** Per type: the screen, its task, number series, stock reference and the words for messages. */
const EPP_ADJ_TYPES = [
    'I' => ['proc' => 'adj_issue.php', 'task' => 'ai_conf', 'series' => 'AI', 'ref' => 'ADJISS', 'screen' => 'Adjustment Issue', 'noun' => 'adjustment issue'],
    'R' => ['proc' => 'adj_receipt.php', 'task' => 'ar_conf', 'series' => 'AR', 'ref' => 'ADJRCP', 'screen' => 'Adjustment Receipt', 'noun' => 'adjustment receipt'],
];

/** The request's type: 'R' (receipt) or 'I' (issue, the default). */
function eppAdiType($raw): string
{
    return strtoupper(trim((string)$raw)) === 'R' ? 'R' : 'I';
}

/** 'edit' for users with the screen, 'view' for authorizers of the task; stops otherwise. */
function eppAdiAccess(string $empCode, bool $needEdit = false, string $type = 'I'): string
{
    $t = EPP_ADJ_TYPES[$type];
    return eppItemAccess($empCode, $t['proc'], $t['screen'], $t['task'], $needEdit);
}

/** The EPP site chosen for this login; stops when none. */
function eppAdiSite(): string
{
    $site = eppTaskSite();
    if ($site === '') {
        apiResponse(false, "Please choose the EPP year and company first.", null, 400);
    }
    return $site;
}

/** The chosen accounting year: [code, from YYYY-MM-DD, to YYYY-MM-DD]. */
function eppAdiYear(): array
{
    $c = $_SESSION['epp_context'] ?? [];
    return [trim((string)($c['year'] ?? '')), (string)($c['frDate'] ?? ''), (string)($c['toDate'] ?? '')];
}

/** A new adjustment's default date: today, or the chosen year's last day when today isn't in the year. */
function eppAdiNewDate(): string
{
    [, $fr, $to] = eppAdiYear();
    $today = date('Y-m-d');
    if ($fr !== '' && $to !== '' && ($today < $fr || $today > $to)) {
        return $to;
    }
    return $today;
}

function eppAdiText($value): string
{
    return trim(preg_replace('/\s+/u', ' ', (string)$value));
}

/** A YYYY-MM-DD date, or ''. */
function eppAdiDate($value): string
{
    $v = trim((string)$value);
    $d = DateTime::createFromFormat('!Y-m-d', $v);
    return $d && $d->format('Y-m-d') === $v ? $v : '';
}

/** A quantity above 0 with up to 3 decimals, as text; '' when not. */
function eppAdiQty($value): string
{
    $v = trim((string)$value);
    if (!preg_match('/^\d{1,11}(\.\d{1,3})?$/', $v) || (float)$v <= 0) {
        return '';
    }
    return $v;
}

/** The site's active item series: [{value, label}]. */
function eppAdiItemSeries(string $site): array
{
    return array_map(fn($r) => [
        'value' => trim((string)$r['ITEM_SER']),
        'label' => trim((string)$r['ITEM_SER']) . ' - ' . trim((string)$r['DESCR']),
    ], multiRec(
        "SELECT A.ITEM_SER, A.DESCR
           FROM BCS_ITEMSER A JOIN BCS_SITE_ITEMSER B ON B.ITEM_SER = A.ITEM_SER
          WHERE A.STATUS = 'A' AND B.SITE_CODE = :p_site
          ORDER BY A.ITEM_SER",
        [':p_site' => $site]
    ) ?: []);
}

/** The site's adjustments (of the type) of the chosen year for the picker, latest first: [{value, label}]. */
function eppAdiList(string $site, string $type = 'I'): array
{
    [, $fr, $to] = eppAdiYear();
    if ($fr === '' || $to === '') {
        return [];
    }
    return array_map(fn($r) => [
        'value' => trim((string)$r['TRAN_ID']),
        'label' => trim((string)$r['TRAN_ID']) . ' - ' . $r['DT'] . ' - ' . trim((string)$r['ITEM_SER'])
            . ' - ' . trim((string)$r['REMARKS']),
    ], multiRec(
        "SELECT TRAN_ID, TO_CHAR(TRAN_DATE, 'DD-Mon-YYYY') AS DT, ITEM_SER, REMARKS
           FROM BCS_ADJ_ISSUE_RECEIPT
          WHERE SITE_CODE = :p_site AND TRAN_TYPE = :p_type
            AND TRAN_DATE BETWEEN TO_DATE(:p_fr, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD')
          ORDER BY TRAN_ID DESC",
        [':p_site' => $site, ':p_type' => $type, ':p_fr' => $fr, ':p_to' => $to]
    ) ?: []);
}

/** The site's adjustments (of the type) of a month (the list), latest first. */
function eppAdiMonth(string $site, string $month, string $type = 'I'): array
{
    return array_map(fn($r) => [
        'tranId'     => trim((string)$r['TRAN_ID']),
        'date'       => (string)$r['DT'],
        'itemSer'    => trim((string)$r['ITEM_SER']) . ($r['SER_DESCR'] ? ' - ' . trim((string)$r['SER_DESCR']) : ''),
        'remarks'    => trim((string)$r['REMARKS']),
        'lines'      => (int)$r['LINES'],
        'madeBy'     => trim((string)($r['BY_NAME'] ?? '')),
        'status'     => trim((string)$r['ST']),
        'statusText' => EPP_ADI_STATUS[trim((string)$r['ST'])] ?? trim((string)$r['ST']),
    ], multiRec(
        "SELECT A.TRAN_ID, TO_CHAR(A.TRAN_DATE, 'YYYY-MM-DD') AS DT, A.ITEM_SER, A.REMARKS, NVL(TRIM(A.CONFIRMED), 'N') AS ST,
                (SELECT MAX(I.DESCR) FROM BCS_ITEMSER I WHERE I.ITEM_SER = A.ITEM_SER) AS SER_DESCR,
                (SELECT COUNT(*) FROM BCS_ADJ_ISSU_RECP_DETAILS D WHERE D.TRAN_ID = A.TRAN_ID) AS LINES,
                NVL(GET_EMP_NAME(A.CHG_BY), A.CHG_BY) AS BY_NAME
           FROM BCS_ADJ_ISSUE_RECEIPT A
          WHERE A.SITE_CODE = :p_site AND A.TRAN_TYPE = :p_type AND TRUNC(A.TRAN_DATE, 'MM') = TO_DATE(:p_mon, 'YYYY-MM')
          ORDER BY A.TRAN_DATE DESC, A.TRAN_ID DESC",
        [':p_site' => $site, ':p_type' => $type, ':p_mon' => $month]
    ) ?: []);
}

/** The adjustment's header row (of the type), or null. */
function eppAdiRow(string $id, string $type = 'I'): ?array
{
    if ($id === '') {
        return null;
    }
    $rows = multiRec(
        "SELECT A.TRAN_ID, A.SITE_CODE, A.ITEM_SER, A.REMARKS, A.CHG_BY, NVL(TRIM(A.CONFIRMED), 'N') AS STATUS,
                TO_CHAR(A.TRAN_DATE, 'YYYY-MM-DD') AS DT_ISO, TO_CHAR(A.TRAN_DATE, 'DD-Mon-YYYY') AS DT_TXT,
                NVL(GET_EMP_NAME(A.CHG_BY), A.CHG_BY) AS BY_NAME,
                (SELECT MAX(I.DESCR) FROM BCS_ITEMSER I WHERE I.ITEM_SER = A.ITEM_SER) AS SER_DESCR
           FROM BCS_ADJ_ISSUE_RECEIPT A
          WHERE A.TRAN_ID = :p_id AND A.TRAN_TYPE = :p_type",
        [':p_id' => $id, ':p_type' => $type]
    );
    return $rows[0] ?? null;
}

/** The adjustment if the company's and still New; stops otherwise. */
function eppAdiEditable(string $id, string $site, string $type = 'I'): array
{
    $noun = EPP_ADJ_TYPES[$type]['noun'];
    $a = eppAdiRow($id, $type);
    if (!$a || trim((string)$a['SITE_CODE']) !== $site) {
        apiResponse(false, "This {$noun} wasn't found for the chosen company.", null, 404);
    }
    if ($a['STATUS'] !== 'N') {
        $what = EPP_ADI_STATUS[$a['STATUS']] ?? $a['STATUS'];
        apiResponse(false, "This {$noun} is {$what} and can't be changed.", null, 409);
    }
    return $a;
}

/** Locks the adjustment's row for the rest of the transaction (two users changing it at once). */
function eppAdiLock(string $id): void
{
    $b = [':p_id' => $id];
    eppTaskExec("UPDATE BCS_ADJ_ISSUE_RECEIPT SET TRAN_ID = TRAN_ID WHERE TRAN_ID = :p_id", $b);
}

/** The adjustment's lines (raw), for the stock calls. */
function eppAdiRawLines(string $id): array
{
    return multiRec(
        "SELECT ITEM_CODE, LOT_NO, NVL(BIN_NO, 'NA') AS BIN_NO, LOC_CODE, NVL(SUNDRY_TYPE, ' ') AS SUNDRY,
                TO_CHAR(QUANTITY, 'TM9', 'NLS_NUMERIC_CHARACTERS=''.,''') AS QTY,
                TO_CHAR(NVL(RATE, 0), 'TM9', 'NLS_NUMERIC_CHARACTERS=''.,''') AS RATE,
                TO_CHAR(MFG_DATE, 'YYYY-MM-DD') AS MFG, TO_CHAR(EXP_DATE, 'YYYY-MM-DD') AS EXP
           FROM BCS_ADJ_ISSU_RECP_DETAILS WHERE TRAN_ID = :p_id
          ORDER BY ITEM_CODE, LOT_NO, BIN_NO",
        [':p_id' => $id]
    ) ?: [];
}

/** The adjustment's lines for the screen. */
function eppAdiLines(string $id): array
{
    return array_map(fn($r) => [
        'itemCode' => trim((string)$r['ITEM_CODE']),
        'descr'    => trim((string)$r['DESCR']),
        'unit'     => trim((string)$r['UNIT']),
        'lot'      => trim((string)$r['LOT_NO']),
        'bin'      => trim((string)$r['BIN']),
        'quantity' => eppPoNumText($r['QTY']),
        'rate'     => eppPoNumText($r['RATE']),
        'amount'   => eppPoNumText($r['AMT']),
        'mfgDate'  => (string)$r['MFG'],
        'expDate'  => (string)$r['EXP'],
        'newLot'   => trim((string)$r['SUNDRY_TYPE']) === 'N',
    ], multiRec(
        "SELECT D.ITEM_CODE, I.DESCR, D.UNIT, D.LOT_NO, NVL(D.BIN_NO, 'NA') AS BIN, D.SUNDRY_TYPE,
                TO_CHAR(D.QUANTITY, 'TM9', 'NLS_NUMERIC_CHARACTERS=''.,''') AS QTY,
                TO_CHAR(D.RATE, 'TM9', 'NLS_NUMERIC_CHARACTERS=''.,''') AS RATE,
                TO_CHAR(NVL(D.AMOUNT, D.QUANTITY * D.RATE), 'TM9', 'NLS_NUMERIC_CHARACTERS=''.,''') AS AMT,
                TO_CHAR(D.MFG_DATE, 'YYYY-MM-DD') AS MFG, TO_CHAR(D.EXP_DATE, 'YYYY-MM-DD') AS EXP
           FROM BCS_ADJ_ISSU_RECP_DETAILS D JOIN BCS_ITEM I ON I.ITEM_CODE = D.ITEM_CODE
          WHERE D.TRAN_ID = :p_id
          ORDER BY I.DESCR, D.ITEM_CODE, D.LOT_NO, D.BIN_NO",
        [':p_id' => $id]
    ) ?: []);
}

/** { adj, lines } for the screen, or null. */
function eppAdiLoad(string $id, string $type = 'I'): ?array
{
    $a = eppAdiRow($id, $type);
    if (!$a) {
        return null;
    }
    $ser = trim((string)$a['ITEM_SER']);
    return [
        'adj' => [
            'tranId'      => trim((string)$a['TRAN_ID']),
            'site'        => trim((string)$a['SITE_CODE']),
            'tranDate'    => (string)$a['DT_ISO'],
            'itemSer'     => $ser,
            'itemSerName' => $a['SER_DESCR'] ? $ser . ' - ' . trim((string)$a['SER_DESCR']) : $ser,
            'remarks'     => trim((string)$a['REMARKS']),
            'madeBy'      => trim((string)($a['BY_NAME'] ?? '')),
            'status'      => $a['STATUS'],
            'statusText'  => EPP_ADI_STATUS[$a['STATUS']] ?? $a['STATUS'],
        ],
        'lines' => eppAdiLines($id),
    ];
}

/** The site's active items of the adjustment's series: [{value, label}]. */
function eppAdiItemOptions(array $a): array
{
    return array_map(fn($r) => [
        'value' => trim((string)$r['ITEM_CODE']),
        'label' => trim((string)$r['ITEM_CODE']) . ' - ' . trim((string)$r['DESCR']),
    ], multiRec(
        "SELECT A.ITEM_CODE, B.DESCR
           FROM BCS_SITE_ITEMS A JOIN BCS_ITEM B ON B.ITEM_CODE = A.ITEM_CODE
          WHERE A.STATUS = 'A' AND B.STATUS = 'A' AND A.SITE_CODE = :p_site AND A.ITEM_SER = :p_ser
          ORDER BY B.DESCR",
        [':p_site' => trim((string)$a['SITE_CODE']), ':p_ser' => trim((string)$a['ITEM_SER'])]
    ) ?: []);
}

/** The site item's unit and approved location: [unit, loc]; stops when it isn't the site's item of the series. */
function eppAdiSiteItem(array $a, string $item): array
{
    $r = multiRec(
        "SELECT UNIT, LOC_CODE_APRV FROM BCS_SITE_ITEMS WHERE ITEM_CODE = :p_item AND SITE_CODE = :p_site AND ITEM_SER = :p_ser",
        [':p_item' => $item, ':p_site' => trim((string)$a['SITE_CODE']), ':p_ser' => trim((string)$a['ITEM_SER'])]
    );
    if (!$r) {
        apiResponse(false, "{$item} isn't an item of this company's item series " . trim((string)$a['ITEM_SER']) . ".", null, 400);
    }
    return [trim((string)$r[0]['UNIT']), trim((string)$r[0]['LOC_CODE_APRV'])];
}

/** A comma list from a store_bin_proc function returning one (lot numbers, bins): sorted, no blanks. */
function eppAdiProcList(string $expr, array $binds): array
{
    // A query (as the old page), not a PL/SQL block: the list can be longer than an out bind's buffer.
    $r = multiRec("SELECT {$expr} AS L FROM DUAL", $binds);
    $list = array_values(array_filter(array_map('trim', explode(',', (string)($r[0]['L'] ?? ''))), fn($v) => $v !== ''));
    sort($list);
    return $list;
}

/**
 * The item's lots and bins with stock on the date at its approved location (as the old popup):
 * [{ lot, bin, balance, rate, mfgDate, expDate }].
 */
function eppAdiItemLots(string $dateIso, string $item, string $site, string $loc): array
{
    $base = [':p_date' => $dateIso, ':p_item' => $item, ':p_site' => $site, ':p_loc' => $loc === '' ? null : $loc];
    $lots = eppAdiProcList("store_bin_proc.get_item_lotnos(TO_DATE(:p_date, 'YYYY-MM-DD'), :p_item, :p_site, :p_loc)", $base);
    $rows = [];
    foreach ($lots as $lot) {
        $bins = eppAdiProcList(
            "store_bin_proc.get_item_lotbins(TO_DATE(:p_date, 'YYYY-MM-DD'), :p_item, :p_lot, :p_site, :p_loc)",
            $base + [':p_lot' => $lot]
        );
        foreach ($bins as $bin) {
            $bal = multiRec(
                "SELECT TO_CHAR(store_bin_proc.get_bin_stock(TO_DATE(:p_date, 'YYYY-MM-DD'), :p_item, :p_site, :p_lot, :p_bin, :p_loc),
                                'TM9', 'NLS_NUMERIC_CHARACTERS=''.,''') AS B FROM DUAL",
                $base + [':p_lot' => $lot, ':p_bin' => $bin]
            );
            $balance = eppPoNumText($bal[0]['B'] ?? '');
            if ((float)$balance <= 0) {
                continue;
            }
            $det = multiRec(
                "SELECT * FROM (
                    SELECT TO_CHAR(RATE, 'TM9', 'NLS_NUMERIC_CHARACTERS=''.,''') AS RATE,
                           TO_CHAR(MFG_DATE, 'YYYY-MM-DD') AS MFG, TO_CHAR(EXP_DATE, 'YYYY-MM-DD') AS EXP
                      FROM BCS_STOCK_BALANCE
                     WHERE ITEM_CODE = :p_item AND LOT_NO = :p_lot AND SITE_CODE = :p_site AND NVL(LOC_CODE, '#') = NVL(:p_loc, '#')
                       AND NVL(BIN_NO, 'NA') = :p_bin
                     ORDER BY ASON_DATE DESC)
                  WHERE ROWNUM = 1",
                [':p_item' => $item, ':p_lot' => $lot, ':p_site' => $site, ':p_loc' => $loc === '' ? null : $loc, ':p_bin' => $bin]
            )[0] ?? [];
            $rows[] = [
                'lot'     => $lot,
                'bin'     => $bin,
                'balance' => $balance,
                'rate'    => eppPoNumText($det['RATE'] ?? '') ?: '0',
                'mfgDate' => (string)($det['MFG'] ?? ''),
                'expDate' => (string)($det['EXP'] ?? ''),
            ];
        }
    }
    return $rows;
}

/** Stops the call with a message (the transaction is rolled back). */
function eppAdiFail(string $message): void
{
    global $sql___func___con;
    oci_rollback($sql___func___con);
    apiResponse(false, $message . " Nothing was changed.", null, 400);
}

/**
 * Runs a store_bin_proc stock call for each line of the adjustment: 'alloc' alloct_stock_bal / 'dealloc'
 * dealloct_stock_bal / 'issue' upd_stock_bal (issue, 'ADJISS'); 'receive' upd_stock_bal_recp (receipt, 'ADJRCP', with
 * the line's rate and dates, at the item's approved location). Stops on its error codes (-1 failed, -8 / -9 the stock
 * would go negative).
 */
function eppAdiStock(string $kind, string $id, string $site, string $dateIso): void
{
    $num = fn($b) => eppItemNumSql($b);
    $iss = EPP_ADJ_TYPES['I']['ref'];
    $rcp = EPP_ADJ_TYPES['R']['ref'];
    $d = "TO_DATE(:p_date, 'YYYY-MM-DD')";
    $call = [
        'alloc'   => "store_bin_proc.alloct_stock_bal({$d}, :p_item, :p_site, :p_lot, :p_bin, {$num(':p_qty')}, :p_loc, :p_id, '{$iss}')",
        'dealloc' => "store_bin_proc.dealloct_stock_bal({$d}, :p_item, :p_site, :p_lot, :p_bin, {$num(':p_qty')}, :p_loc, :p_id, '{$iss}')",
        'issue'   => "store_bin_proc.upd_stock_bal({$d}, :p_item, :p_site, :p_lot, :p_bin, {$num(':p_qty')}, :p_loc, '{$iss}', :p_id, {$d})",
        'receive' => "store_bin_proc.upd_stock_bal_recp({$d}, :p_item, :p_site, :p_lot, :p_bin, {$num(':p_qty')}, :p_loc, '{$rcp}', :p_id,
                          {$num(':p_rate')}, TO_DATE(:p_mfg, 'YYYY-MM-DD'), TO_DATE(:p_exp, 'YYYY-MM-DD'))",
    ][$kind];
    $what = ['alloc' => 'allocate', 'dealloc' => 'release', 'issue' => 'issue', 'receive' => 'receive'][$kind];
    foreach (eppAdiRawLines($id) as $l) {
        $item = trim((string)$l['ITEM_CODE']);
        $lot = trim((string)$l['LOT_NO']);
        $bin = trim((string)$l['BIN_NO']);
        $binds = [
            ':p_date' => $dateIso, ':p_item' => $item, ':p_site' => $site, ':p_lot' => $lot, ':p_bin' => $bin,
            ':p_qty' => eppPoNumText($l['QTY']), ':p_loc' => trim((string)$l['LOC_CODE']) ?: null, ':p_id' => $id,
        ];
        if ($kind === 'receive') {
            $binds += [
                ':p_rate' => eppPoNumText($l['RATE']) ?: '0',
                ':p_mfg' => (string)$l['MFG'] === '' ? null : (string)$l['MFG'],
                ':p_exp' => (string)$l['EXP'] === '' ? null : (string)$l['EXP'],
            ];
        }
        $res = eppPurPlsql("BEGIN :o_k := TO_CHAR({$call}); END;", $binds, [':o_k']);
        $k = trim((string)$res[':o_k']);
        if ($k === '-1') {
            eppAdiFail("Unable to {$what} the stock of {$item} (lot {$lot}, bin {$bin}).");
        }
        if ($k === '-8' || $k === '-9') {
            eppAdiFail("The stock of {$item} (lot {$lot}, bin {$bin}) would go negative.");
        }
    }
}

/** Stops unless the type's task may be decided now: pending, from the adjustment's company. */
function eppAdiCheckDecide(string $id, string $type = 'I'): void
{
    $noun = EPP_ADJ_TYPES[$type]['noun'];
    $a = eppAdiRow($id, $type);
    if (!$a) {
        apiResponse(false, "This {$noun} no longer exists.", null, 404);
    }
    if ($a['STATUS'] !== 'T') {
        $what = EPP_ADI_STATUS[$a['STATUS']] ?? $a['STATUS'];
        apiResponse(false, "This {$noun} is {$what}, not pending authorization.", null, 409);
    }
    $site = trim((string)$a['SITE_CODE']);
    if ($site !== eppTaskSite()) {
        apiResponse(false, "This {$noun} belongs to {$site}. Please choose that company to authorize it.", null, 400);
    }
}

/**
 * The "ai_conf" task was decided (as the old page). Authorize ('C'): the stock is issued (upd_stock_bal) and it is
 * confirmed. Reject ('X'): the allocation is released and it is back to New. Runs inside the caller's transaction.
 */
function eppAdiDecided(string $id, string $decision, string $empCode): void
{
    $a = eppAdiRow($id, 'I');
    $site = trim((string)$a['SITE_CODE']);
    $b = [':p_id' => $id];
    if ($decision === 'C') {
        eppAdiStock('issue', $id, $site, (string)$a['DT_ISO']);
        eppTaskExec("UPDATE BCS_ADJ_ISSUE_RECEIPT SET CONFIRMED = 'Y', CONF_DATE = SYSDATE WHERE TRAN_ID = :p_id", $b);
    } else {
        eppAdiStock('dealloc', $id, $site, (string)$a['DT_ISO']);
        eppTaskExec("UPDATE BCS_ADJ_ISSUE_RECEIPT SET CONFIRMED = 'N' WHERE TRAN_ID = :p_id", $b);
    }
}

/**
 * The "ar_conf" task was decided (as the old page). Authorize ('C'): the stock is received (upd_stock_bal_recp) and
 * it is confirmed. Reject ('X'): back to New. Runs inside the caller's transaction.
 */
function eppAdrDecided(string $id, string $decision, string $empCode): void
{
    $a = eppAdiRow($id, 'R');
    $b = [':p_id' => $id];
    if ($decision === 'C') {
        eppAdiStock('receive', $id, trim((string)$a['SITE_CODE']), (string)$a['DT_ISO']);
        eppTaskExec("UPDATE BCS_ADJ_ISSUE_RECEIPT SET CONFIRMED = 'Y', CONF_DATE = SYSDATE WHERE TRAN_ID = :p_id", $b);
    } else {
        eppTaskExec("UPDATE BCS_ADJ_ISSUE_RECEIPT SET CONFIRMED = 'N' WHERE TRAN_ID = :p_id", $b);
    }
}

/** The stock bins for a new lot (BCS_STOCK_BIN, as the old popup), with "NA" (no bin) first: [{value, label}]. */
function eppAdrBins(): array
{
    $bins = array_map(fn($r) => trim((string)$r['BIN_DESC']), multiRec(
        "SELECT DISTINCT BIN_DESC FROM BCS_STOCK_BIN WHERE BIN_DESC IS NOT NULL ORDER BY 1"
    ) ?: []);
    $bins = array_values(array_filter($bins, fn($b) => $b !== '' && $b !== 'NA'));
    return array_merge([['value' => 'NA', 'label' => 'NA (no bin)']], array_map(fn($b) => ['value' => $b, 'label' => $b], $bins));
}

/**
 * The item's existing lots and bins for a receipt (as the old popup: every lot / bin of the item at the site), with
 * the balance on the date at its approved location and the lot's latest rate / dates:
 * [{ lot, bin, balance, rate, mfgDate, expDate }].
 */
function eppAdrItemLots(string $dateIso, string $item, string $site, string $loc): array
{
    $pairs = multiRec(
        "SELECT DISTINCT LOT_NO, NVL(BIN_NO, 'NA') AS BIN_NO FROM BCS_STOCK_BALANCE
          WHERE ITEM_CODE = :p_item AND SITE_CODE = :p_site AND LOT_NO IS NOT NULL
          ORDER BY LOT_NO, BIN_NO",
        [':p_item' => $item, ':p_site' => $site]
    ) ?: [];
    $rows = [];
    foreach ($pairs as $p) {
        $lot = trim((string)$p['LOT_NO']);
        $bin = trim((string)$p['BIN_NO']);
        $bal = multiRec(
            "SELECT TO_CHAR(store_bin_proc.get_bin_stock(TO_DATE(:p_date, 'YYYY-MM-DD'), :p_item, :p_site, :p_lot, :p_bin, :p_loc),
                            'TM9', 'NLS_NUMERIC_CHARACTERS=''.,''') AS B FROM DUAL",
            [':p_date' => $dateIso, ':p_item' => $item, ':p_site' => $site, ':p_lot' => $lot, ':p_bin' => $bin, ':p_loc' => $loc === '' ? null : $loc]
        );
        $det = multiRec(
            "SELECT * FROM (
                SELECT TO_CHAR(RATE, 'TM9', 'NLS_NUMERIC_CHARACTERS=''.,''') AS RATE,
                       TO_CHAR(MFG_DATE, 'YYYY-MM-DD') AS MFG, TO_CHAR(EXP_DATE, 'YYYY-MM-DD') AS EXP
                  FROM BCS_STOCK_BALANCE
                 WHERE LOT_NO = :p_lot AND ITEM_CODE = :p_item AND SITE_CODE = :p_site
                 ORDER BY ASON_DATE DESC)
              WHERE ROWNUM = 1",
            [':p_lot' => $lot, ':p_item' => $item, ':p_site' => $site]
        )[0] ?? [];
        $rows[] = [
            'lot'     => $lot,
            'bin'     => $bin,
            'balance' => eppPoNumText($bal[0]['B'] ?? '') ?: '0',
            'rate'    => eppPoNumText($det['RATE'] ?? '') ?: '0',
            'mfgDate' => (string)($det['MFG'] ?? ''),
            'expDate' => (string)($det['EXP'] ?? ''),
        ];
    }
    return $rows;
}
