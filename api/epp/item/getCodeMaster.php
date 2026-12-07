<?php
/*
 * Unit of Measure / Packing page.
 * Request:  GET ?screen=uom|packing
 * Response: { rows: [{code, label, status, changedOn, changedBy, values}], options, sizes: {COLUMN: size} }
 */

require_once __DIR__ . "/codeMasterCommon.php";

try {
    apiResponse(true, "OK", [
        'rows'    => eppCmList($eppCm),
        'options' => eppCmOptions($eppCm),
        'sizes'   => eppItemSizes()[$eppCm['table']] ?? [],
    ]);
} catch (Throwable $e) {
    error_log("getCodeMaster: " . $e->getMessage());
    apiResponse(false, "Unable to load the {$eppCm['name']} page. Please try again.", null, 500);
}
