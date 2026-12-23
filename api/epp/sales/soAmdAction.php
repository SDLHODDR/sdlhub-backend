<?php
/*
 * SO Amendment saves (a New amendment of the chosen company):
 *   POST { action: "save", id?, saleOrder, remarks }                 the header (a new one gets its OA number)
 *   POST { action: "saveLine", id, lineId, qty, scheme, taxEnv }     an order line's new values (added or changed)
 *   POST { action: "deleteLine", id, line }                          an amendment line
 *   POST { action: "send", id }                                      Send for authorization (task "so_amd")
 * Response: { amd, lines, lineOptions }
 */

require_once __DIR__ . "/soAmdCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppSamAccess($empCode, true);
    $site = eppPoSite();
    $id = mb_strtoupper(trim((string)($data['id'] ?? '')));
    $action = (string)($data['action'] ?? '');
    if ($action === 'save') {
        $isNew = $id === '';
        $id = eppSamSave((array)$data, $site, $empCode);
        $msg = $isNew ? "SO amendment {$id} saved." : "Saved.";
    } elseif ($action === 'saveLine') {
        eppSamSaveLine($id, $site, (array)$data, $empCode);
        $msg = "Item saved.";
    } elseif ($action === 'deleteLine') {
        eppSamDeleteLine($id, $site, trim((string)($data['line'] ?? '')), $empCode);
        $msg = "Item deleted.";
    } elseif ($action === 'send') {
        eppSamSend($id, $site, $empCode);
        $msg = "SO amendment {$id} sent for authorization.";
    } else {
        apiResponse(false, "Unknown action.", null, 400);
    }
    oci_commit($sql___func___con);
    apiResponse(true, $msg, eppSamLoad($id));
} catch (Throwable $e) {
    oci_rollback($sql___func___con);
    error_log("soAmdAction: " . $e->getMessage());
    apiResponse(false, "Unable to save the SO amendment. Please try again.", null, 500);
}
