<?php
/*
 * EPP > Stores > Transaction > Adjustment Issue - Receipt (old adj_issue_receipt.php / adj_issue_receipt_sv.php
 * saveIssueReceipt / confirmIssueReceipt): a stock count. For a date, item series and location it lists every lot / bin of
 * the series' items (approved at that location) with stock on the date; the counted quantity is entered and the
 * difference becomes a bulk adjustment: less than the balance -> an Adjustment Issue line, more -> an Adjustment Receipt
 * line (the same tables as those pages: BCS_ADJ_ISSUE_RECEIPT TRAN_TYPE 'I' number 'AI' / 'R' number 'AR', remark
 * "BULK ADJUSTMENT ISSUE" / "BULK ADJUSTMENT RECEIPT", CONFIRMED 'N'). Confirm posts both at once, with no task, as the
 * old page: the issue's stock is allocated and issued (alloct_stock_bal + upd_stock_bal, 'ADJISS'), the receipt's received
 * (upd_stock_bal_recp, 'ADJRCP'); both become 'Y'.
 *
 * One New bulk issue and one New bulk receipt per site + date + item series (as the old page found them); each location's
 * lines are saved over that location's lines only.
 *
 * Not carried over from the old page:
 * - its Save never saved (an exit was left before the commit);
 * - saving replaced every line of any New adjustment of the date + series, also ones made on the Adjustment Issue /
 *   Receipt pages and other locations' lines; now only the bulk ones, and only that location's lines;
 * - the counted quantity is checked (a number of 0 or more, up to 3 decimals) and the adjustment worked out on the server;
 *   the Adj Qty box could be typed in and then disagreed with the count; the rate / dates came from any balance row of the lot;
 * - the item series are the site's (the old list had every series).
 */

require_once __DIR__ . "/adjIssueCommon.php"; // eppAdi* (site, year, dates, stock calls), eppPurPlsql, eppPoNumText

const EPP_ADB_PROC = 'adj_issue_receipt.php';
const EPP_ADB_SCREEN = 'Adjustment Issue - Receipt';
const EPP_ADB_REMARKS = ['I' => 'BULK ADJUSTMENT ISSUE', 'R' => 'BULK ADJUSTMENT RECEIPT'];

/** 'edit' for users with the screen; stops otherwise (there is no task). */
function eppAdbAccess(string $empCode): string
{
    return eppItemAccess($empCode, EPP_ADB_PROC, EPP_ADB_SCREEN, null, true);
}

/** Active stock locations: [{value, label}]. */
function eppAdbLocations(): array
{
    return array_map(fn($r) => [
        'value' => trim((string)$r['LOC_CODE']),
        'label' => trim((string)$r['LOC_CODE']) . ' - ' . trim((string)$r['DESCR']),
    ], multiRec("SELECT LOC_CODE, DESCR FROM BCS_LOCATION WHERE STATUS = 'A' ORDER BY DESCR") ?: []);
}

