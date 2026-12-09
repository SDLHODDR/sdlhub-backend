<?php
/*
 * Enquiry: what can be added to a New enquiry.
 * Request:  GET ?enq=<ENQ_NO>&kind=indent   items of the open indents (not in the enquiry yet)
 *           GET ?enq=<ENQ_NO>&kind=item     the site's items of the item series (not in the enquiry yet)
 * Response: indent -> [{ itemCode, descr, reqDate, quantity, minQty, maxQty }]
 *           item   -> [{ value, label }]
 */

require_once __DIR__ . "/enquiryCommon.php";

try {
    eppEnqAccess($empCode, true);
    $enq = eppEnqEditable(mb_strtoupper(trim((string)($_GET['enq'] ?? ''))), eppEnqSite());
    $kind = (string)($_GET['kind'] ?? '');
    if ($kind === 'indent') {
        apiResponse(true, "OK", eppEnqIndentItems($enq));
    }
    if ($kind === 'item') {
        apiResponse(true, "OK", eppEnqSiteItems($enq));
    }
    apiResponse(false, "Invalid request.", null, 400);
} catch (Throwable $e) {
    error_log("getEnquiryPick: " . $e->getMessage());
    apiResponse(false, "Unable to load the items. Please try again.", null, 500);
}
