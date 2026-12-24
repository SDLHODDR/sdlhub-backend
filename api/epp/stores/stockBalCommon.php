<?php
/*
 * EPP > Stores > Transaction > Stock Balance (menu edit_stock_balance.php; old stock_balance.php / stock_balance_sv.php,
 * "Stock Balance Maintenance"): adds stock of an item's lot by hand (opening stock), straight into BCS_STOCK_BALANCE.
 *
 *   BCS_STOCK_BALANCE  the stock per day + item + site + lot + location + bin: ASON_DATE, BALANCE, ALLOC_QTY, ISSUE, RECEIPT,
 *                      RATE, MFG_DATE / EXP_DATE, ITEM_SER, ACCT_CODE, CCTR_CODE, SITE_CODE_MFG.
 *
 * Confirm, as the old page, works at once, with no authorization: the quantity is received into the lot
 * (store_bin_proc.upd_stock_bal_recp, 'M-STK' / 'MANUAL': added to what is there, not set as the balance) and the allocate
 * quantity, if any, allocated (alloct_stock_bal). No accounts are posted.
 *
 * Changed from the old page:
 * - a Bin No: the old page used the functions without bins (stores_proc), and its allocation call doesn't match that
 *   function any more; every stock row has a bin now;
 * - A/c Code, Cost Center and Manufacturing Site were asked for but not saved: now kept on the stock row;
 * - the item's current lots are listed, and everything is checked on the server too (date in the chosen year and not
 *   after today; the item, location, bin, account and cost centre from their lists);
 * - the item series are the site's (the old list had every series; others have no site items).
 */

require_once __DIR__ . "/adjIssueCommon.php"; // eppAdi* (site, year, dates, series, fail), eppAdrBins, eppPurPlsql, itemCommon

const EPP_SBL_PROC = 'edit_stock_balance.php';
const EPP_SBL_SCREEN = 'Stock Balance';
const EPP_SBL_REF = 'M-STK';
const EPP_SBL_ID = 'MANUAL';
const EPP_SBL_LOT_MAX = 15; // as the old page; the transactions' lot columns are this long

/** Stops unless the user has the screen (there is no task). */
function eppSblAccess(string $empCode): void
{
    eppItemAccess($empCode, EPP_SBL_PROC, EPP_SBL_SCREEN, null, true);
}

/** [{value, label}] from rows with V and D. */
function eppSblOpts(array $rows): array
{
    return array_map(fn($r) => [
        'value' => trim((string)$r['V']),
        'label' => trim((string)$r['V']) . ' - ' . trim((string)$r['D']),
    ], $rows);
}

function eppSblLocations(): array
{
    return eppSblOpts(multiRec("SELECT LOC_CODE AS V, DESCR AS D FROM BCS_LOCATION WHERE STATUS = 'A' ORDER BY DESCR") ?: []);
}

function eppSblAccounts(): array
{
    return eppSblOpts(multiRec("SELECT ACCT_CODE AS V, DESCR AS D FROM BCS_ACCOUNTS WHERE STATUS = 'A' ORDER BY ACCT_CODE") ?: []);
}

function eppSblSites(): array
{
    return eppSblOpts(multiRec("SELECT SITE_CODE AS V, NVL(DESCR, SH_DESCR) AS D FROM BCS_SITE WHERE STATUS = 'A' ORDER BY 2") ?: []);
}

/** The site's active items of a series: [{value, label, unit, loc (the approved location)}]. */
function eppSblItems(string $site, string $itemSer): array
{
    return array_map(fn($r) => [
        'value' => trim((string)$r['ITEM_CODE']),
        'label' => trim((string)$r['ITEM_CODE']) . ' - ' . trim((string)$r['DESCR']),
        'unit'  => trim((string)$r['UNIT']),
        'loc'   => trim((string)$r['LOC_CODE_APRV']),
    ], multiRec(
        "SELECT S.ITEM_CODE, I.DESCR, S.UNIT, S.LOC_CODE_APRV
           FROM BCS_SITE_ITEMS S JOIN BCS_ITEM I ON I.ITEM_CODE = S.ITEM_CODE
          WHERE S.SITE_CODE = :p_site AND S.ITEM_SER = :p_ser AND S.STATUS = 'A' AND I.STATUS = 'A'
            AND NVL(I.STOP_BUSINESS, 'N') = 'N'
          ORDER BY I.DESCR",
        [':p_site' => $site, ':p_ser' => $itemSer]
    ) ?: []);
}

/**
 * The item's lots and bins at a location, as their latest row up to the date, those with stock first:
 * [{ key, lot, bin, asOn, balance, allocated, rate, mfgDate, expDate }].
 */
