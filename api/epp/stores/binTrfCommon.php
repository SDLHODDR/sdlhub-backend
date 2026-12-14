<?php
/*
 * EPP > Stores > Transaction > Stock Bin Transfer (old stock_bin_transfer.php / stock_transfer_sv.php saveStkBinData,
 * confData): moves stock of a lot from one bin to another at the item's approved location.
 *
 *   BCS_STOCK_BIN_TRANSFER  one move: ID (trigger), ASON_DATE (when saved), SITE_CODE, ITEM_CODE, LOT_NO, BIN_NO (from),
 *                           BALANCE (the bin's stock then), BIN_NO_NEW (to, a BCS_STOCK_BIN bin), BALANCE_NEW (the
 *                           quantity moved), STATUS N saved / A confirmed, CHG_ON / CHG_BY.
 *
 * Flow, as the old page: pick the first letter of the item description; every active item of the site's sellable item
 * series starting with it is listed with its lots / bins with stock today. Enter the new bin and quantity to move,
 * Save (the item's saved moves are replaced). Confirm posts every saved move of the site: the quantity is allocated
 * and issued from the old bin and received into the new one (alloct_stock_bal + upd_stock_bal + upd_stock_bal_recp,
 * 'XFRX', at the old bin's rate and dates), and the move becomes A.
 *
 * Not carried over from the old page:
 * - the quantity is checked on the server (above 0, up to 3 decimals, up to the bin's stock, a known bin other than
 *   the one it is in); the old save could put a quantity against the wrong bin of a lot;
 * - Confirm took today's saved moves of every site, and ignored the stock calls' results; it now takes the chosen
 *   site's saved moves (of any day, as Save keeps one set per item) and stops on any failure, changing nothing;
 * - an item's saved moves from an earlier day show (the old page only showed today's, though Save replaced them).
 */

require_once __DIR__ . "/adjIssueCommon.php"; // eppAdi* (site, lots, fail, qty), eppAdrBins, eppPurPlsql, eppItemAccess

const EPP_BNT_PROC = 'stock_bin_transfer.php';
const EPP_BNT_SCREEN = 'Stock Bin Transfer';
const EPP_BNT_REF = 'XFRX';

function eppBntAccess(string $empCode, bool $needEdit = false): string
{
    return eppItemAccess($empCode, EPP_BNT_PROC, EPP_BNT_SCREEN, null, $needEdit);
}

/** The FROM / WHERE of the site's active items of its sellable item series (binds :p_site). */
const EPP_BNT_ITEMS_SQL = "FROM BCS_ITEM I
           JOIN BCS_SITE_ITEMS S ON S.ITEM_CODE = I.ITEM_CODE
           JOIN BCS_SITE_ITEMSER R ON R.ITEM_SER = S.ITEM_SER AND R.SITE_CODE = S.SITE_CODE AND R.SELLABLE = 'Y'
          WHERE S.SITE_CODE = :p_site AND I.STATUS = 'A' AND S.STATUS = 'A'";

/** The first letters of those items' descriptions (the picker): [{value, label}]. */
function eppBntLetters(string $site): array
{
    return array_map(fn($r) => ['value' => (string)$r['L'], 'label' => $r['L'] . '....'], multiRec(
        "SELECT DISTINCT SUBSTR(I.DESCR, 1, 1) AS L " . EPP_BNT_ITEMS_SQL . " AND SUBSTR(I.DESCR, 1, 1) IS NOT NULL ORDER BY 1",
        [':p_site' => $site]
    ) ?: []);
}

/** A letter of the picker, or ''. */
function eppBntLetter($value): string
{
    $v = (string)$value;
    return mb_strlen($v) === 1 ? $v : '';
}

/** The items starting with the letter: [{ itemCode, descr, unit, loc }]. */
function eppBntItems(string $site, string $letter): array
{
    return array_map(fn($r) => [
        'itemCode' => trim((string)$r['ITEM_CODE']),
        'descr'    => eppAdiText($r['DESCR']),
        'unit'     => trim((string)$r['UNIT']),
        'loc'      => trim((string)$r['LOC_CODE_APRV']),
    ], multiRec(
        "SELECT I.ITEM_CODE, I.DESCR, S.UNIT, S.LOC_CODE_APRV " . EPP_BNT_ITEMS_SQL . " AND SUBSTR(I.DESCR, 1, 1) = :p_l
          ORDER BY I.DESCR, I.ITEM_CODE",
        [':p_site' => $site, ':p_l' => $letter]
    ) ?: []);
}

