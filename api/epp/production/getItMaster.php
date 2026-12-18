<?php
/*
 * Interim Test Master: every template, and one with its specifications.
 * Request:  GET              { canEdit, list, options, sizes }
 *           GET ?id=<ID>     { ..., test, specs, specOpts }
 */

require_once __DIR__ . "/itMasterCommon.php";

try {
    $access = eppImtAccess($empCode);
    $out = ['canEdit' => $access === 'edit', 'list' => eppImtList(), 'options' => eppImtOptions(), 'sizes' => eppImtSizes()];
    $id = trim((string)($_GET['id'] ?? ''));
    if ($id !== '') {
        $loaded = eppImtLoad($id);
        if (!$loaded) {
            apiResponse(false, "This interim test wasn't found.", null, 404);
        }
        $out += $loaded;
    }
    apiResponse(true, "OK", $out);
} catch (Throwable $e) {
    error_log("getItMaster: " . $e->getMessage());
    apiResponse(false, "Unable to load the interim tests. Please try again.", null, 500);
}
