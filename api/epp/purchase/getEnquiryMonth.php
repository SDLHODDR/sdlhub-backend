<?php
/*
 * Enquiry: the site's enquiries of a month (the list beside the picker).
 * Request:  GET ?month=YYYY-MM
 * Response: [{ enqNo, date, itemSer, validUpto, siteDlv, remarks, items, suppliers, status, statusText }]
 */

require_once __DIR__ . "/enquiryCommon.php";

try {
    eppEnqAccess($empCode);
    $m = trim((string)($_GET['month'] ?? ''));
    if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $m)) {
        apiResponse(false, "Invalid month.", null, 400);
    }
    $site = eppTaskSite();
    apiResponse(true, "OK", $site !== '' ? eppEnqMonth($site, $m) : []);
} catch (Throwable $e) {
    error_log("getEnquiryMonth: " . $e->getMessage());
    apiResponse(false, "Unable to load the enquiries. Please try again.", null, 500);
}
