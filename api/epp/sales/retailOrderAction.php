<?php
/*
 * Retail Sales Order actions:
 *   POST { action: "save", tranNo, custName, state, itemCode, lotNo, qty, ovd, tax, kind }  one web order line
 *   POST { action: "delete", id }                                                           an open line of the company
 * Response: { pending } (the open lines again)
 */

require_once __DIR__ . "/retailCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppRtoAccess($empCode, true);
    $site = eppPoSite();
    $action = (string)($data['action'] ?? '');
    if ($action === 'save') {
        eppRtoSave((array)$data, $site, eppRtlDate(), eppSoBy($empCode));
        $msg = "Saved.";
    } elseif ($action === 'delete') {
        eppRtoDelete(trim((string)($data['id'] ?? '')), $site);
        $msg = "Deleted.";
    } else {
        apiResponse(false, "Unknown action.", null, 400);
    }
    oci_commit($sql___func___con);
    apiResponse(true, $msg, ['pending' => eppRtoPending($site)]);
} catch (Throwable $e) {
    oci_rollback($sql___func___con);
    error_log("retailOrderAction: " . $e->getMessage());
    apiResponse(false, "Unable to save. Please try again.", null, 500);
}
