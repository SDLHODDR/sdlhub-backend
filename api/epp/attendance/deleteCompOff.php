<?php
/*
 * Credit Comp Off: delete one unauthorized comp off.
 * Request:  POST { id, emp }
 * Response: {employee, rows, employees}.
 */

require_once __DIR__ . "/compOffCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}
eppAttAccess($empCode, 'compoff');

$id = trim((string)($data['id'] ?? ''));
$employee = eppAttEmployee($empCode, trim((string)($data['emp'] ?? '')));
if (!ctype_digit($id) || !$employee) {
    apiResponse(false, "Invalid request.", null, 400);
}

try {
    eppCoLockOpen($id, $employee['code']);
    $b = [':p_id' => $id];
    eppItemExec("DELETE FROM BCS_ATTD_COMPOFF WHERE ID = TO_NUMBER(:p_id) AND STATUS = 'N'", $b);
    oci_commit($sql___func___con);
    apiResponse(true, "Comp off deleted.", eppCoEmployeeData($empCode, $employee));
} catch (Throwable $e) {
    oci_rollback($sql___func___con);
    error_log("deleteCompOff: " . $e->getMessage());
    apiResponse(false, "Unable to delete the comp off. Nothing was changed.", null, 500);
}
