<?php
/*
 * BMR Machine Process Map: every process with its machine types, and the types to choose from.
 * Response: { canEdit, types: [{value, label}],
 *             list: [{ code, label, changedOn, changedBy, changedKey, types: [{ id, name, changedOn, changedBy }] }] }
 */

require_once __DIR__ . "/bmrProcMapCommon.php";

try {
    $access = eppBpmAccess($empCode);
    apiResponse(true, "OK", ['canEdit' => $access === 'edit', 'types' => eppBpmTypes(), 'list' => eppBpmList()]);
} catch (Throwable $e) {
    error_log("getBmrProcMap: " . $e->getMessage());
    apiResponse(false, "Unable to load the process map.", null, 500);
}