/** The site's adjustments (issues and receipts) of the chosen year for the picker, latest first: [{value, label}]. */
function eppAdbList(string $site): array
{
    [, $fr, $to] = eppAdiYear();
    if ($fr === '' || $to === '') {
        return [];
    }
    return array_map(fn($r) => [
        'value' => trim((string)$r['TRAN_ID']),
        'label' => ($r['TRAN_TYPE'] === 'R' ? 'Receipt' : 'Issue') . ' ' . trim((string)$r['TRAN_ID']) . ' - ' . $r['DT']
            . ' - ' . trim((string)$r['ITEM_SER']) . ' - ' . trim((string)$r['REMARKS']),
    ], multiRec(
        "SELECT TRAN_ID, TRAN_TYPE, TO_CHAR(TRAN_DATE, 'DD-Mon-YYYY') AS DT, ITEM_SER, REMARKS
           FROM BCS_ADJ_ISSUE_RECEIPT
          WHERE SITE_CODE = :p_site
            AND TRAN_DATE BETWEEN TO_DATE(:p_fr, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD')
          ORDER BY TRAN_DATE DESC, TRAN_ID DESC",
        [':p_site' => $site, ':p_fr' => $fr, ':p_to' => $to]
    ) ?: []);
}

/** The New bulk adjustment (type I / R) of the site + date + series: its number, or ''. */
function eppAdbOpen(string $site, string $dateIso, string $ser, string $type): string
{
    $r = multiRec(
        "SELECT MAX(TRAN_ID) AS ID FROM BCS_ADJ_ISSUE_RECEIPT
          WHERE SITE_CODE = :p_site AND TRAN_TYPE = :p_type AND ITEM_SER = :p_ser
            AND TRAN_DATE = TO_DATE(:p_date, 'YYYY-MM-DD') AND NVL(TRIM(CONFIRMED), 'N') = 'N'
            AND UPPER(TRIM(REMARKS)) = :p_rem",
        [':p_site' => $site, ':p_type' => $type, ':p_ser' => $ser, ':p_date' => $dateIso, ':p_rem' => EPP_ADB_REMARKS[$type]]
    );
    return trim((string)($r[0]['ID'] ?? ''));
}

/** Any adjustment's header + lines for the read-only view, or null. */
function eppAdbLoadAny(string $id): ?array
{
    $rows = multiRec(
        "SELECT A.TRAN_ID, A.TRAN_TYPE, A.SITE_CODE, A.ITEM_SER, A.REMARKS, NVL(TRIM(A.CONFIRMED), 'N') AS STATUS,
                TO_CHAR(A.TRAN_DATE, 'YYYY-MM-DD') AS DT, NVL(GET_EMP_NAME(A.CHG_BY), A.CHG_BY) AS BY_NAME,
                (SELECT MAX(I.DESCR) FROM BCS_ITEMSER I WHERE I.ITEM_SER = A.ITEM_SER) AS SER_DESCR,
                (SELECT MAX(D.LOC_CODE) FROM BCS_ADJ_ISSU_RECP_DETAILS D WHERE D.TRAN_ID = A.TRAN_ID) AS LOC
           FROM BCS_ADJ_ISSUE_RECEIPT A WHERE A.TRAN_ID = :p_id",
        [':p_id' => $id]
    );
    $a = $rows[0] ?? null;
    if (!$a) {
        return null;
    }
    $n = fn($c) => "TO_CHAR({$c}, 'TM9', 'NLS_NUMERIC_CHARACTERS=''.,''')";
    $lines = array_map(fn($r) => [
        'itemCode'  => trim((string)$r['ITEM_CODE']),
        'descr'     => trim((string)$r['DESCR']),
        'unit'      => trim((string)$r['UNIT']),
        'lot'       => trim((string)$r['LOT_NO']),
        'bin'       => trim((string)$r['BIN']),
        'loc'       => trim((string)$r['LOC_CODE']),
        'balance'   => eppPoNumText($r['BAL']),
        'quantity'  => eppPoNumText($r['QTY']),
        'rate'      => eppPoNumText($r['RATE']),
        'mrp'       => eppPoNumText($r['MRP']),
        'mrpAmount' => eppPoNumText($r['MRP_AMT']),
    ], multiRec(
        "SELECT D.ITEM_CODE, I.DESCR, D.UNIT, D.LOT_NO, NVL(D.BIN_NO, 'NA') AS BIN, D.LOC_CODE,
                {$n('D.ASON_BAL')} AS BAL, {$n('D.QUANTITY')} AS QTY, {$n('D.RATE')} AS RATE, {$n('NVL(D.MRP_RATE, D.RATE)')} AS MRP,
                {$n('D.QUANTITY * NVL(D.MRP_RATE, D.RATE)')} AS MRP_AMT
           FROM BCS_ADJ_ISSU_RECP_DETAILS D JOIN BCS_ITEM I ON I.ITEM_CODE = D.ITEM_CODE
          WHERE D.TRAN_ID = :p_id
          ORDER BY I.DESCR, D.ITEM_CODE, D.LOT_NO, D.BIN_NO",
        [':p_id' => $id]
    ) ?: []);
    $ser = trim((string)$a['ITEM_SER']);
    $status = $a['STATUS'];
    $type = trim((string)$a['TRAN_TYPE']) === 'R' ? 'R' : 'I';
    return [
        'adj' => [
            'tranId'      => trim((string)$a['TRAN_ID']),
            'type'        => $type,
            'typeText'    => $type === 'R' ? 'Receipt' : 'Issue',
            'site'        => trim((string)$a['SITE_CODE']),
            'tranDate'    => (string)$a['DT'],
            'itemSer'     => $ser,
            'itemSerName' => $a['SER_DESCR'] ? $ser . ' - ' . trim((string)$a['SER_DESCR']) : $ser,
            'loc'         => trim((string)$a['LOC']),
            'remarks'     => trim((string)$a['REMARKS']),
            'madeBy'      => trim((string)($a['BY_NAME'] ?? '')),
            'status'      => $status,
            'statusText'  => EPP_ADI_STATUS[$status] ?? $status,
            // A New bulk one opens in the count grid; anything else is only viewed here.
            'bulk'        => $status === 'N' && mb_strtoupper(trim((string)$a['REMARKS'])) === EPP_ADB_REMARKS[$type],
        ],
        'lines' => $lines,
    ];
}

/**
 * The count grid: every lot / bin of the series' site items approved at the location with stock on the date (the
 * latest balance row on or before it, less its allocation), with today's stock, the lot's rate / dates and MRP.
 * [{ itemCode, descr, unit, lot, bin, balance, nowBalance, rate, mrp, mfgDate, expDate }]
 */
function eppAdbStock(string $site, string $dateIso, string $ser, string $loc): array
{
    $plist = eppAdbMrpList($site);
    $n = fn($c) => "TO_CHAR({$c}, 'TM9', 'NLS_NUMERIC_CHARACTERS=''.,''')";
    $mrp = $plist !== '' ? "utility_proc.get_item_price(:p_pl, X.ITEM_CODE, X.LOT_NO)" : "NULL";
    $binds = [':p_site' => $site, ':p_date' => $dateIso, ':p_ser' => $ser, ':p_loc' => $loc];
    if ($plist !== '') {
        $binds[':p_pl'] = $plist;
    }
    return array_map(fn($r) => [
        'itemCode'   => trim((string)$r['ITEM_CODE']),
        'descr'      => trim((string)$r['DESCR']),
        'unit'       => trim((string)$r['UNIT']),
        'lot'        => trim((string)$r['LOT_NO']),
        'bin'        => trim((string)$r['BIN']),
        'balance'    => eppPoNumText($r['BAL']),
        'nowBalance' => eppPoNumText($r['NOW_BAL']) ?: '0',
        'rate'       => eppPoNumText($r['RATE']) ?: '0',
        'mrp'        => (float)eppPoNumText($r['MRP']) > 0 ? eppPoNumText($r['MRP']) : (eppPoNumText($r['RATE']) ?: '0'),
        'mfgDate'    => (string)$r['MFG'],
        'expDate'    => (string)$r['EXP'],
    ], multiRec(
        "SELECT X.ITEM_CODE, X.DESCR, X.UNIT, X.LOT_NO, X.BIN, {$n('X.BAL')} AS BAL, {$n('X.RATE')} AS RATE,
                TO_CHAR(X.MFG_DATE, 'YYYY-MM-DD') AS MFG, TO_CHAR(X.EXP_DATE, 'YYYY-MM-DD') AS EXP,
                {$n("store_bin_proc.get_bin_stock(TRUNC(SYSDATE), X.ITEM_CODE, :p_site, X.LOT_NO, X.BIN, :p_loc)")} AS NOW_BAL,
                {$n($mrp)} AS MRP
           FROM (
                SELECT S.ITEM_CODE, I.DESCR, SI.UNIT, S.LOT_NO, NVL(S.BIN_NO, 'NA') AS BIN,
                       S.BALANCE - NVL(S.ALLOC_QTY, 0) AS BAL, S.RATE, S.MFG_DATE, S.EXP_DATE,
                       ROW_NUMBER() OVER (PARTITION BY S.ITEM_CODE, S.LOT_NO, NVL(S.BIN_NO, 'NA')
                                          ORDER BY S.ASON_DATE DESC, S.ID DESC) AS RN
                  FROM BCS_STOCK_BALANCE S
                  JOIN BCS_SITE_ITEMS SI ON SI.ITEM_CODE = S.ITEM_CODE AND SI.SITE_CODE = S.SITE_CODE
                  JOIN BCS_ITEM I ON I.ITEM_CODE = S.ITEM_CODE
                 WHERE S.SITE_CODE = :p_site AND S.LOC_CODE = :p_loc AND S.LOT_NO IS NOT NULL
                   AND S.ASON_DATE <= TO_DATE(:p_date, 'YYYY-MM-DD')
                   AND SI.ITEM_SER = :p_ser AND SI.LOC_CODE_APRV = :p_loc
                ) X
          WHERE X.RN = 1 AND X.BAL > 0
          ORDER BY X.DESCR, X.ITEM_CODE, X.LOT_NO, X.BIN",
        $binds
    ) ?: []);
}

/** The MRP price list of the site's finance entity (BCS_FINENT_PARAMS MRP_PLIST), '' when none. */
function eppAdbMrpList(string $site): string
{
    $r = multiRec(
        "SELECT MAX(P.PARAM_VALUE) AS PL
           FROM BCS_FINENT_PARAMS P JOIN BCS_SITE S ON S.FIN_ENTITY = P.FIN_ENTITY
          WHERE P.PARAM_NAME = 'MRP_PLIST' AND S.SITE_CODE = :p_site",
        [':p_site' => $site]
    );
    return trim((string)($r[0]['PL'] ?? ''));
}

/** The location's lines of a bulk adjustment: "item|lot|bin" -> quantity. */
function eppAdbSaved(string $id, string $loc): array
{
    if ($id === '') {
        return [];
    }
    $out = [];
    foreach (multiRec(
        "SELECT ITEM_CODE, LOT_NO, NVL(BIN_NO, 'NA') AS BIN,
                TO_CHAR(QUANTITY, 'TM9', 'NLS_NUMERIC_CHARACTERS=''.,''') AS QTY
           FROM BCS_ADJ_ISSU_RECP_DETAILS WHERE TRAN_ID = :p_id AND NVL(LOC_CODE, '#') = :p_loc",
        [':p_id' => $id, ':p_loc' => $loc]
    ) ?: [] as $r) {
        $out[trim((string)$r['ITEM_CODE']) . '|' . trim((string)$r['LOT_NO']) . '|' . trim((string)$r['BIN'])] = eppPoNumText($r['QTY']);
    }
    return $out;
}

/**
 * The grid for the date + series + location: { issueNo, receiptNo, rows } where each row also has the counted quantity,
 * adjType ('Issue' / 'Receipt' / '') and adjQty from the New bulk adjustments.
 */
function eppAdbGrid(string $site, string $dateIso, string $ser, string $loc): array
{
    $issueNo = eppAdbOpen($site, $dateIso, $ser, 'I');
    $receiptNo = eppAdbOpen($site, $dateIso, $ser, 'R');
    $iss = eppAdbSaved($issueNo, $loc);
    $rcp = eppAdbSaved($receiptNo, $loc);
    $rows = array_map(function ($r) use ($iss, $rcp) {
        $k = $r['itemCode'] . '|' . $r['lot'] . '|' . $r['bin'];
        $type = '';
        $adj = '';
        $count = '';
        if (isset($iss[$k])) {
            [$type, $adj] = ['Issue', $iss[$k]];
            $count = eppPoNumText(round((float)$r['balance'] - (float)$adj, 3));
        } elseif (isset($rcp[$k])) {
            [$type, $adj] = ['Receipt', $rcp[$k]];
            $count = eppPoNumText(round((float)$r['balance'] + (float)$adj, 3));
        }
        return $r + ['quantity' => $count, 'adjType' => $type, 'adjQty' => $adj];
    }, eppAdbStock($site, $dateIso, $ser, $loc));
    return ['issueNo' => $issueNo, 'receiptNo' => $receiptNo, 'rows' => $rows];
}

/** Checks the date, series and location from the request; stops with field errors. Returns [date, series, loc]. */
function eppAdbCriteria(array $in, string $site): array
{
    [, $fr, $to] = eppAdiYear();
    $date = eppAdiDate($in['tranDate'] ?? '');
    $ser = mb_strtoupper(trim((string)($in['itemSer'] ?? '')));
    $loc = mb_strtoupper(trim((string)($in['loc'] ?? '')));
    $errors = [];
    if ($date === '') {
        $errors['tranDate'] = "Please enter the date.";
    } elseif (($fr !== '' && $date < $fr) || ($to !== '' && $date > $to)) {
        $errors['tranDate'] = "The date must be in the chosen year.";
    } elseif ($date > date('Y-m-d')) {
        $errors['tranDate'] = "The date can't be in the future.";
    }
    if ($ser === '') {
        $errors['itemSer'] = "Please select the item series.";
    } elseif (!in_array($ser, array_column(eppAdiItemSeries($site), 'value'), true)) {
        $errors['itemSer'] = "Please select an item series of this company.";
    }
    if ($loc === '') {
        $errors['loc'] = "Please select the location.";
    } elseif (!in_array($loc, array_column(eppAdbLocations(), 'value'), true)) {
        $errors['loc'] = "Please select an active location.";
    }
    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }
    return [$date, $ser, $loc];
}
