<?php
/*
 * Pricelist Prods and Packs saves.
 *   POST { action: "product", id ('' = new), catId, code, name }
 *   POST { action: "pack", prodId, id ('' = new), trade, code (new only), name, sdlCode }
 * Response: as getPriceProd with the product open.
 */

require_once __DIR__ . "/priceProdCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppPpkAccess($empCode, true);
    $action = (string)($data['action'] ?? '');
    if ($action === 'product') {
        $id = trim((string)($data['id'] ?? ''));
        $saved = eppPpkSaveProd($id, $data, $empCode);
        $msg = $id === '' ? "Product saved." : "Product updated.";
    } elseif ($action === 'pack') {
        $prod = eppPpkRow(trim((string)($data['prodId'] ?? '')));
        if (!$prod) {
            apiResponse(false, "This product wasn't found.", null, 404);
        }
        eppPpkSavePack($prod, $data, $empCode);
        $saved = $prod['id'];
        $msg = trim((string)($data['id'] ?? '')) === '' ? "Pack saved." : "Pack updated.";
    } else {
        apiResponse(false, "Unknown action.", null, 400);
    }
    oci_commit($sql___func___con);
    apiResponse(true, $msg, ['canEdit' => true] + eppPpkLoad($saved));
} catch (Throwable $e) {
    oci_rollback($sql___func___con);
    error_log("savePriceProd: " . $e->getMessage());
    apiResponse(false, "Unable to save. Please try again.", null, 500);
}
