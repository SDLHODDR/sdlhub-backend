<?php
/*
 * Sends an employee's un-authorized monthly AD rows for authorization (old
 * emp_month_ad_sv.php?sendAuth): raises the "month_ad" task and sets the rows in process (T).
 * Request: POST { emp }
 * Response: the employee's data (as getMonthlyAd).
 */

require_once __DIR__ . "/monthlyAdCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppMoaAccess($empCode, true);
    $employee = eppMoaRequireEmployee($data['emp'] ?? '');
    $emp = $employee['code'];
    eppMoaStopInProcess($emp);

    $binds = [':p_emp' => $emp];
    if (eppTaskExec("UPDATE " . EPP_MOA_TABLE . " SET STATUS = 'T' WHERE TRIM(EMP_CODE) = :p_emp AND NVL(TRIM(STATUS), 'N') = 'N'", $binds) === 0) {
        oci_rollback($sql___func___con);
        apiResponse(false, "There are no changes to send for authorization.", null, 400);
    }
    if (eppTaskRaise(EPP_MOA_TASK, $emp, "{$emp} - {$employee['name']}", $empCode) === null) {
        oci_rollback($sql___func___con);
        apiResponse(false, "The authorization task (month_ad) isn't set up. Please contact the administrator.", null, 500);
    }
    oci_commit($sql___func___con);

    apiResponse(true, "Sent for authorization.", eppMoaGet($employee));
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("sendMonthlyAd: " . $e->getMessage());
    apiResponse(false, "Unable to send for authorization. Please try again.", null, 500);
}
