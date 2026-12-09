<?php
/*
 * Enquiry: the pickers and one enquiry.
 * Request:  GET [?enq=<ENQ_NO>][&task=1]   (task=1: opened from its "enquiry" task)
 * Response: { canEdit, site, itemSers, dlvSites, enquiries, enquiry|null, items, suppliers }
 *   enquiry:   { enqNo, site, itemSer, itemSerName, validUpto, siteDlv, remarks, enqDate, createdBy, status, statusText }
 *   items:     [{ id, itemCode, descr, reqDate, quantity, unit, suppCount }]
 *   suppliers: [{ id, suppCode, name, itemCount }]
 */

require_once __DIR__ . "/enquiryCommon.php";

try {
    $access = eppEnqAccess($empCode);
    $site = eppTaskSite();
    $enqNo = mb_strtoupper(trim((string)($_GET['enq'] ?? '')));
    $fromTask = ($_GET['task'] ?? '') === '1';

    $loaded = null;
    if ($enqNo !== '') {
        $loaded = eppEnqLoad($enqNo);
        // From the screen only the chosen company's enquiries; the task shows its own.
        if (!$loaded || (!$fromTask && $loaded['enquiry']['site'] !== $site)) {
            apiResponse(false, "Enquiry {$enqNo} wasn't found for the chosen company.", null, 404);
        }
    } elseif ($access !== 'edit') {
        apiResponse(false, "You don't have access to Enquiry.", null, 403);
    }

    $pickSite = $loaded['enquiry']['site'] ?? $site;
    apiResponse(true, "OK", [
        'canEdit'   => $access === 'edit' && !$fromTask && $site !== '',
        'site'      => $site,
        'itemSers'  => $pickSite !== '' ? eppEnqItemSeries($pickSite) : [],
        'dlvSites'  => $pickSite !== '' ? eppEnqDlvSites($pickSite) : [],
        'enquiries' => !$fromTask && $site !== '' ? eppEnqList($site) : [],
        'enquiry'   => $loaded['enquiry'] ?? null,
        'items'     => $loaded['items'] ?? [],
        'suppliers' => $loaded['suppliers'] ?? [],
    ]);
} catch (Throwable $e) {
    error_log("getEnquiry: " . $e->getMessage());
    apiResponse(false, "Unable to load the enquiry. Please try again.", null, 500);
}
