<?php
/*
 * Tax set-up page start-up.
 * Response: { canEdit, envs: [{code, label, status}], codes: [{code, label, status}], options, sizes }
 */

require_once __DIR__ . "/taxSetupCommon.php";

try {
    $mode = eppTaxAccess($empCode);
    apiResponse(true, "OK", [
        'canEdit' => $mode === 'edit',
        'envs'    => eppTaxEnvList(),
        'codes'   => eppTaxCodeList(),
        'options' => eppTaxOptions(),
        'sizes'   => eppTaxSizes(),
    ]);
} catch (Throwable $e) {
    error_log("getTaxSetup: " . $e->getMessage());
    apiResponse(false, "Unable to load the tax set-up page. Please try again.", null, 500);
}
