<?php
/*
 * File Owner Transfer: the employees, and the associate files one of them holds.
 * Request:  GET [?emp=<employee from>]
 * Response: { site, fromEmps: [{value, label, count}], toEmps: [{value, label}], emp,
 *             rows: [{ id, fileNo, fileName, binNo, openDate, closeDate, moved }] }
 */

require_once __DIR__ . "/fileOwnerCommon.php";

$site = eppFowSite();

try {
    apiResponse(true, "OK", eppFowData($site, trim((string)($_GET['emp'] ?? ''))));
} catch (Throwable $e) {
    error_log("getFileOwnerTransfer: " . $e->getMessage());
    apiResponse(false, "Unable to load the files. Please try again.", null, 500);
}