function eppSblLots(string $site, string $item, string $loc, string $dateIso): array
{
    $n = fn($c) => "TO_CHAR({$c}, 'TM9', 'NLS_NUMERIC_CHARACTERS=''.,''')";
    return array_map(fn($r) => [
        'key'       => trim((string)$r['LOT_NO']) . '|' . trim((string)$r['BIN_NO']),
        'lot'       => trim((string)$r['LOT_NO']),
        'bin'       => trim((string)$r['BIN_NO']),
        'asOn'      => (string)$r['ASON'],
        'balance'   => eppPoNumText($r['BAL']) ?: '0',
        'allocated' => eppPoNumText($r['ALC']) ?: '0',
        'rate'      => eppPoNumText($r['RATE']) ?: '0',
        'mfgDate'   => (string)$r['MFG'],
        'expDate'   => (string)$r['EXP'],
    ], multiRec(
        "SELECT LOT_NO, BIN_NO, TO_CHAR(ASON_DATE, 'YYYY-MM-DD') AS ASON, {$n('BALANCE')} AS BAL, {$n('NVL(ALLOC_QTY, 0)')} AS ALC,
                {$n('RATE')} AS RATE, TO_CHAR(MFG_DATE, 'YYYY-MM-DD') AS MFG, TO_CHAR(EXP_DATE, 'YYYY-MM-DD') AS EXP
           FROM (SELECT B.LOT_NO, NVL(B.BIN_NO, 'NA') AS BIN_NO, B.ASON_DATE, B.BALANCE, B.ALLOC_QTY, B.RATE, B.MFG_DATE, B.EXP_DATE,
                        ROW_NUMBER() OVER (PARTITION BY B.LOT_NO, NVL(B.BIN_NO, 'NA') ORDER BY B.ASON_DATE DESC, B.ID DESC NULLS LAST) AS RN
                   FROM BCS_STOCK_BALANCE B
                  WHERE B.SITE_CODE = :p_site AND B.ITEM_CODE = :p_item AND B.LOC_CODE = :p_loc
                    AND B.ASON_DATE < TO_DATE(:p_date, 'YYYY-MM-DD') + 1)
          WHERE RN = 1
          ORDER BY CASE WHEN BALANCE > 0 THEN 0 ELSE 1 END, ASON_DATE DESC, LOT_NO, BIN_NO",
        [':p_site' => $site, ':p_item' => $item, ':p_loc' => $loc, ':p_date' => $dateIso]
    ) ?: []);
}

/**
 * The site's present stock of an item series on a date (the toggle's table): each lot / location / bin whose latest row up to
 * the date still has a balance or an allocation:
 * [{ key, itemCode, descr, unit, loc, lot, bin, asOn, balance, allocated, rate, value, mfgDate, expDate }].
 */
function eppSblStock(string $site, string $itemSer, string $dateIso): array
{
    $n = fn($c) => "TO_CHAR({$c}, 'TM9', 'NLS_NUMERIC_CHARACTERS=''.,''')";
    return array_map(fn($r) => [
        'key'       => implode('|', array_map('trim', [(string)$r['ITEM_CODE'], (string)$r['LOC_CODE'], (string)$r['LOT_NO'], (string)$r['BIN_NO']])),
        'itemCode'  => trim((string)$r['ITEM_CODE']),
        'descr'     => trim((string)$r['DESCR']),
        'unit'      => trim((string)$r['UNIT']),
        'loc'       => trim((string)$r['LOC_CODE']),
        'lot'       => trim((string)$r['LOT_NO']),
        'bin'       => trim((string)$r['BIN_NO']),
        'asOn'      => (string)$r['ASON'],
        'balance'   => (float)eppPoNumText($r['BAL']),
        'allocated' => (float)eppPoNumText($r['ALC']),
        'rate'      => eppPoNumText($r['RATE']) ?: '0',
        'value'     => (float)eppPoNumText($r['VAL']),
        'mfgDate'   => (string)$r['MFG'],
        'expDate'   => (string)$r['EXP'],
    ], multiRec(
        "SELECT X.ITEM_CODE, I.DESCR, X.UNIT, X.LOC_CODE, X.LOT_NO, X.BIN_NO, TO_CHAR(X.ASON_DATE, 'YYYY-MM-DD') AS ASON,
                {$n('NVL(X.BALANCE, 0)')} AS BAL, {$n('NVL(X.ALLOC_QTY, 0)')} AS ALC, {$n('NVL(X.RATE, 0)')} AS RATE,
                {$n('ROUND(NVL(X.BALANCE, 0) * NVL(X.RATE, 0), 2)')} AS VAL,
                TO_CHAR(X.MFG_DATE, 'YYYY-MM-DD') AS MFG, TO_CHAR(X.EXP_DATE, 'YYYY-MM-DD') AS EXP
           FROM (SELECT B.ITEM_CODE, S.UNIT, B.LOC_CODE, B.LOT_NO, NVL(B.BIN_NO, 'NA') AS BIN_NO, B.ASON_DATE, B.BALANCE,
                        B.ALLOC_QTY, B.RATE, B.MFG_DATE, B.EXP_DATE,
                        ROW_NUMBER() OVER (PARTITION BY B.ITEM_CODE, B.LOC_CODE, B.LOT_NO, NVL(B.BIN_NO, 'NA')
                                           ORDER BY B.ASON_DATE DESC, B.ID DESC NULLS LAST) AS RN
                   FROM BCS_STOCK_BALANCE B
                   JOIN BCS_SITE_ITEMS S ON S.ITEM_CODE = B.ITEM_CODE AND S.SITE_CODE = B.SITE_CODE
                  WHERE B.SITE_CODE = :p_site AND S.ITEM_SER = :p_ser
                    AND B.ASON_DATE < TO_DATE(:p_date, 'YYYY-MM-DD') + 1) X
           JOIN BCS_ITEM I ON I.ITEM_CODE = X.ITEM_CODE
          WHERE X.RN = 1 AND (NVL(X.BALANCE, 0) <> 0 OR NVL(X.ALLOC_QTY, 0) <> 0)
          ORDER BY I.DESCR, X.ITEM_CODE, X.LOC_CODE, X.LOT_NO, X.BIN_NO",
        [':p_site' => $site, ':p_ser' => $itemSer, ':p_date' => $dateIso]
    ) ?: []);
}
