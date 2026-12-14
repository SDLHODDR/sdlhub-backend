<?php
/*
 * EPP > Stores > Transaction > Stock Transfer - Site (old stock_transfer_site.php / stock_transfer_site_sv.php /
 * stock_transfer_details.php flag=Transfer): moves stock from the chosen site to another site of its finance entity.
 *
 *   BCS_STOCK_TRANSFER      the transfer: TRAN_ID (utility_proc.get_tranId(site, year, 'ST')), TRAN_DATE, TRAN_TYPE 'F',
 *                           FIN_ENTITY_FROM / _TO, SITE_CODE_FROM (the chosen site) / SITE_CODE_TO, ACCT_CODE_FROM /
 *                           CCTR_CODE_FROM (the Stock Transfer Control's payment side), ACCT_CODE_TO / CCTR_CODE_TO (its
 *                           receipt side), REMARKS (60), NET_AMT (the lines' total), CONFIRMED N / T / Y, CONF_DATE,
 *                           EMP_CODE_APRV, CHG_ON / CHG_BY.
 *   BCS_STOCK_TRANSFER_DET  its lines: ID, ITEM_CODE, UNIT, LOT_NO, BIN_NO, QUANTITY, RATE (the lot's), LOC_CODE (the item's
 *                           approved location at the site from), NET_AMT, BIN_NO_TO (the bin it goes to).
 *
 * Flow, as the old page: save the header (date, site to: its accounts come from Stock Transfer Control, remark); pick an
 * item and tick its lots / bins with stock on the date, with the quantity and the bin to; Send For Authorization
 * allocates the stock (alloct_stock_bal, 'XFRX') and raises the "stock_transfer" task. Rejecting releases it
 * (dealloct_stock_bal) and sets it back to New. Authorizing issues it at the site from (upd_stock_bal), receives it at
 * the site to (upd_stock_bal_recp, with the lot's rate / dates) and posts the accounts (bcs_gentran.manual_gentran,
 * 'XFRX'): site from - each line credited to its item series' transfer account, the total debited to the payment
 * account; site to - the total credited to the receipt account, each line debited to its item series' transfer account.
 *
 * Not carried over from the old page:
 * - saving an item's lots never showed what was saved; a site could transfer to itself or to a site without Stock
 *   Transfer Control (its accounts were then blank);
 * - the quantity is checked against the bin's stock on the server too; an item must also be an item of the site to
 *   (its transfer account there is posted); the stock is received at the site to's approved location for the item;
 * - the receipt's stock call result was only checked for -1; a missing transfer account posted blank;
 * - a transfer can only change while New; the date must be in the chosen year and not after today.
 */

require_once __DIR__ . "/adjIssueCommon.php"; // eppAdi* helpers (site, year, dates, lots, bins), eppPurPlsql, eppPoNumText

const EPP_STF_PROC = 'stock_transfer_site.php';
const EPP_STF_SCREEN = 'Stock Transfer - Site';
const EPP_STF_TASK = 'stock_transfer';
const EPP_STF_SERIES = 'ST';
const EPP_STF_REF = 'XFRX';
const EPP_STF_REMARKS_MAX = 60;

/** 'edit' for users with the screen, 'view' for authorizers of the task; stops otherwise. */
function eppStfAccess(string $empCode, bool $needEdit = false): string
{
    return eppItemAccess($empCode, EPP_STF_PROC, EPP_STF_SCREEN, EPP_STF_TASK, $needEdit);
}

/** A site's finance entity, or ''. */
function eppStfFinEntity(string $site): string
{
    $r = multiRec("SELECT FIN_ENTITY FROM BCS_SITE WHERE SITE_CODE = :p_site", [':p_site' => $site]);
    return trim((string)($r[0]['FIN_ENTITY'] ?? ''));
}

/**
 * The sites the site can transfer to: those with a Stock Transfer Control row from it (other sites of its finance
 * entity), with the accounts: [{ value, label, acctFrom, acctFromName, cctrFrom, cctrFromName, acctTo, ... }].
 */
