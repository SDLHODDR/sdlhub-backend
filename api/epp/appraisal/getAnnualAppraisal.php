<?php
/*
 * Annual Appraisal Form (old annual_appraisal.php): the user's direct reports, and one's form.
 * Request:  GET            -> { year, reports: [{emp, name}] }
 *           GET ?emp=      -> { info, history, attendance, attributes }   (read-only, as before)
 */

require_once __DIR__ . "/appraisalCommon.php";

eppItemAccess($empCode, EPP_APR_FORM_PROC, EPP_APR_FORM_SCREEN);
try {
    $reports = eppAprReports($empCode);
    $emp = trim((string)($_GET['emp'] ?? ''));
    if ($emp === '') {
        apiResponse(true, EPP_APR_FORM_SCREEN, ['year' => eppAprYear()['prd'], 'reports' => $reports]);
    }
    if (!in_array($emp, array_column($reports, 'emp'), true)) {
        apiResponse(false, "This employee doesn't report to you.", null, 403);
    }
    $info = eppAprFormInfo($emp);
    if (!$info) {
        apiResponse(false, "Employee not found.", null, 404);
    }
    $attendance = eppAprAttendance($emp, $info['holGroup']);
    unset($info['holGroup']);
    apiResponse(true, EPP_APR_FORM_SCREEN, [
        'info'       => $info + ['assessedOn' => date('Y-m-d')],
        'history'    => eppAprHistory($emp, eppAprFormDates()),
        'attendance' => $attendance,
        'attributes' => EPP_APR_ATTRIBUTES,
    ]);
} catch (Throwable $e) {
    error_log("getAnnualAppraisal: " . $e->getMessage());
    apiResponse(false, "Unable to load the appraisal form.", null, 500);
}
