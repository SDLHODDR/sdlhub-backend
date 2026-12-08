<?php
/*
 * Generate PDF: makes (or remakes) the payslip PDFs of the range, then lists them as Get Data.
 * Request: POST { site, period, grpFrom, grpTo }
 * Response: { made, rows }
 */

require_once __DIR__ . "/payslipGenCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppPsgAccess($empCode);
    [$site, $period, $grpFrom, $grpTo] = eppPsgScope($data, $empCode);
    @set_time_limit(0);
    $made = eppPsgGenerate($site, $period, $grpFrom, $grpTo);
    apiResponse(
        true,
        $made ? "{$made} payslip(s) generated." : "No payslips to generate: no payroll voucher is made for this selection.",
        ['made' => $made, 'rows' => eppPsgFiles($site, $period, $grpFrom, $grpTo)]
    );
} catch (Throwable $e) {
    error_log("generatePayslips: " . $e->getMessage());
    apiResponse(false, "Unable to generate the payslips. Please try again.", null, 500);
}
