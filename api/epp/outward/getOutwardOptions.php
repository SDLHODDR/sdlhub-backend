<?php
/*
 * Outward: what the form needs.
 * Response: { today, site, modes, thrus, depts, emps, statuses: [{value, label}],
 *             docTypes: [ext], docMaxFiles, docMaxMb, docMaxTotalMb, listDays }
 * Reference numbers are searched with getOutwardRefs.php (too many for one list).
 */

require_once __DIR__ . "/outwardCommon.php";

try {
    [$site] = eppOutContext();
    apiResponse(true, "OK", [
        'today'       => date('Y-m-d'),
        'site'        => $site,
        'modes'       => eppOutModes(),
        'thrus'       => eppOutThrus(),
        'depts'       => eppOutDepts(),
        'emps'        => eppOutEmpOptions(),
        'statuses'    => EPP_OUT_STATUSES,
        'docTypes'    => array_keys(EPP_OUT_DOC_TYPES),
        'docMaxFiles' => EPP_OUT_DOC_MAX_FILES,
        'docMaxMb'    => EPP_OUT_DOC_MAX_BYTES / 1024 / 1024,
        'docMaxTotalMb' => EPP_OUT_DOC_MAX_TOTAL / 1024 / 1024,
        'listDays'    => EPP_OUT_LIST_DAYS,
    ]);
} catch (Throwable $e) {
    error_log("getOutwardOptions: " . $e->getMessage());
    apiResponse(false, "Unable to load the outward form. Please try again.", null, 500);
}
