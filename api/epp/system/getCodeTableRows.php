<?php
/*
 * Code table screens: every record with its values, for the table view.
 * Request:  GET ?kind=state|station|country|currency|tranref|distorder|finent|site|location
 * Response: [{ code, values: {FIELD: value}, changedOn, changedBy }]
 */

require_once __DIR__ . "/codeTableCommon.php";

try {
    $cfg = eppCtKind($_GET['kind'] ?? '', $empCode);
    apiResponse(true, "Loaded.", eppCtRows($cfg));
} catch (Throwable $e) {
    error_log("getCodeTableRows: " . $e->getMessage());
    apiResponse(false, "Unable to load the records.", null, 500);
}
