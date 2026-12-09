<?php
/*
 * File-Bin Transfer: the picks, the site's open bins and the closed files waiting for a bin.
 * Request:  GET [?site=&dept=&emp=]   (department / employee optional: all)
 * Response: { sites, site, depts, dept, emps, emp, bins, defaultBin,
 *             rows: [{ id, fileNo, fileName, openDate, closeDate, retDate, empCode, empName, remarks }] }
 */

require_once __DIR__ . "/fileCloseCommon.php";

try {
    apiResponse(true, "OK", eppFclData(
        $empCode,
        trim((string)($_GET['site'] ?? '')),
        trim((string)($_GET['dept'] ?? '')),
        trim((string)($_GET['emp'] ?? ''))
    ));
} catch (Throwable $e) {
    error_log("getFileClose: " . $e->getMessage());
    apiResponse(false, "Unable to load the files. Please try again.", null, 500);
}
