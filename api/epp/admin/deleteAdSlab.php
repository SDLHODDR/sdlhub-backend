<?php
/*
 * Deletes a current slab of an AD code (old ad_slabs_sv.php?deleteSlab; expired slabs stay, as before).
 * Request: POST { code, id }
 * Response: the AD code's slabs (as getAdSlabs).
 */

require_once __DIR__ . "/adSlabCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppAdsAccess($empCode, true);
    $code = mb_strtoupper(trim((string)($data['code'] ?? '')));
    $id = trim((string)($data['id'] ?? ''));
    $slab = $code !== '' && ctype_digit($id) ? eppAdsSlab($code, $id) : null;
    if (!$slab) {
        apiResponse(false, "This slab no longer exists. Please reload.", null, 404);
    }
    if ((int)$slab['CUR'] !== 1) {
        apiResponse(false, "An expired slab can't be deleted.", null, 400);
    }
    $binds = [':p_slab_id' => $id];
    eppTaskExec("DELETE FROM " . EPP_ADS_TABLE . " WHERE ID = :p_slab_id", $binds);
    oci_commit($sql___func___con);

    apiResponse(true, "Slab deleted.", eppAdsGet($code));
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("deleteAdSlab: " . $e->getMessage());
    apiResponse(false, "Unable to delete. Please try again.", null, 500);
}
