<?php
/*
 * Deletes an un-authorized row of an employee's salary structure (old employee_ad_sv.php?deleteEmpAd;
 * authorized rows stay: end them by changing Effective To instead).
 * Request: POST { emp, id }
 * Response: the employee's data (as getSalary).
 */

require_once __DIR__ . "/salaryCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppSalAccess($empCode, true);
    $employee = eppSalRequireEmployee($data['emp'] ?? '');
    eppSalStopInProcess($employee['code']);
    $id = eppVndRowId($data['id'] ?? '');
    $row = $id === '' ? null : eppSalRow($employee['code'], $id);
    if (!$row) {
        apiResponse(false, "This row no longer exists. Please reload.", null, 404);
    }
    if ($row['CONFIRMED'] !== 'N') {
        apiResponse(false, "An authorized row can't be deleted. Change its Effective To date instead.", null, 400);
    }
    $binds = [':p_row_id' => $id];
    eppTaskExec("DELETE FROM " . EPP_SAL_TABLE . " WHERE ID = :p_row_id AND NVL(TRIM(CONFIRMED), 'N') = 'N'", $binds);
    oci_commit($sql___func___con);

    apiResponse(true, "Deleted.", eppSalGet($employee));
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("deleteSalary: " . $e->getMessage());
    apiResponse(false, "Unable to delete. Please try again.", null, 500);
}
