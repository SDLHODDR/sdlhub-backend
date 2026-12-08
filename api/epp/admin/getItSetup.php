<?php
/*
 * It Return Setup page: the lists and the set-up heads.
 * Response: { canEdit, years, sections, subSections, rows }
 */

require_once __DIR__ . "/itSetupCommon.php";

try {
    $mode = eppItsAccess($empCode);
    apiResponse(true, "OK", [
        'canEdit'     => $mode === 'edit',
        'years'       => eppItsYears($empCode),
        'sections'    => eppItsSections(),
        'subSections' => array_map(fn($s) => ['value' => $s, 'label' => $s], EPP_ITS_SUB_SECTIONS),
        'rows'        => eppItsRows(),
    ]);
} catch (Throwable $e) {
    error_log("getItSetup: " . $e->getMessage());
    apiResponse(false, "Unable to load the IT return setup. Please try again.", null, 500);
}
