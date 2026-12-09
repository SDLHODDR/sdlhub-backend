<?php
/*
 * Discard - Empty File: the owners, and one owner's associate files of a type.
 * Request:  GET [?type=file|bin|retention&emp=]
 * Response: { site, owners: [{value, label, count}], type, emp,
 *             rows: [{ id, binNo, fileName, fileNo, openDate, closeDate, retDate, empName }] }
 */

require_once __DIR__ . "/fileDiscardCommon.php";

$site = eppFdsSite();

try {
    apiResponse(true, "OK", eppFdsData($site, trim((string)($_GET['type'] ?? '')), trim((string)($_GET['emp'] ?? ''))));
} catch (Throwable $e) {
    error_log("getFileDiscard: " . $e->getMessage());
    apiResponse(false, "Unable to load the files. Please try again.", null, 500);
}
