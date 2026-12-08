<?php
/*
 * Inward: what the form needs.
 * Response: { today, site, modes, thrus, toOptions: [{value, label}], docTypes: [ext],
 *             docMaxFiles, docMaxMb, docMaxTotalMb, listDays }
 */

require_once __DIR__ . "/inwardCommon.php";

try {
    apiResponse(true, "OK", [
        'today'       => date('Y-m-d'),
        'site'        => eppInwSite(),
        'modes'       => eppInwModes(),
        'thrus'       => eppInwThrus(),
        'toOptions'   => eppInwToOptions(),
        'docTypes'    => array_keys(EPP_INW_DOC_TYPES),
        'docMaxFiles' => EPP_INW_DOC_MAX_FILES,
        'docMaxMb'    => EPP_INW_DOC_MAX_BYTES / 1024 / 1024,
        'docMaxTotalMb' => EPP_INW_DOC_MAX_TOTAL / 1024 / 1024,
        'listDays'    => EPP_INW_LIST_DAYS,
    ]);
} catch (Throwable $e) {
    error_log("getInwardOptions: " . $e->getMessage());
    apiResponse(false, "Unable to load the inward form. Please try again.", null, 500);
}
