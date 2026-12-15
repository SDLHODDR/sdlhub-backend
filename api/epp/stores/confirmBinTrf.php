<?php
/*
 * Stock Bin Transfer: Confirm posts every saved move of the site (as the old page, all letters): the quantity is
 * allocated and issued from the old bin (alloct_stock_bal + upd_stock_bal) and received into the new bin
 * (upd_stock_bal_recp, at the old bin's rate and dates), all 'XFRX' with the move's ID, at the item's approved
 * location, today; the move becomes A. Any failure rolls everything back.
 * Request:  POST { letter }   (the letter shown, for the response)
 * Response: getBinTrf.php's data for the letter.
 */

require_once __DIR__ . "/binTrfCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppBntAccess($empCode, true);
    $site = eppAdiSite();
    $letter = eppBntLetter($data['letter'] ?? '');
    $today = date('Y-m-d');

    // Locks the site's saved moves: a second Confirm waits, then finds them confirmed.
    $lock = [':p_site' => $site];
    eppTaskExec("UPDATE BCS_STOCK_BIN_TRANSFER SET STATUS = STATUS WHERE SITE_CODE = :p_site AND STATUS = 'N'", $lock);
    $moves = multiRec(
        "SELECT T.ID, T.ITEM_CODE, T.LOT_NO, T.BIN_NO, T.BIN_NO_NEW,
                TO_CHAR(T.BALANCE_NEW, 'TM9', 'NLS_NUMERIC_CHARACTERS=''.,''') AS QTY, S.LOC_CODE_APRV
           FROM BCS_STOCK_BIN_TRANSFER T
           LEFT JOIN BCS_SITE_ITEMS S ON S.ITEM_CODE = T.ITEM_CODE AND S.SITE_CODE = T.SITE_CODE
          WHERE T.SITE_CODE = :p_site AND T.STATUS = 'N'
          ORDER BY T.ID",
        [':p_site' => $site]
    ) ?: [];
    if (!$moves) {
        apiResponse(false, "There are no saved moves to confirm. Please save them first.", null, 400);
    }

    $num = fn($b) => eppItemNumSql($b);
    $d = "TO_DATE(:p_date, 'YYYY-MM-DD')";
    $ref = EPP_BNT_REF;
    foreach ($moves as $m) {
        $item = trim((string)$m['ITEM_CODE']);
        $lot = trim((string)$m['LOT_NO']);
        $bin = trim((string)$m['BIN_NO']);
        $to = trim((string)$m['BIN_NO_NEW']);
        $loc = trim((string)$m['LOC_CODE_APRV']);
        $qty = eppPoNumText($m['QTY']);
        $what = "move {$qty} of {$item} (lot {$lot}) from bin {$bin} to {$to}";
        if ((float)$qty <= 0) {
            eppAdiFail("Unable to {$what}: the quantity isn't above 0.");
        }
        $b = [
            ':p_date' => $today, ':p_item' => $item, ':p_site' => $site, ':p_lot' => $lot, ':p_bin' => $bin,
            ':p_qty' => $qty, ':p_loc' => $loc === '' ? null : $loc, ':p_id' => (string)$m['ID'],
        ];
        // The old bin's rate and dates go with the stock.
        $det = multiRec(
            "SELECT * FROM (
                SELECT TO_CHAR(RATE, 'TM9', 'NLS_NUMERIC_CHARACTERS=''.,''') AS RATE,
                       TO_CHAR(MFG_DATE, 'YYYY-MM-DD') AS MFG, TO_CHAR(EXP_DATE, 'YYYY-MM-DD') AS EXP
                  FROM BCS_STOCK_BALANCE
                 WHERE ITEM_CODE = :p_item AND LOT_NO = :p_lot AND SITE_CODE = :p_site AND NVL(LOC_CODE, '#') = NVL(:p_loc, '#')
                   AND NVL(BIN_NO, 'NA') = :p_bin
                 ORDER BY ASON_DATE DESC)
              WHERE ROWNUM = 1",
            [':p_item' => $item, ':p_lot' => $lot, ':p_site' => $site, ':p_loc' => $b[':p_loc'], ':p_bin' => $bin]
        )[0] ?? [];

        eppBntStock(
            "store_bin_proc.alloct_stock_bal({$d}, :p_item, :p_site, :p_lot, :p_bin, {$num(':p_qty')}, :p_loc, :p_id, '{$ref}')",
            $b,
            "allocate {$qty} of {$item} (lot {$lot}, bin {$bin})"
        );
        eppBntStock(
            "store_bin_proc.upd_stock_bal({$d}, :p_item, :p_site, :p_lot, :p_bin, {$num(':p_qty')}, :p_loc, '{$ref}', :p_id, {$d})",
            $b,
            "issue {$qty} of {$item} (lot {$lot}) from bin {$bin}"
        );
        $r = $b;
        $r[':p_bin'] = $to;
        $r += [
            ':p_rate' => eppPoNumText($det['RATE'] ?? '') ?: '0',
            ':p_mfg'  => ($det['MFG'] ?? '') === '' ? null : $det['MFG'],
            ':p_exp'  => ($det['EXP'] ?? '') === '' ? null : $det['EXP'],
        ];
        eppBntStock(
            "store_bin_proc.upd_stock_bal_recp({$d}, :p_item, :p_site, :p_lot, :p_bin, {$num(':p_qty')}, :p_loc, '{$ref}', :p_id,
                {$num(':p_rate')}, TO_DATE(:p_mfg, 'YYYY-MM-DD'), TO_DATE(:p_exp, 'YYYY-MM-DD'))",
            $r,
            "receive {$qty} of {$item} (lot {$lot}) into bin {$to}"
        );
        $u = [':p_id' => (string)$m['ID']];
        eppTaskExec("UPDATE BCS_STOCK_BIN_TRANSFER SET STATUS = 'A', CHG_ON = SYSDATE WHERE ID = :p_id", $u);
    }
    oci_commit($sql___func___con);

    apiResponse(true, count($moves) . " move(s) confirmed.", [
        'canEdit' => true,
        'letters' => eppBntLetters($site),
        'bins'    => eppBntBins(),
        'pending' => eppBntPendingCount($site),
        'rows'    => $letter !== '' ? eppBntGrid($site, $letter) : [],
    ]);
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("confirmBinTrf: " . $e->getMessage());
    apiResponse(false, "Unable to confirm the bin transfer. Please try again.", null, 500);
}
