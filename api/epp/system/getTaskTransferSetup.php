<?php
/*
 * Task Transfer page start-up.
 * Response: { portals: [{value, label}], employees: {E: [{value, label, count}], M: [...]},
 *             active: [{value, label}] }
 */

require_once __DIR__ . "/taskTransferCommon.php";

try {
    eppTtYear();
    apiResponse(true, "OK", [
        'portals'   => array_map(fn($k) => ['value' => $k, 'label' => EPP_TT_PORTALS[$k]['label']], array_keys(EPP_TT_PORTALS)),
        'employees' => ['E' => eppTtEmployees('E'), 'M' => eppTtEmployees('M')],
        'active'    => eppTtActiveEmployees(),
    ]);
} catch (Throwable $e) {
    error_log("getTaskTransferSetup: " . $e->getMessage());
    apiResponse(false, "Unable to load the Task Transfer page. Please try again.", null, 500);
}
