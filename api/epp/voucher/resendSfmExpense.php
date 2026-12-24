<?php
/*
 * Voucher > SFM Expense Voucher (old sfm_exp_voucher_sv.php updVouch, see sfmCommon.php): sends the
 * voucher numbers of a month's division to SFM again (when SFM couldn't be reached on Create Voucher).
 * Request:  POST { prd, div }
 * Response: the list (getSfmExpense.php ?prd=&div=).
 */

require_once __DIR__ . "/sfmCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppSfeAccess($empCode, true);
    $ctx = eppVchContext();
    $errors = [];
    $prd = eppSfePeriod($errors, $data['prd'] ?? '', $ctx);
    $div = eppSfmDivision($errors, $data['div'] ?? '', $ctx);
    eppTsErrors($errors);
    eppSfmNeedLink();
    if (!eppSfeTellSfm($prd, $div)) {
        apiResponse(false, "The SFM system can't be reached. Please try again later.", null, 502);
    }
    apiResponse(true, "Voucher numbers sent to SFM.", eppSfeList($prd, $div));
} catch (Throwable $e) {
    eppAcFail($e, "resendSfmExpense", "Unable to send the voucher numbers to SFM.");
}
