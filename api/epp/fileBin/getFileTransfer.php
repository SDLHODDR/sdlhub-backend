<?php
/*
 * File-Associate Transfer: the picks and the associate files that can be moved.
 * Request:  GET [?site=&file=&det=]
 * Response: { sites, site, files, file, targets, det,
 *             rows: [{ id, fileName, fileNo, openDate, closeDate, retDate, binNo, empCode, empName }] }
 */

require_once __DIR__ . "/fileTransferCommon.php";

try {
    apiResponse(true, "OK", eppFtrData(
        $empCode,
        trim((string)($_GET['site'] ?? '')),
        trim((string)($_GET['file'] ?? '')),
        trim((string)($_GET['det'] ?? ''))
    ));
} catch (Throwable $e) {
    error_log("getFileTransfer: " . $e->getMessage());
    apiResponse(false, "Unable to load the files. Please try again.", null, 500);
}
