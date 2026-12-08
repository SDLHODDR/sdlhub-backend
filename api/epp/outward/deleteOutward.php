<?php
/*
 * Outward: delete an outward of the EPP site (as the old page: STATUS = 'X', it leaves the list).
 * Request:  POST { id }
 */

require_once __DIR__ . "/outwardCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}
[$site] = eppOutContext();
$id = trim((string)($data['id'] ?? ''));
if ($id === '' || !ctype_digit($id)) {
    apiResponse(false, "Invalid request.", null, 400);
}

try {
    $b = [':p_id' => $id, ':p_site' => $site, ':p_by' => mb_substr(mb_strtoupper($empCode), 0, 10)];
    $n = eppItemExec(
        "UPDATE BCS_OUTWARD SET STATUS = 'X', CHG_ON = SYSDATE, CHG_BY = :p_by
          WHERE ID = TO_NUMBER(:p_id) AND STATUS = 'A' AND SITE_CODE = :p_site",
        $b
    );
    if ($n !== 1) {
        eppOutFail("This outward is no longer there. Please reload.", [], 404);
    }
    oci_commit($sql___func___con);
    apiResponse(true, "Outward deleted.", ['id' => $id]);
} catch (Throwable $e) {
    oci_rollback($sql___func___con);
    error_log("deleteOutward: " . $e->getMessage());
    apiResponse(false, "Unable to delete the outward. Nothing was changed.", null, 500);
}
