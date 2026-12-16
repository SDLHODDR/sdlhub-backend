<?php
/*
 * Code table screens: one record.
 * Request:  GET ?kind=state|station|country|currency|tranref|distorder|finent|site|location&code=   (the code exactly as listed)
 * Response: { code, values: {FIELD: value}, changedOn, changedBy, status }
 */

require_once __DIR__ . "/codeTableCommon.php";

try {
    $cfg = eppCtKind($_GET['kind'] ?? '', $empCode);
    $code = (string)($_GET['code'] ?? '');
    $row = $code === '' ? null : eppCtGet($cfg, $code);
    if (!$row) {
        apiResponse(false, "This record no longer exists. Please reload.", null, 404);
    }
    apiResponse(true, "Loaded.", $row);
} catch (Throwable $e) {
    error_log("getCodeTableRow: " . $e->getMessage());
    apiResponse(false, "Unable to load the record.", null, 500);
}
