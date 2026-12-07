<?php
/*
 * Tax Authority page start-up.
 * Response: { authorities: [{code, label, status}], options, sizes }
 */

require_once __DIR__ . "/taxAuthorityCommon.php";

try {
    apiResponse(true, "OK", [
        'authorities' => eppTaList(),
        'options'     => eppTaOptions(),
        'sizes'       => eppTaSizes(),
    ]);
} catch (Throwable $e) {
    error_log("getTaxAuthoritySetup: " . $e->getMessage());
    apiResponse(false, "Unable to load the Tax Authority page. Please try again.", null, 500);
}
