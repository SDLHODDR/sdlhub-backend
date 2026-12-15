<?php
/*
 * Stock of a lot over its bins, for transactions whose lines don't keep a bin (Material Gatepass, Dis-Integration):
 * sending takes the bins with free stock, authorizing / rejecting the bins where the lot is allocated.
 */

require_once __DIR__ . "/adjIssueCommon.php"; // eppAdiProcList, eppAdiFail; with poCommon: eppPoNumText, eppPurPlsql

/** A number column as text with a point. */
function eppLotNumSql(string $col): string
{
    return "TO_CHAR({$col}, 'TM9', 'NLS_NUMERIC_CHARACTERS=''.,''')";
}

/** A lot's free stock per bin at the location on the date: bin => quantity. */
function eppLotFreeBins(string $site, string $item, string $lot, string $loc, string $dateIso): array
{
    $b = [':p_date' => $dateIso, ':p_item' => $item, ':p_lot' => $lot, ':p_site' => $site, ':p_loc' => $loc];
    $out = [];
    foreach (eppAdiProcList("store_bin_proc.get_item_lotbins(TO_DATE(:p_date, 'YYYY-MM-DD'), :p_item, :p_lot, :p_site, :p_loc)", $b) as $bin) {
        $r = multiRec(
            "SELECT " . eppLotNumSql("store_bin_proc.get_bin_stock(TO_DATE(:p_date, 'YYYY-MM-DD'), :p_item, :p_site, :p_lot, :p_bin, :p_loc)") . " AS B FROM DUAL",
            $b + [':p_bin' => $bin]
        );
        $out[$bin] = (float)eppPoNumText($r[0]['B'] ?? '');
    }
    return $out;
}

/** A lot's allocated quantity per bin at the location, from each bin's latest row up to the date: bin => quantity. */
function eppLotAllocBins(string $site, string $item, string $lot, string $loc, string $dateIso): array
{
    $out = [];
    foreach (multiRec(
        "SELECT BIN_NO, " . eppLotNumSql('NVL(ALLOC_QTY, 0)') . " AS ALC
           FROM (SELECT B.BIN_NO, B.ALLOC_QTY, ROW_NUMBER() OVER (PARTITION BY B.BIN_NO ORDER BY B.ASON_DATE DESC, B.ID DESC NULLS LAST) AS RN
                   FROM BCS_STOCK_BALANCE B
                  WHERE B.SITE_CODE = :p_site AND B.ITEM_CODE = :p_item AND B.LOT_NO = :p_lot AND B.LOC_CODE = :p_loc
                    AND B.ASON_DATE < TO_DATE(:p_date, 'YYYY-MM-DD') + 1)
          WHERE RN = 1",
        [':p_site' => $site, ':p_item' => $item, ':p_lot' => $lot, ':p_loc' => $loc, ':p_date' => $dateIso]
    ) ?: [] as $r) {
        $out[trim((string)$r['BIN_NO'])] = (float)eppPoNumText($r['ALC']);
    }
    return $out;
}

/** Shares a quantity over bins: one bin that has it all if there is one, else the fullest first. Null when they haven't enough. */
function eppLotShare(float $qty, array $bins): ?array
{
    $bins = array_filter($bins, fn($q) => $q > 0.0005);
    arsort($bins);
    foreach (array_reverse($bins, true) as $bin => $have) {
        if ($have + 0.0005 >= $qty) {
            return [(string)$bin => $qty]; // the smallest that is enough
        }
    }
    $out = [];
    foreach ($bins as $bin => $have) {
        $take = round(min($qty, $have), 3);
        $out[(string)$bin] = $take;
        $qty = round($qty - $take, 3);
        if ($qty <= 0) {
            return $out;
        }
    }
    return null;
}

/**
 * A stock call for a lot's quantity at a location, shared over its bins: 'alloc' (alloct_stock_bal, on sending), 'dealloc'
 * (dealloct_stock_bal, on rejecting) or 'issue' (upd_stock_bal, on authorizing), under reference $ref and number $id.
 * Returns the bins used: bin => quantity. Stops on failure.
 */
function eppLotStock(string $kind, string $ref, string $id, string $site, string $item, string $lot, string $loc, float $qty, string $dateIso): array
{
    $q = eppItemNumSql(':p_qty');
    $d = "TO_DATE(:p_date, 'YYYY-MM-DD')";
    $call = [
        'alloc'   => "store_bin_proc.alloct_stock_bal({$d}, :p_item, :p_site, :p_lot, :p_bin, {$q}, :p_loc, :p_id, :p_ref)",
        'dealloc' => "store_bin_proc.dealloct_stock_bal({$d}, :p_item, :p_site, :p_lot, :p_bin, {$q}, :p_loc, :p_id, :p_ref)",
        'issue'   => "store_bin_proc.upd_stock_bal({$d}, :p_item, :p_site, :p_lot, :p_bin, {$q}, :p_loc, :p_ref, :p_id, {$d})",
    ][$kind];
    $what = ['alloc' => 'allocate', 'dealloc' => 'release', 'issue' => 'issue'][$kind];
    $bins = $kind === 'alloc' ? eppLotFreeBins($site, $item, $lot, $loc, $dateIso) : eppLotAllocBins($site, $item, $lot, $loc, $dateIso);
    $share = eppLotShare($qty, $bins);
    if ($share === null) {
        eppAdiFail($kind === 'alloc'
            ? "{$item}, lot {$lot}: there isn't enough free stock at location {$loc}."
            : "{$item}, lot {$lot}: its allocated stock at location {$loc} wasn't found.");
    }
    foreach ($share as $bin => $part) {
        $res = eppPurPlsql("BEGIN :o_k := TO_CHAR({$call}); END;", [
            ':p_date' => $dateIso, ':p_item' => $item, ':p_site' => $site, ':p_lot' => $lot, ':p_bin' => (string)$bin,
            ':p_qty' => number_format($part, 3, '.', ''), ':p_loc' => $loc, ':p_id' => $id, ':p_ref' => $ref,
        ], [':o_k']);
        $k = trim((string)$res[':o_k']);
        if ($k === '-1') {
            eppAdiFail("Unable to {$what} the stock of {$item} (lot {$lot}, bin {$bin}).");
        }
        if ($k === '-8' || $k === '-9') {
            eppAdiFail("The stock of {$item} (lot {$lot}, bin {$bin}) would go negative.");
        }
    }
    return $share;
}