function eppStfTargets(string $site): array
{
    $fe = eppStfFinEntity($site);
    $t = fn($c) => trim((string)$c);
    return array_map(fn($r) => [
        'value'        => $t($r['SITE_CODE_TO']),
        'label'        => $t($r['SITE_CODE_TO']) . ($t($r['DESCR']) !== '' ? ' - ' . $t($r['DESCR']) : ''),
        'acctFrom'     => $t($r['ACCT_CODE_PAY']),
        'acctFromName' => $t($r['ACCT_PAY_NAME']),
        'cctrFrom'     => $t($r['CCTR_CODE_PAY']),
        'cctrFromName' => $t($r['CCTR_PAY_NAME']),
        'acctTo'       => $t($r['ACCT_CODE_RCP']),
        'acctToName'   => $t($r['ACCT_RCP_NAME']),
        'cctrTo'       => $t($r['CCTR_CODE_RCP']),
        'cctrToName'   => $t($r['CCTR_RCP_NAME']),
    ], multiRec(
        "SELECT C.SITE_CODE_TO, S.DESCR, C.ACCT_CODE_PAY, C.CCTR_CODE_PAY, C.ACCT_CODE_RCP, C.CCTR_CODE_RCP,
                (SELECT MAX(A.DESCR) FROM BCS_ACCOUNTS A WHERE A.ACCT_CODE = C.ACCT_CODE_PAY) AS ACCT_PAY_NAME,
                (SELECT MAX(A.DESCR) FROM BCS_ACCOUNTS A WHERE A.ACCT_CODE = C.ACCT_CODE_RCP) AS ACCT_RCP_NAME,
                (SELECT MAX(K.DESCR) FROM BCS_COSTCTR K WHERE K.CCTR_CODE = C.CCTR_CODE_PAY) AS CCTR_PAY_NAME,
                (SELECT MAX(K.DESCR) FROM BCS_COSTCTR K WHERE K.CCTR_CODE = C.CCTR_CODE_RCP) AS CCTR_RCP_NAME
           FROM BCS_STOCK_TRANSFER_CTRL C JOIN BCS_SITE S ON S.SITE_CODE = C.SITE_CODE_TO
          WHERE C.SITE_CODE_FROM = :p_site AND C.SITE_CODE_TO <> :p_site AND C.FIN_ENTITY_FROM = :p_fe AND S.FIN_ENTITY = :p_fe
          ORDER BY C.SITE_CODE_TO",
        [':p_site' => $site, ':p_fe' => $fe]
    ) ?: []);
}

