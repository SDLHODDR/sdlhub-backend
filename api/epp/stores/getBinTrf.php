<?php
/*
 * Stock Bin Transfer: the picker and a letter's grid.
 * Request:  GET [?letter=<first letter of the item description>]
 * Response: { canEdit, letters: [{value, label}], bins: [{value, label}], pending (the site's saved moves),
 *             rows: [{ itemCode, descr, unit, lot, bin, balance, newBin, qty }] }
 */

require_once __DIR__ . "/binTrfCommon.php";

try {
    $access = eppBntAccess($empCode);
    $site = eppAdiSite();
    $letter = eppBntLetter($_GET['letter'] ?? '');

    apiResponse(true, "OK", [
        'canEdit' => $access === 'edit',
        'letters' => eppBntLetters($site),
        'bins'    => eppBntBins(),
        'pending' => eppBntPendingCount($site),
        'rows'    => $letter !== '' ? eppBntGrid($site, $letter) : [],
    ]);
} catch (Throwable $e) {
    error_log("getBinTrf: " . $e->getMessage());
    apiResponse(false, "Unable to load the stock bin transfer. Please try again.", null, 500);
}
