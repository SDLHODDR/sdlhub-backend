<?php
/*
 * Voucher > SFM Incentive Voucher (see sfmCommon.php).
 * Request:  GET                           { context, access, divisions, sfm }
 *           GET ?date=YYYY-MM-DD&div=<id> { date, div, rows, sfm }   the date's incentives of the division
 */

require_once __DIR__ . "/sfmCommon.php";

try {
    $access = eppSfiAccess($empCode);
    $ctx = eppVchContext();
    if (isset($_GET['date']) || isset($_GET['div'])) {
        $errors = [];
        $date = eppObDate($errors, 'date', $_GET['date'] ?? '', 'date');
        $div = eppSfmDivision($errors, $_GET['div'] ?? '', $ctx);
        eppTsErrors($errors);
        apiResponse(true, "", eppSfiList($date, $div));
    }
    apiResponse(true, "", [
        'context' => eppVchContextOut($ctx), 'access' => $access, 'divisions' => eppSfmDivisions($ctx), 'sfm' => eppSfmEnabled(),
    ]);
} catch (Throwable $e) {
    eppAcFail($e, "getSfmIncentive", "Unable to load the SFM incentives.");
}
