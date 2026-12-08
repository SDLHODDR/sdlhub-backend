<?php
/*
 * Inward: delete an inward (as the old page: STATUS = 'X', it leaves the list).
 * Request:  POST { id }
 */

require_once __DIR__ . "/inwardCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}
$id = trim((string)($data['id'] ?? ''));
if ($id === '' || !ctype_digit($id)) {
    apiResponse(false, "Invalid request.", null, 400);
}

try {
    $b = [':p_id' => $id, ':p_by' => mb_substr(mb_strtoupper($empCode), 0, 10)];
    $n = eppItemExec(
        "UPDATE BCS_INWARD SET STATUS = 'X', CHG_ON = SYSDATE, CHG_BY = :p_by WHERE ID = TO_NUMBER(:p_id) AND STATUS = 'A'",
        $b
    );
    if ($n !== 1) {
        eppInwFail("This inward is no longer there. Please reload.", [], 404);
    }
    oci_commit($sql___func___con);
    apiResponse(true, "Inward deleted.", ['id' => $id]);
} catch (Throwable $e) {
    oci_rollback($sql___func___con);
    error_log("deleteInward: " . $e->getMessage());
    apiResponse(false, "Unable to delete the inward. Nothing was changed.", null, 500);
}
