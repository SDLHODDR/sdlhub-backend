<?php
/*
 * Cadre Ad Code page start-up.
 * Response: { canEdit, payTables, cadres }
 */

require_once __DIR__ . "/cadreAdCommon.php";

try {
    $mode = eppCadAccess($empCode);
    apiResponse(true, "OK", ['canEdit' => $mode === 'edit'] + eppCadOptions());
} catch (Throwable $e) {
    error_log("getCadreAdSetup: " . $e->getMessage());
    apiResponse(false, "Unable to load the page. Please try again.", null, 500);
}