/** The site's saved (not confirmed) moves, by "item|lot|bin": [{ bin, qty }]; optionally of some items only. */
function eppBntSaved(string $site, ?array $items = null): array
{
    $b = [':p_site' => $site];
    $in = '';
    if ($items !== null) {
        if (!$items) {
            return [];
        }
        $names = [];
        foreach (array_values($items) as $i => $c) {
            $b[":p_i{$i}"] = $c;
            $names[] = ":p_i{$i}";
        }
        $in = ' AND ITEM_CODE IN (' . implode(', ', $names) . ')';
    }
    $saved = [];
    foreach (multiRec(
        "SELECT ITEM_CODE, LOT_NO, BIN_NO, BIN_NO_NEW, TO_CHAR(BALANCE_NEW, 'TM9', 'NLS_NUMERIC_CHARACTERS=''.,''') AS Q
           FROM BCS_STOCK_BIN_TRANSFER WHERE SITE_CODE = :p_site AND STATUS = 'N'{$in} ORDER BY ID",
        $b
    ) ?: [] as $r) {
        $saved[trim((string)$r['ITEM_CODE']) . '|' . trim((string)$r['LOT_NO']) . '|' . trim((string)$r['BIN_NO'])][] = [
            'bin' => trim((string)$r['BIN_NO_NEW']),
            'qty' => eppPoNumText($r['Q']),
        ];
    }
    return $saved;
}

/** The number of the site's saved moves (what Confirm posts). */
function eppBntPendingCount(string $site): int
{
    return (int)(multiRec(
        "SELECT COUNT(*) AS C FROM BCS_STOCK_BIN_TRANSFER WHERE SITE_CODE = :p_site AND STATUS = 'N'",
        [':p_site' => $site]
    )[0]['C'] ?? 0);
}

/**
 * The grid of a letter: every lot / bin with stock today of its items, with the saved move:
 * [{ itemCode, descr, unit, lot, bin, balance, newBin, qty }]. A saved move whose lot / bin has no stock now is listed
 * too (balance 0), so it can be cleared.
 */
function eppBntGrid(string $site, string $letter): array
{
    $items = eppBntItems($site, $letter);
    $saved = eppBntSaved($site, array_column($items, 'itemCode'));
    $today = date('Y-m-d');
    $rows = [];
    foreach ($items as $it) {
        $seen = [];
        $row = fn($lot, $bin, $bal) => [
            'itemCode' => $it['itemCode'], 'descr' => $it['descr'], 'unit' => $it['unit'],
            'lot' => $lot, 'bin' => $bin, 'balance' => $bal,
            'newBin' => $saved["{$it['itemCode']}|{$lot}|{$bin}"][0]['bin'] ?? '',
            'qty' => $saved["{$it['itemCode']}|{$lot}|{$bin}"][0]['qty'] ?? '',
        ];
        foreach (eppAdiItemLots($today, $it['itemCode'], $site, $it['loc']) as $l) {
            $seen["{$l['lot']}|{$l['bin']}"] = true;
            $rows[] = $row($l['lot'], $l['bin'], $l['balance']);
        }
        foreach (array_keys($saved) as $k) {
            [$item, $lot, $bin] = explode('|', $k, 3);
            if ($item === $it['itemCode'] && !isset($seen["{$lot}|{$bin}"])) {
                $rows[] = $row($lot, $bin, '0');
            }
        }
    }
    return $rows;
}

/** The stock bins a lot can move to: [{value, label}] (BCS_STOCK_BIN, "NA" = no bin). */
function eppBntBins(): array
{
    return eppAdrBins();
}

/** Runs one store_bin_proc stock call; stops (rolling back) on its error codes. */
function eppBntStock(string $call, array $binds, string $what): void
{
    $res = eppPurPlsql("BEGIN :o_k := TO_CHAR({$call}); END;", $binds, [':o_k']);
    $k = trim((string)$res[':o_k']);
    if ($k === '-1') {
        eppAdiFail("Unable to {$what}.");
    }
    if ($k === '-8' || $k === '-9') {
        eppAdiFail("The stock would go negative when trying to {$what}.");
    }
}