/** The site's transfers of the chosen year for the picker, latest first: [{value, label}]. */
function eppStfList(string $site): array
{
    [, $fr, $to] = eppAdiYear();
    if ($fr === '' || $to === '') {
        return [];
    }
    return array_map(fn($r) => [
        'value' => trim((string)$r['TRAN_ID']),
        'label' => trim((string)$r['TRAN_ID']) . ' - ' . $r['DT'] . ' - To ' . trim((string)$r['SITE_CODE_TO'])
            . ' - ' . trim((string)$r['REMARKS']),
    ], multiRec(
        "SELECT TRAN_ID, TO_CHAR(TRAN_DATE, 'DD-Mon-YYYY') AS DT, SITE_CODE_TO, REMARKS
           FROM BCS_STOCK_TRANSFER
          WHERE SITE_CODE_FROM = :p_site
            AND TRAN_DATE BETWEEN TO_DATE(:p_fr, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD')
          ORDER BY TRAN_ID DESC",
        [':p_site' => $site, ':p_fr' => $fr, ':p_to' => $to]
    ) ?: []);
}

/** The site's transfers of a month (the list), latest first. */
function eppStfMonth(string $site, string $month): array
{
    return array_map(fn($r) => [
        'tranId'     => trim((string)$r['TRAN_ID']),
        'date'       => (string)$r['DT'],
        'siteTo'     => trim((string)$r['SITE_CODE_TO']),
        'remarks'    => trim((string)$r['REMARKS']),
        'lines'      => (int)$r['LINES'],
        'amount'     => eppPoNumText($r['AMT']) ?: '0',
        'madeBy'     => trim((string)($r['BY_NAME'] ?? '')),
        'status'     => trim((string)$r['ST']),
        'statusText' => EPP_ADI_STATUS[trim((string)$r['ST'])] ?? trim((string)$r['ST']),
    ], multiRec(
        "SELECT A.TRAN_ID, TO_CHAR(A.TRAN_DATE, 'YYYY-MM-DD') AS DT, A.SITE_CODE_TO, A.REMARKS, NVL(TRIM(A.CONFIRMED), 'N') AS ST,
                (SELECT COUNT(*) FROM BCS_STOCK_TRANSFER_DET D WHERE D.TRAN_ID = A.TRAN_ID) AS LINES,
                TO_CHAR(NVL(A.NET_AMT, 0), 'TM9', 'NLS_NUMERIC_CHARACTERS=''.,''') AS AMT,
                NVL(GET_EMP_NAME(A.CHG_BY), A.CHG_BY) AS BY_NAME
           FROM BCS_STOCK_TRANSFER A
          WHERE A.SITE_CODE_FROM = :p_site AND TRUNC(A.TRAN_DATE, 'MM') = TO_DATE(:p_mon, 'YYYY-MM')
          ORDER BY A.TRAN_DATE DESC, A.TRAN_ID DESC",
        [':p_site' => $site, ':p_mon' => $month]
    ) ?: []);
}

/** The transfer's header row, or null. */
function eppStfRow(string $id): ?array
{
    if ($id === '') {
        return null;
    }
    $rows = multiRec(
        "SELECT A.TRAN_ID, A.SITE_CODE_FROM, A.SITE_CODE_TO, A.ACCT_CODE_FROM, A.CCTR_CODE_FROM, A.ACCT_CODE_TO, A.CCTR_CODE_TO,
                A.REMARKS, NVL(TRIM(A.CONFIRMED), 'N') AS STATUS, TO_CHAR(A.TRAN_DATE, 'YYYY-MM-DD') AS DT_ISO,
                TO_CHAR(NVL(A.NET_AMT, 0), 'TM9', 'NLS_NUMERIC_CHARACTERS=''.,''') AS AMT,
                NVL(GET_EMP_NAME(A.CHG_BY), A.CHG_BY) AS BY_NAME,
                (SELECT MAX(X.DESCR) FROM BCS_ACCOUNTS X WHERE X.ACCT_CODE = A.ACCT_CODE_FROM) AS ACCT_FROM_NAME,
                (SELECT MAX(X.DESCR) FROM BCS_ACCOUNTS X WHERE X.ACCT_CODE = A.ACCT_CODE_TO) AS ACCT_TO_NAME,
                (SELECT MAX(K.DESCR) FROM BCS_COSTCTR K WHERE K.CCTR_CODE = A.CCTR_CODE_FROM) AS CCTR_FROM_NAME,
                (SELECT MAX(K.DESCR) FROM BCS_COSTCTR K WHERE K.CCTR_CODE = A.CCTR_CODE_TO) AS CCTR_TO_NAME
           FROM BCS_STOCK_TRANSFER A
          WHERE A.TRAN_ID = :p_id",
        [':p_id' => $id]
    );
    return $rows[0] ?? null;
}

/** The transfer if the site's (from) and still New; stops otherwise. */
function eppStfEditable(string $id, string $site): array
{
    $a = eppStfRow($id);
    if (!$a || trim((string)$a['SITE_CODE_FROM']) !== $site) {
        apiResponse(false, "This transfer wasn't found for the chosen company.", null, 404);
    }
    if ($a['STATUS'] !== 'N') {
        $what = EPP_ADI_STATUS[$a['STATUS']] ?? $a['STATUS'];
        apiResponse(false, "This transfer is {$what} and can't be changed.", null, 409);
    }
    return $a;
}

/** Locks the transfer's row for the rest of the transaction. */
function eppStfLock(string $id): void
{
    $b = [':p_id' => $id];
    eppTaskExec("UPDATE BCS_STOCK_TRANSFER SET TRAN_ID = TRAN_ID WHERE TRAN_ID = :p_id", $b);
}

/** Sets the header's NET_AMT to its lines' total. */
function eppStfTotal(string $id): void
{
    $b = [':p_id' => $id];
    eppTaskExec(
        "UPDATE BCS_STOCK_TRANSFER SET NET_AMT = (SELECT NVL(SUM(NET_AMT), 0) FROM BCS_STOCK_TRANSFER_DET WHERE TRAN_ID = :p_id)
          WHERE TRAN_ID = :p_id",
        $b
    );
}

/** The transfer's lines (raw), for the stock calls and the popup. */
function eppStfRawLines(string $id): array
{
    $n = fn($c) => "TO_CHAR({$c}, 'TM9', 'NLS_NUMERIC_CHARACTERS=''.,''')";
    return multiRec(
        "SELECT ID, ITEM_CODE, LOT_NO, NVL(BIN_NO, 'NA') AS BIN_NO, NVL(BIN_NO_TO, 'NA') AS BIN_NO_TO, LOC_CODE,
                {$n('QUANTITY')} AS QTY, {$n('NVL(RATE, 0)')} AS RATE
           FROM BCS_STOCK_TRANSFER_DET WHERE TRAN_ID = :p_id
          ORDER BY ITEM_CODE, LOT_NO, BIN_NO",
        [':p_id' => $id]
    ) ?: [];
}

/** { adj, lines } for the screen, or null. */
function eppStfLoad(string $id): ?array
{
    $a = eppStfRow($id);
    if (!$a) {
        return null;
    }
    $t = fn($c) => trim((string)$c);
    $n = fn($c) => "TO_CHAR({$c}, 'TM9', 'NLS_NUMERIC_CHARACTERS=''.,''')";
    return [
        'adj' => [
            'tranId'       => $t($a['TRAN_ID']),
            'site'         => $t($a['SITE_CODE_FROM']),
            'siteTo'       => $t($a['SITE_CODE_TO']),
            'tranDate'     => (string)$a['DT_ISO'],
            'acctFrom'     => $t($a['ACCT_CODE_FROM']),
            'acctFromName' => $t($a['ACCT_FROM_NAME']),
            'cctrFrom'     => $t($a['CCTR_CODE_FROM']),
            'cctrFromName' => $t($a['CCTR_FROM_NAME']),
            'acctTo'       => $t($a['ACCT_CODE_TO']),
            'acctToName'   => $t($a['ACCT_TO_NAME']),
            'cctrTo'       => $t($a['CCTR_CODE_TO']),
            'cctrToName'   => $t($a['CCTR_TO_NAME']),
            'remarks'      => $t($a['REMARKS']),
            'amount'       => eppPoNumText($a['AMT']) ?: '0',
            'madeBy'       => $t($a['BY_NAME'] ?? ''),
            'status'       => $a['STATUS'],
            'statusText'   => EPP_ADI_STATUS[$a['STATUS']] ?? $a['STATUS'],
        ],
        'lines' => array_map(fn($r) => [
            'id'       => (string)$r['ID'],
            'itemCode' => $t($r['ITEM_CODE']),
            'descr'    => $t($r['DESCR']),
            'unit'     => $t($r['UNIT']),
            'lot'      => $t($r['LOT_NO']),
            'bin'      => $t($r['BIN']),
            'binTo'    => $t($r['BIN_TO']),
            'quantity' => eppPoNumText($r['QTY']),
            'rate'     => eppPoNumText($r['RATE']),
            'amount'   => eppPoNumText($r['AMT']),
        ], multiRec(
            "SELECT D.ID, D.ITEM_CODE, I.DESCR, D.UNIT, D.LOT_NO, NVL(D.BIN_NO, 'NA') AS BIN, NVL(D.BIN_NO_TO, 'NA') AS BIN_TO,
                    {$n('D.QUANTITY')} AS QTY, {$n('D.RATE')} AS RATE, {$n('NVL(D.NET_AMT, D.QUANTITY * D.RATE)')} AS AMT
               FROM BCS_STOCK_TRANSFER_DET D JOIN BCS_ITEM I ON I.ITEM_CODE = D.ITEM_CODE
              WHERE D.TRAN_ID = :p_id
              ORDER BY I.DESCR, D.ITEM_CODE, D.LOT_NO, D.BIN_NO",
            [':p_id' => $id]
        ) ?: []),
    ];
}

/** The site's active items that are also items of the site to: [{value, label}]. */
function eppStfItemOptions(string $site, string $siteTo): array
{
    return array_map(fn($r) => [
        'value' => trim((string)$r['ITEM_CODE']),
        'label' => trim((string)$r['ITEM_CODE']) . ' - ' . trim((string)$r['DESCR']),
    ], multiRec(
        "SELECT A.ITEM_CODE, B.DESCR
           FROM BCS_SITE_ITEMS A JOIN BCS_ITEM B ON B.ITEM_CODE = A.ITEM_CODE
          WHERE A.STATUS = 'A' AND B.STATUS = 'A' AND A.SITE_CODE = :p_site
            AND EXISTS (SELECT 1 FROM BCS_SITE_ITEMS T WHERE T.ITEM_CODE = A.ITEM_CODE AND T.SITE_CODE = :p_to)
          ORDER BY B.DESCR",
        [':p_site' => $site, ':p_to' => $siteTo]
    ) ?: []);
}

/** The item at the site from: [unit, approved location]; stops when it isn't an item of both sites. */
function eppStfSiteItem(string $site, string $siteTo, string $item): array
{
    $r = multiRec(
        "SELECT A.UNIT, A.LOC_CODE_APRV FROM BCS_SITE_ITEMS A
          WHERE A.ITEM_CODE = :p_item AND A.SITE_CODE = :p_site
            AND EXISTS (SELECT 1 FROM BCS_SITE_ITEMS T WHERE T.ITEM_CODE = A.ITEM_CODE AND T.SITE_CODE = :p_to)",
        [':p_item' => $item, ':p_site' => $site, ':p_to' => $siteTo]
    );
    if (!$r) {
        apiResponse(false, "{$item} isn't an item of both {$site} and {$siteTo}.", null, 400);
    }
    return [trim((string)$r[0]['UNIT']), trim((string)$r[0]['LOC_CODE_APRV'])];
}

/** Runs alloct_stock_bal ('alloc') or dealloct_stock_bal ('dealloc') for each line; stops on its error codes. */
function eppStfAlloc(string $kind, string $id, string $site, string $dateIso): void
{
    $num = fn($b) => eppItemNumSql($b);
    $fn = $kind === 'alloc' ? 'alloct_stock_bal' : 'dealloct_stock_bal';
    $what = $kind === 'alloc' ? 'allocate' : 'release';
    foreach (eppStfRawLines($id) as $l) {
        $item = trim((string)$l['ITEM_CODE']);
        $lot = trim((string)$l['LOT_NO']);
        $bin = trim((string)$l['BIN_NO']);
        $res = eppPurPlsql(
            "BEGIN :o_k := TO_CHAR(store_bin_proc.{$fn}(TO_DATE(:p_date, 'YYYY-MM-DD'), :p_item, :p_site, :p_lot, :p_bin,
                 {$num(':p_qty')}, :p_loc, :p_id, '" . EPP_STF_REF . "')); END;",
            [':p_date' => $dateIso, ':p_item' => $item, ':p_site' => $site, ':p_lot' => $lot, ':p_bin' => $bin,
             ':p_qty' => eppPoNumText($l['QTY']), ':p_loc' => trim((string)$l['LOC_CODE']) ?: null, ':p_id' => $id],
            [':o_k']
        );
        $k = trim((string)$res[':o_k']);
        if ($k === '-1') {
            eppAdiFail("Unable to {$what} the stock of {$item} (lot {$lot}, bin {$bin}).");
        }
        if ($k === '-8' || $k === '-9') {
            eppAdiFail("The allocated stock of {$item} (lot {$lot}, bin {$bin}) would go negative.");
        }
    }
}

