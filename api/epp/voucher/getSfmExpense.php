<?php
/*
 * Voucher > SFM Expense Voucher (see sfmCommon.php).
 * Request:  GET                      { context, access, periods, divisions, sfm }
 *           GET ?prd=YYYYMM&div=<id> { prd, div, rows, sfm }   the month's expenses of the division
 */

require_once __DIR__ . "/sfmCommon.php";

try {
    $access = eppSfeAccess($empCode);
    $ctx = eppVchContext();
    if (isset($_GET['prd']) || isset($_GET['div'])) {
        $errors = [];
        $prd = eppSfePeriod($errors, $_GET['prd'] ?? '', $ctx);
        $div = eppSfmDivision($errors, $_GET['div'] ?? '', $ctx);
        eppTsErrors($errors);
        apiResponse(true, "", eppSfeList($prd, $div));
    }
    apiResponse(true, "", [
        'context' => eppVchContextOut($ctx), 'access' => $access, 'periods' => eppSfmPeriods($ctx),
        'divisions' => eppSfmDivisions($ctx), 'sfm' => eppSfmEnabled(),
    ]);
} catch (Throwable $e) {
    eppAcFail($e, "getSfmExpense", "Unable to load the SFM expenses.");
}
