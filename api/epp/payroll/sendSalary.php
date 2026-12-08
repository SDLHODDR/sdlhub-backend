<?php
/*
 * Sends an employee's un-authorized rows for authorization (old employee_ad_sv.php?sendAuth):
 * raises the employee's emp_ad task and sets the rows in process (T).
 * Request: POST { emp }
 * Response: the employee's data (as getSalary).
 */

require_once __DIR__ . "/salaryCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppSalAccess($empCode, true);
    $employee = eppSalRequireEmployee($data['emp'] ?? '');
    $emp = $employee['code'];
    eppSalStopInProcess($emp);

    $binds = [':p_emp' => $emp];
    $sent = eppTaskExec("UPDATE " . EPP_SAL_TABLE . " SET CONFIRMED = 'T' WHERE TRIM(EMP_CODE) = :p_emp AND NVL(TRIM(CONFIRMED), 'N') = 'N'", $binds);
    if ($sent === 0) {
        oci_rollback($sql___func___con);
        apiResponse(false, "There are no changes to send for authorization.", null, 400);
    }
    if (eppTaskRaise(EPP_SAL_TASK, $emp, "{$emp} - {$employee['name']}", $empCode) === null) {
        oci_rollback($sql___func___con);
        apiResponse(false, "The authorization task (emp_ad) isn't set up. Please contact the administrator.", null, 500);
    }
    oci_commit($sql___func___con);

    apiResponse(true, "Sent for authorization.", eppSalGet($employee));
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("sendSalary: " . $e->getMessage());
    apiResponse(false, "Unable to send for authorization. Please try again.", null, 500);
}
