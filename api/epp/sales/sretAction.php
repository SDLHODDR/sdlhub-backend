<?php
/*
 * Sale Return actions (a New return of the chosen company):
 *   POST { action: "saveItem", id, item, lots: [{detId, qty, binNo}] }  Partial: an item's lines
 *   POST { action: "saveBins", id, bins: {lineId: bin} }                the lines' bins
 *   POST { action: "deleteLine", id, line }                             Partial: a line
 *   POST { action: "send", id }                                         Send for authorization (task "sale_return")
 * Response: { ret, lines, summary, items }
 */

require_once __DIR__ . "/sretCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppSrtAccess($empCode, true);
    $site = eppPoSite();
    $id = mb_strtoupper(trim((string)($data['id'] ?? '')));
    $action = (string)($data['action'] ?? '');
    if ($action === 'saveItem') {
        eppSrtSaveItem($id, $site, trim((string)($data['item'] ?? '')), (array)($data['lots'] ?? []), $empCode);
        $msg = "Item saved.";
    } elseif ($action === 'saveBins') {
        eppSrtSaveBins($id, $site, (array)($data['bins'] ?? []));
        $msg = "Bins saved.";
    } elseif ($action === 'deleteLine') {
        eppSrtDeleteLine($id, $site, trim((string)($data['line'] ?? '')));
        $msg = "Line deleted.";
    } elseif ($action === 'send') {
        eppSrtSend($id, $site, $empCode);
        $msg = "Sent for authorization.";
    } else {
        apiResponse(false, "Unknown action.", null, 400);
    }
    oci_commit($sql___func___con);
    apiResponse(true, $msg, eppSrtLoad($id, $site));
} catch (Throwable $e) {
    oci_rollback($sql___func___con);
    error_log("sretAction: " . $e->getMessage());
    apiResponse(false, "Unable to save. Please try again.", null, 500);
}
