<?php
/*
 * Pricelist Company Product Map saves.
 *   POST { action: "save", compId, catId, prodCodes: [PROD_CODE], bookRef }  sets the company's products of the category
 *   POST { action: "delete", id }                                            deletes one mapping
 * Response: as getPriceMap (+ { added, removed, kept } for a save).
 */

require_once __DIR__ . "/priceMapCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppPmpAccess($empCode, true);
    $action = (string)($data['action'] ?? '');
    if ($action === 'save') {
        $n = eppPmpSave($data, $empCode);
        $parts = array_filter([
            $n['added'] ? "{$n['added']} added" : '', $n['removed'] ? "{$n['removed']} removed" : '',
            $n['kept'] ? "{$n['kept']} kept" : '',
        ]);
        $msg = "Mapping saved: " . implode(', ', $parts) . ".";
    } elseif ($action === 'delete') {
        eppPmpDelete(trim((string)($data['id'] ?? '')));
        $n = [];
        $msg = "Mapping deleted.";
    } else {
        apiResponse(false, "Unknown action.", null, 400);
    }
    oci_commit($sql___func___con);
    apiResponse(true, $msg, $n + eppPmpLoad(true));
} catch (Throwable $e) {
    oci_rollback($sql___func___con);
    error_log("savePriceMap: " . $e->getMessage());
    apiResponse(false, "Unable to save. Please try again.", null, 500);
}
