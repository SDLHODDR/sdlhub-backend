<?php
/*
 * A Terms page's start-up: its codes for the picker, select lists and what the user may do.
 * Request: GET ?kind= (purchase, ...)
 * Response: { canEdit, terms: [{code, label, status}], options, sizes }
 */

require_once __DIR__ . "/termsCommon.php";

try {
    $kind = strtolower(trim((string)($_GET['kind'] ?? '')));
    $cfg = eppTermConfig($kind);
    $mode = eppTermAccess($cfg, $empCode);
    apiResponse(true, "OK", [
        'canEdit' => $mode === 'edit',
        'terms'   => eppTermList($cfg),
        'options' => eppTermOptions($cfg),
        'sizes'   => eppVndTextSizes([$cfg['table']]),
    ]);
} catch (Throwable $e) {
    error_log("getTermSetup: " . $e->getMessage());
    apiResponse(false, "Unable to load the page. Please try again.", null, 500);
}
