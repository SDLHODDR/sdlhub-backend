<?php
/*
 * Stock Bin Transfer: Save a letter's moves (as the old page, each of its items' saved moves are replaced).
 * Request:  POST { letter, moves: [{ itemCode, lot, bin, newBin, qty }] }   (rows left blank are not sent)
 * Response: getBinTrf.php's data for the letter. Bad rows: 400 with errors { "item|lot|bin": message }.
 */

require_once __DIR__ . "/binTrfCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppBntAccess($empCode, true);
    $site = eppAdiSite();
    $letter = eppBntLetter($data['letter'] ?? '');
    if ($letter === '') {
        apiResponse(false, "Please pick the first letter of the items.", null, 400);
    }

    $grid = [];
    foreach (eppBntGrid($site, $letter) as $r) {
        $grid["{$r['itemCode']}|{$r['lot']}|{$r['bin']}"] = $r;
    }
    $bins = array_column(eppBntBins(), 'value');
    $bins = array_combine($bins, $bins);

    $errors = [];
    $moves = [];
    foreach ((array)($data['moves'] ?? []) as $m) {
        $item = trim((string)($m['itemCode'] ?? ''));
        $lot = trim((string)($m['lot'] ?? ''));
        $bin = trim((string)($m['bin'] ?? ''));
        $newBin = trim((string)($m['newBin'] ?? ''));
        $qty = eppAdiQty($m['qty'] ?? '');
        $k = "{$item}|{$lot}|{$bin}";
        $row = $grid[$k] ?? null;
        if (!$row) {
            $errors[$k] = "{$item} lot {$lot} bin {$bin} isn't listed for this letter any more. Please reload.";
            continue;
        }
        if ($newBin === '' && trim((string)($m['qty'] ?? '')) === '') {
            continue;
        }
        if ($newBin === '' || !isset($bins[$newBin])) {
            $errors[$k] = "Please select the new bin.";
        } elseif ($newBin === $bin) {
            $errors[$k] = "The new bin must be another bin.";
        } elseif ($qty === '') {
            $errors[$k] = "Please enter the quantity to move: above 0, up to 3 decimals.";
        } elseif ((float)$qty > (float)$row['balance'] + 0.0000001) {
            $errors[$k] = "Only " . $row['balance'] . " is in this bin.";
        }
        if (!isset($errors[$k])) {
            $moves[] = $row + ['to' => $newBin, 'move' => $qty];
        }
    }
    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }

    // Replace the saved moves of every item of the letter.
    foreach (array_unique(array_column($grid, 'itemCode')) as $item) {
        $b = [':p_site' => $site, ':p_item' => $item];
        eppTaskExec("DELETE FROM BCS_STOCK_BIN_TRANSFER WHERE SITE_CODE = :p_site AND ITEM_CODE = :p_item AND STATUS = 'N'", $b);
    }
    foreach ($moves as $mv) {
        $b = [
            ':p_site' => $site, ':p_item' => $mv['itemCode'], ':p_lot' => $mv['lot'], ':p_bin' => $mv['bin'],
            ':p_bal' => $mv['balance'], ':p_new' => $mv['to'], ':p_qty' => $mv['move'], ':p_emp' => $empCode,
        ];
        eppTaskExec(
            "INSERT INTO BCS_STOCK_BIN_TRANSFER (ID, ASON_DATE, SITE_CODE, ITEM_CODE, LOT_NO, BALANCE, BIN_NO, BALANCE_NEW,
                    BIN_NO_NEW, STATUS, CHG_ON, CHG_BY)
             VALUES (NULL, SYSDATE, :p_site, :p_item, :p_lot, " . eppItemNumSql(':p_bal') . ", :p_bin, " . eppItemNumSql(':p_qty') . ",
                    :p_new, 'N', SYSDATE, :p_emp)",
            $b
        );
    }
    oci_commit($sql___func___con);

    apiResponse(true, count($moves) ? count($moves) . " move(s) saved. Confirm to post them." : "Saved: no moves for this letter.", [
        'canEdit' => true,
        'letters' => eppBntLetters($site),
        'bins'    => eppBntBins(),
        'pending' => eppBntPendingCount($site),
        'rows'    => eppBntGrid($site, $letter),
    ]);
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("saveBinTrf: " . $e->getMessage());
    apiResponse(false, "Unable to save the bin transfer. Please try again.", null, 500);
}