/** Stops unless the task may be decided now: pending, from the transfer's site. */
function eppStfCheckDecide(string $id): void
{
    $a = eppStfRow($id);
    if (!$a) {
        apiResponse(false, "This transfer no longer exists.", null, 404);
    }
    if ($a['STATUS'] !== 'T') {
        $what = EPP_ADI_STATUS[$a['STATUS']] ?? $a['STATUS'];
        apiResponse(false, "This transfer is {$what}, not pending authorization.", null, 409);
    }
    $site = trim((string)$a['SITE_CODE_FROM']);
    if ($site !== eppTaskSite()) {
        apiResponse(false, "This transfer is from {$site}. Please choose that company to authorize it.", null, 400);
    }
}

/** One bcs_gentran.manual_gentran posting ('C' credit / 'D' debit), as the old page's call; stops when it fails. */
function eppStfGentran(array $ctx, string $site, string $acct, string $cctr, float $amount, string $dc): void
{
    $num = fn($b) => eppItemNumSql($b);
    $res = eppPurPlsql(
        "DECLARE l_trace VARCHAR2(20); l_res NUMBER;
         BEGIN
             bcs_gentran.manual_gentran(:p_ref, :p_id, TO_DATE(:p_date, 'YYYY-MM-DD'), :p_site, NULL, :p_yr, :p_prd, NULL, NULL,
                                        :p_curr, NULL, :p_narr, :p_user, :p_acct, :p_cctr, {$num(':p_amt')}, :p_dc, 'Y',
                                        l_trace, l_res);
             :o_res := TO_CHAR(l_res);
         END;",
        [
            ':p_ref' => EPP_STF_REF, ':p_id' => $ctx['id'], ':p_date' => $ctx['date'], ':p_site' => $site,
            ':p_yr' => $ctx['year'], ':p_prd' => $ctx['prd'], ':p_curr' => $ctx['curr'], ':p_narr' => $ctx['narr'],
            ':p_user' => $ctx['user'], ':p_acct' => $acct, ':p_cctr' => $cctr === '' ? null : $cctr,
            ':p_amt' => number_format($amount, 2, '.', ''), ':p_dc' => $dc,
        ],
        [':o_res']
    );
    if (trim((string)$res[':o_res']) === '-1') {
        eppAdiFail("Unable to post account {$acct} for {$site}.");
    }
}

