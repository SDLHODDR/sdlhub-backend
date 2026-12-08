<?php
/*
 * Bin-Bin Transfer: the bins, and the volumes now in a bin.
 * Request:  GET [?bin=<bin from>]
 * Response: { site, fromBins: [{value, label, count}], toBins: [{value, label}], bin,
 *             rows: [{id, fileName, fileNo, openDate, closeDate, retDate, empCode, empName}] }
 */

require_once __DIR__ . "/fileBinCommon.php";

$site = eppFbnSite();
$bin = trim((string)($_GET['bin'] ?? ''));
if (mb_strlen($bin) > 100) {
    apiResponse(false, "Please select a bin from the list.", null, 400, ['binFrom' => "Please select a bin from the list."]);
}

try {
    apiResponse(true, "OK", [
        'site'     => $site,
        'fromBins' => eppFbnFromBins($site),
        'toBins'   => eppFbnToBins($site),
        'bin'      => $bin,
        'rows'     => $bin === '' ? [] : eppFbnRows($site, $bin),
    ]);
} catch (Throwable $e) {
    error_log("getFileBinTransfer: " . $e->getMessage());
    apiResponse(false, "Unable to load the bins. Please try again.", null, 500);
}
