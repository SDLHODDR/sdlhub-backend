<?php
/*
 * GRN correction page start-up.
 * Response: { grns: [{value, label}], taxEnvs: [{value, label}], site }
 */

require_once __DIR__ . "/grnCorrectionCommon.php";

try {
    [$site] = eppGrnContext();
    apiResponse(true, "OK", ['grns' => eppGrnList(), 'taxEnvs' => eppGrnTaxEnvs(), 'site' => $site]);
} catch (Throwable $e) {
    error_log("getGrnCorrectionSetup: " . $e->getMessage());
    apiResponse(false, "Unable to load the GRN page. Please try again.", null, 500);
}