/** An item's transfer account / cost centre at a site (its item series' ACCT_CODE_TRF); stops when there is none. */
function eppStfTrfAcct(string $item, string $site): array
{
    $r = multiRec(
        "SELECT MAX(I.ACCT_CODE_TRF) AS ACCT, MAX(I.CCTR_CODE_TRF) AS CCTR
           FROM BCS_ITEMSER I JOIN BCS_SITE_ITEMS S ON S.ITEM_SER = I.ITEM_SER
          WHERE S.ITEM_CODE = :p_item AND S.SITE_CODE = :p_site",
        [':p_item' => $item, ':p_site' => $site]
    );
    $acct = trim((string)($r[0]['ACCT'] ?? ''));
    if ($acct === '') {
        eppAdiFail("{$item}'s item series at {$site} has no transfer account (ACCT_CODE_TRF).");
    }
    return [$acct, trim((string)($r[0]['CCTR'] ?? ''))];
}

/**
 * The "stock_transfer" task was decided (as the old page). Reject ('X'): the allocation is released, back to New.
 * Authorize ('C'): the stock is issued at the site from and received at the site to (the bin to, the item's approved
 * location there), the accounts are posted and it is confirmed. Runs inside the caller's transaction.
 */
function eppStfDecided(string $id, string $decision, string $empCode): void
{
    $a = eppStfRow($id);
    $from = trim((string)$a['SITE_CODE_FROM']);
    $to = trim((string)$a['SITE_CODE_TO']);
    $date = (string)$a['DT_ISO'];
    $b = [':p_id' => $id];
    if ($decision !== 'C') {
        eppStfAlloc('dealloc', $id, $from, $date);
        eppTaskExec("UPDATE BCS_STOCK_TRANSFER SET CONFIRMED = 'N' WHERE TRAN_ID = :p_id", $b);
        return;
    }
    if (trim((string)$a['ACCT_CODE_FROM']) === '' || trim((string)$a['ACCT_CODE_TO']) === '') {
        eppAdiFail("This transfer has no payment / receipt account. Please check Stock Transfer Control for {$from} → {$to}.");
    }
    $num = fn($x) => eppItemNumSql($x);
    $user = mb_substr(mb_strtoupper($empCode), 0, 10);

    $lines = eppStfRawLines($id);
    $amounts = [];
    foreach ($lines as $i => $l) {
        $item = trim((string)$l['ITEM_CODE']);
        $lot = trim((string)$l['LOT_NO']);
        $bin = trim((string)$l['BIN_NO']);
        $binTo = trim((string)$l['BIN_NO_TO']);
        $qty = eppPoNumText($l['QTY']);
        $rate = eppPoNumText($l['RATE']) ?: '0';
        $loc = trim((string)$l['LOC_CODE']);

        $res = eppPurPlsql(
            "BEGIN :o_k := TO_CHAR(store_bin_proc.upd_stock_bal(TO_DATE(:p_date, 'YYYY-MM-DD'), :p_item, :p_site, :p_lot, :p_bin,
                 {$num(':p_qty')}, :p_loc, '" . EPP_STF_REF . "', :p_id, TO_DATE(:p_date, 'YYYY-MM-DD'))); END;",
            [':p_date' => $date, ':p_item' => $item, ':p_site' => $from, ':p_lot' => $lot, ':p_bin' => $bin, ':p_qty' => $qty,
             ':p_loc' => $loc ?: null, ':p_id' => $id],
            [':o_k']
        );
        $k = trim((string)$res[':o_k']);
        if ($k === '-1') {
            eppAdiFail("Unable to issue the stock of {$item} (lot {$lot}, bin {$bin}) at {$from}.");
        }
        if ($k === '-8' || $k === '-9') {
            eppAdiFail("The stock of {$item} (lot {$lot}, bin {$bin}) at {$from} would go negative.");
        }

        // The lot's dates (its latest balance row at the site from), and the item's approved location at the site to.
        $det = multiRec(
            "SELECT * FROM (
                SELECT TO_CHAR(MFG_DATE, 'YYYY-MM-DD') AS MFG, TO_CHAR(EXP_DATE, 'YYYY-MM-DD') AS EXP
                  FROM BCS_STOCK_BALANCE
                 WHERE ITEM_CODE = :p_item AND LOT_NO = :p_lot AND SITE_CODE = :p_site AND NVL(LOC_CODE, '#') = NVL(:p_loc, '#')
                   AND NVL(BIN_NO, 'NA') = :p_bin
                 ORDER BY ASON_DATE DESC)
              WHERE ROWNUM = 1",
            [':p_item' => $item, ':p_lot' => $lot, ':p_site' => $from, ':p_loc' => $loc ?: null, ':p_bin' => $bin]
        )[0] ?? [];
        $toLoc = multiRec(
            "SELECT LOC_CODE_APRV FROM BCS_SITE_ITEMS WHERE ITEM_CODE = :p_item AND SITE_CODE = :p_site",
            [':p_item' => $item, ':p_site' => $to]
        );
        $locTo = trim((string)($toLoc[0]['LOC_CODE_APRV'] ?? '')) ?: $loc;
        $res = eppPurPlsql(
            "BEGIN :o_k := TO_CHAR(store_bin_proc.upd_stock_bal_recp(TO_DATE(:p_date, 'YYYY-MM-DD'), :p_item, :p_site, :p_lot,
                 :p_bin, {$num(':p_qty')}, :p_loc, '" . EPP_STF_REF . "', :p_id, {$num(':p_rate')},
                 TO_DATE(:p_mfg, 'YYYY-MM-DD'), TO_DATE(:p_exp, 'YYYY-MM-DD'))); END;",
            [':p_date' => $date, ':p_item' => $item, ':p_site' => $to, ':p_lot' => $lot, ':p_bin' => $binTo, ':p_qty' => $qty,
             ':p_loc' => $locTo ?: null, ':p_id' => $id, ':p_rate' => $rate,
             ':p_mfg' => ($det['MFG'] ?? '') === '' ? null : $det['MFG'], ':p_exp' => ($det['EXP'] ?? '') === '' ? null : $det['EXP']],
            [':o_k']
        );
        $k = trim((string)$res[':o_k']);
        if ($k === '-1') {
            eppAdiFail("Unable to receive the stock of {$item} (lot {$lot}, bin {$binTo}) at {$to}.");
        }
        if ($k === '-8' || $k === '-9') {
            eppAdiFail("The stock of {$item} (lot {$lot}, bin {$binTo}) at {$to} would go negative.");
        }
        $amounts[$i] = round((float)$qty * (float)$rate, 2);
    }

    $total = array_sum($amounts);
    if ($total > 0) {
        [$yr] = eppAdiYear();
        $cur = multiRec(
            "SELECT F.CURR_CODE FROM BCS_SITE S JOIN BCS_FINENT F ON F.FIN_ENTITY = S.FIN_ENTITY WHERE S.SITE_CODE = :p_site",
            [':p_site' => $from]
        );
        $ctx = [
            'id' => $id, 'date' => $date, 'year' => $yr, 'prd' => str_replace('-', '', substr($date, 0, 7)),
            'curr' => trim((string)($cur[0]['CURR_CODE'] ?? '')) ?: null,
            'narr' => mb_substr(trim((string)$a['REMARKS']), 0, 100), 'user' => $user,
        ];
        // Site from: each line out of its transfer account; the total into the payment account.
        foreach ($lines as $i => $l) {
            if ($amounts[$i] > 0) {
                [$acct, $cctr] = eppStfTrfAcct(trim((string)$l['ITEM_CODE']), $from);
                eppStfGentran($ctx, $from, $acct, $cctr, $amounts[$i], 'C');
            }
        }
        eppStfGentran($ctx, $from, trim((string)$a['ACCT_CODE_FROM']), trim((string)$a['CCTR_CODE_FROM']), $total, 'D');
        // Site to: the total out of the receipt account; each line into its transfer account.
        eppStfGentran($ctx, $to, trim((string)$a['ACCT_CODE_TO']), trim((string)$a['CCTR_CODE_TO']), $total, 'C');
        foreach ($lines as $i => $l) {
            if ($amounts[$i] > 0) {
                [$acct, $cctr] = eppStfTrfAcct(trim((string)$l['ITEM_CODE']), $to);
                eppStfGentran($ctx, $to, $acct, $cctr, $amounts[$i], 'D');
            }
        }
    }
    $b = [':p_id' => $id, ':p_by' => $user];
    eppTaskExec(
        "UPDATE BCS_STOCK_TRANSFER SET CONFIRMED = 'Y', EMP_CODE_APRV = :p_by, CONF_DATE = SYSDATE WHERE TRAN_ID = :p_id",
        $b
    );
}
