<?php
/*
 * Deletes the period's attendance, payroll and arrears of the chosen employees (old
 * attendance_sv.php?deleteAttdPayData), in one transaction. Employees whose payroll voucher is
 * made are refused.
 * Request: POST { period, emps: [emp code, ...] }
 * Response: { period, rows } (as getAttdDel)
 */

require_once __DIR__ . "/attdDelCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppAdlAccess($empCode);
    $period = eppAdlPeriod($data['period'] ?? '');
    $emps = array_values(array_unique(array_filter(array_map(
        fn($c) => mb_strtoupper(trim((string)$c)),
        is_array($data['emps'] ?? null) ? $data['emps'] : []
    ), 'strlen')));
    if (!$emps) {
        apiResponse(false, "Please tick the employees to delete.", null, 400);
    }

    $listed = [];
    foreach (eppAdlRows($period) as $r) {
        $listed[$r['code']] = $r;
    }
    foreach ($emps as $c) {
        if (!isset($listed[$c])) {
            apiResponse(false, "Employee {$c} has nothing to delete for {$period}. Please click Get Data again.", null, 409);
        }
        if ($listed[$c]['voucher'] !== '') {
            apiResponse(false, "Employee {$c}'s payroll voucher {$listed[$c]['voucher']} is made, so it can't be deleted.", null, 409);
        }
    }

    foreach ($emps as $c) {
        foreach (['BCS_ATTENDANCE_MON', 'BCS_PAYROLL_DET', 'BCS_PAYROLL', 'BCS_PAYROLL_ARREARS_DET', 'BCS_PAYROLL_ARREARS'] as $table) {
            $b = [':p_emp' => $c, ':p_prd' => $period];
            eppTaskExec("DELETE FROM {$table} WHERE TRIM(EMP_CODE) = :p_emp AND TRIM(PRD_CODE) = :p_prd", $b);
        }
    }
    oci_commit($sql___func___con);

    apiResponse(true, count($emps) . " employee(s) deleted for {$period}.", ['period' => $period, 'rows' => eppAdlRows($period)]);
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("deleteAttdDel: " . $e->getMessage());
    apiResponse(false, "Unable to delete. Please try again.", null, 500);
}
