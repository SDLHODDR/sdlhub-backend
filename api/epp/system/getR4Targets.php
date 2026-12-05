<?php
/*
 * Target Capturing: every regional target, the form fields and the states.
 * Response: { rows: [{id, values: {COL: text}, stateName, changedOn, changedBy}],
 *             fields: [{name, label, type, required, max, digits, scale}], states: [{value, label}] }
 */

require_once __DIR__ . "/r4TargetCommon.php";

try {
    apiResponse(true, "Targets loaded.", eppR4PageData());
} catch (Throwable $e) {
    error_log("getR4Targets: " . $e->getMessage());
    apiResponse(false, "Unable to load the targets.", null, 500);
}
