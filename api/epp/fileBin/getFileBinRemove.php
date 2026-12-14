<?php
/*
 * EPP > Admin > Transaction > Remove BIN File (old file_bin_remove.php): the bins holding the
 * site's file volumes, and the volumes now in one bin.
 * Request:  GET [?bin=<bin no>]
 * Response: { site, bins: [{value, label, count}], bin,
 *             rows: [{id, fileName, fileNo, openDate, closeDate, retDate, empCode, empName}] }
 */

define('EPP_FBN_PROC', 'file_bin_remove.php');
define('EPP_FBN_SCREEN', 'Remove BIN File');
require_once __DIR__ . "/fileBinCommon.php";

$site = eppFbnSite();
$bin = trim((string)($_GET['bin'] ?? ''));
if (mb_strlen($bin) > 100) {
    apiResponse(false, "Please select a bin from the list.", null, 400, ['bin' => "Please select a bin from the list."]);
}

try {
    apiResponse(true, "OK", [
        'site' => $site,
        'bins' => eppFbnFromBins($site),
        'bin'  => $bin,
        'rows' => $bin === '' ? [] : eppFbnRows($site, $bin),
    ]);
} catch (Throwable $e) {
    error_log("getFileBinRemove: " . $e->getMessage());
    apiResponse(false, "Unable to load the bins. Please try again.", null, 500);
}
