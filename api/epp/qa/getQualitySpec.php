<?php
/*
 * QC Specification: every specification, and one with its technical specification.
 * Request:  GET               { canEdit, list, options, sizes }
 *           GET ?code=<CODE>  { ..., spec, tech }
 */

require_once __DIR__ . "/qualitySpecCommon.php";

try {
    $access = eppQspAccess($empCode);
    $out = ['canEdit' => $access === 'edit', 'list' => eppQspList(), 'options' => eppQspOptions(), 'sizes' => eppQspSizes()];
    $code = trim((string)($_GET['code'] ?? ''));
    if ($code !== '') {
        $loaded = eppQspLoad($code);
        if (!$loaded) {
            apiResponse(false, "This specification wasn't found.", null, 404);
        }
        $out += $loaded;
    }
    apiResponse(true, "OK", $out);
} catch (Throwable $e) {
    error_log("getQualitySpec: " . $e->getMessage());
    apiResponse(false, "Unable to load the specifications. Please try again.", null, 500);
}
