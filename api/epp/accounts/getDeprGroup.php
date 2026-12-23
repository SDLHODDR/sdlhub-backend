<?php
/*
 * Accounts > Asset > Item Group (depreciation item groups).
 * Request:  GET [?id=<ID>]   { canEdit, list, sizes, itemGroups, methods, purposes, types[, group, rates] }
 */

require_once __DIR__ . "/deprGroupCommon.php";

try {
    $canEdit = eppDigAccess($empCode) === 'edit';
    apiResponse(true, "OK", eppDigLoad($canEdit, trim((string)($_GET['id'] ?? ''))));
} catch (Throwable $e) {
    error_log("getDeprGroup: " . $e->getMessage());
    apiResponse(false, "Unable to load the item groups. Please try again.", null, 500);
}
