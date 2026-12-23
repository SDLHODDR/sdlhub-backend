<?php
/*
 * Pricelist saves.
 *   POST { action: "save", id ('' = new), compId, date (YYYY-MM-DD) }
 *   POST { action: "rates", id, rates: { <PACK_ID>: "<rate>" | "" } }   only the changed rates need be sent; '' clears one
 * Response: as getPricelist with the pricelist open.
 */

require_once __DIR__ . "/pricelistCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppPrlAccess($empCode, true);
    $action = (string)($data['action'] ?? '');
    $id = trim((string)($data['id'] ?? ''));
    if ($action === 'save') {
        $saved = eppPrlSave($id, $data, $empCode);
        $msg = $id === '' ? "Pricelist saved." : "Pricelist updated.";
    } elseif ($action === 'rates') {
        $rates = $data['rates'] ?? [];
        if (!is_array($rates)) {
            apiResponse(false, "Invalid rates.", null, 400);
        }
        $n = eppPrlSaveRates($id, $rates, $empCode);
        $saved = $id;
        $msg = $n ? "{$n} rate(s) saved." : "No rates changed.";
    } else {
        apiResponse(false, "Unknown action.", null, 400);
    }
    oci_commit($sql___func___con);
    apiResponse(true, $msg, ['canEdit' => true] + eppPrlLoad($saved));
} catch (Throwable $e) {
    oci_rollback($sql___func___con);
    error_log("savePricelist: " . $e->getMessage());
    apiResponse(false, "Unable to save. Please try again.", null, 500);
}
