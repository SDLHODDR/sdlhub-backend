<?php
/*
 * An employee's salary structure.
 * Request: GET ?emp=
 * Response: { employee: {code, name, site, active}, rows: [{id, AD_CODE, DESCR, PAYABLE, TYPE, EFF_DATE,
 *             EXP_DATE, AMOUNT, confirmed (N / T / Y), past}], inProcess, unsent, openTask,
 *             allowances, deductions (monthly, as of today) }
 */

require_once __DIR__ . "/salaryCommon.php";

try {
    eppSalAccess($empCode);
    apiResponse(true, "OK", eppSalGet(eppSalRequireEmployee($_GET['emp'] ?? '')));
} catch (Throwable $e) {
    error_log("getSalary: " . $e->getMessage());
    apiResponse(false, "Unable to load the salary structure. Please try again.", null, 500);
}
