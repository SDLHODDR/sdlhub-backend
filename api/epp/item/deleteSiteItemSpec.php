<?php
/*
 * Site Items: deletes a specification of the item at the EPP site.
 * Request:  POST { code, id }      Response: { specs }
 */

require_once __DIR__ . "/siteItemCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppSitmAccess($empCode, true);
    $site = eppSitmSite($empCode);
    $code = eppItemText($data['code'] ?? '');
    $id = trim((string)($data['id'] ?? ''));
    if ($code === '' || !ctype_digit($id)) {
        apiResponse(false, "Invalid specification.", null, 400);
    }
    $binds = [':p_id' => $id, ':p_site' => $site, ':p_code' => $code];
    if (eppItemExec(
        "DELETE FROM BCS_SITE_ITEM_SPECS WHERE ID = TO_NUMBER(:p_id) AND SITE_CODE = :p_site AND ITEM_CODE = :p_code",
        $binds
    ) !== 1) {
        oci_rollback($sql___func___con);
        apiResponse(false, "This specification no longer exists. Please reload.", null, 404);
    }
    oci_commit($sql___func___con);

    apiResponse(true, "Specification deleted.", ['specs' => eppSitmSpecs($code, $site)]);
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("deleteSiteItemSpec: " . $e->getMessage());
    apiResponse(false, "Unable to delete. Please try again.", null, 500);
}
