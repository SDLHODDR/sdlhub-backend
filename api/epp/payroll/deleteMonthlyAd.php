<?php
/*
 * Deletes an un-authorized monthly AD row.
 * Request: POST { emp, id }
 * Response: the employee's data (as getMonthlyAd).
 */

require_once __DIR__ . "/monthlyAdCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppMoaAccess($empCode, true);
    $employee = eppMoaRequireEmployee($data['emp'] ?? '');
    eppMoaStopInProcess($employee['code']);
    $id = eppVndRowId($data['id'] ?? '');
    $row = $id === '' ? null : eppMoaRow($employee['code'], $id);
    if (!$row) {
        apiResponse(false, "This row no longer exists. Please reload.", null, 404);
    }
    if (!in_array($row['STATUS'], ['N', ''], true)) {
        apiResponse(false, "An authorized row can't be deleted.", null, 400);
    }
    $binds = [':p_id' => $id];
    eppTaskExec("DELETE FROM " . EPP_MOA_TABLE . " WHERE ID = :p_id AND NVL(TRIM(STATUS), 'N') = 'N'", $binds);
    oci_commit($sql___func___con);

    apiResponse(true, "Deleted.", eppMoaGet($employee));
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("deleteMonthlyAd: " . $e->getMessage());
    apiResponse(false, "Unable to delete. Please try again.", null, 500);
}
