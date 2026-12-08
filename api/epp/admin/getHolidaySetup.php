<?php
/*
 * Holiday Calendar start-up.
 * Response: { canEdit, groups: [{value, label}], types: [{value, label}] }
 */

require_once __DIR__ . "/holidayCommon.php";

try {
    $mode = eppHolAccess($empCode);
    apiResponse(true, "OK", ['canEdit' => $mode === 'edit', 'groups' => eppHolGroups(), 'types' => eppVndFixed(EPP_HOL_TYPES)]);
} catch (Throwable $e) {
    error_log("getHolidaySetup: " . $e->getMessage());
    apiResponse(false, "Unable to load the page. Please try again.", null, 500);
}
