<?php
/*
 * Annual Appraisal (old increment_projection.php): the page's data.
 * Request:  GET                      -> { year, role: hod|md|view, labels: [3 year labels], groups: [{site, group}] }
 *           GET ?site=&group=        -> { rows }  (appraisalCommon.php eppAprIncRows)
 */

require_once __DIR__ . "/appraisalCommon.php";

eppItemAccess($empCode, EPP_APR_INC_PROC, EPP_APR_INC_SCREEN);
try {
    $groups = eppAprIncGroups($empCode);
    $site = trim((string)($_GET['site'] ?? ''));
    $group = trim((string)($_GET['group'] ?? ''));
    if ($site !== '' || $group !== '') {
        $mine = array_filter($groups, fn($g) => $g['site'] === $site && $g['group'] === $group);
        if (!$mine) {
            apiResponse(false, "You don't handle this site and group.", null, 403);
        }
        apiResponse(true, EPP_APR_INC_SCREEN, ['rows' => eppAprIncRows($site, $group)]);
    }
    apiResponse(true, EPP_APR_INC_SCREEN, [
        'year'   => eppAprYear()['prd'],
        'role'   => eppAprRole($empCode),
        'labels' => eppAprIncDates()['labels'],
        'groups' => $groups,
    ]);
} catch (Throwable $e) {
    error_log("getIncrementProjection: " . $e->getMessage());
    apiResponse(false, "Unable to load the annual appraisal.", null, 500);
}
