<?php
/*
 * QC Table: every table, and one with its specifications.
 * Request:  GET               { canEdit, list, sizes }
 *           GET ?code=<CODE>  { ..., table, specs, specOpts }
 */

require_once __DIR__ . "/qcTableCommon.php";

try {
    $access = eppQctAccess($empCode);
    $out = ['canEdit' => $access === 'edit', 'list' => eppQctList(), 'sizes' => eppQctSizes()];
    $code = trim((string)($_GET['code'] ?? ''));
    if ($code !== '') {
        $loaded = eppQctLoad($code);
        if (!$loaded) {
            apiResponse(false, "This QC table wasn't found.", null, 404);
        }
        $out += $loaded;
    }
    apiResponse(true, "OK", $out);
} catch (Throwable $e) {
    error_log("getQcTable: " . $e->getMessage());
    apiResponse(false, "Unable to load the QC tables. Please try again.", null, 500);
}
