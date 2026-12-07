<?php
/*
 * Despatch correction page start-up.
 * Response: { despatches: [{value, label}], site }
 */

require_once __DIR__ . "/despatchCorrectionCommon.php";

try {
    [$site] = eppDspContext();
    apiResponse(true, "OK", ['despatches' => eppDspList(), 'site' => $site]);
} catch (Throwable $e) {
    error_log("getDespatchCorrectionSetup: " . $e->getMessage());
    apiResponse(false, "Unable to load the Despatch page. Please try again.", null, 500);
}
