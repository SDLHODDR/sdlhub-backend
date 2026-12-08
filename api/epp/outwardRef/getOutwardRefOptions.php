<?php
/*
 * Outward Reference: what the form needs.
 * Response: { today, site, fyFrom, fyTo, depts: [{value, label, short}], types, modes,
 *             docTypes, docMaxFiles, docMaxMb, docMaxTotalMb, listDays }
 */

require_once __DIR__ . "/outwardRefCommon.php";

try {
    [$site, $fr, $to] = eppOrfContext();
    apiResponse(true, "OK", [
        'today'         => date('Y-m-d'),
        'site'          => $site,
        'fyFrom'        => $fr,
        'fyTo'          => $to,
        'depts'         => eppOrfDepts($empCode),
        'types'         => eppOrfTypes(),
        'modes'         => eppOrfModes(),
        'docTypes'      => array_keys(EPP_OUT_DOC_TYPES),
        'docMaxFiles'   => EPP_OUT_DOC_MAX_FILES,
        'docMaxMb'      => EPP_OUT_DOC_MAX_BYTES / 1024 / 1024,
        'docMaxTotalMb' => EPP_OUT_DOC_MAX_TOTAL / 1024 / 1024,
        'listDays'      => EPP_OUT_LIST_DAYS,
    ]);
} catch (Throwable $e) {
    error_log("getOutwardRefOptions: " . $e->getMessage());
    apiResponse(false, "Unable to load the outward reference form. Please try again.", null, 500);
}
