<?php
/*
 * New Year Leaves (old new_year_leaves.php).
 * Request:  GET                                   -> { years, year (this year), sites }
 *           GET ?groups=1&site=SDLHO              -> { groups }
 *           GET ?site=&group=&year=2027           -> { leaves, employees }  (see eppNyData)
 */

require_once __DIR__ . "/newYearLeavesCommon.php";

eppAttAccess($empCode, 'newyear');

try {
    if (!isset($_GET['site'])) {
        apiResponse(true, "OK", ['years' => eppNyYears(), 'year' => date('Y'), 'sites' => eppAttUserSites($empCode)]);
    }
    if (!empty($_GET['groups'])) {
        $site = trim((string)($_GET['site'] ?? ''));
        if ($site !== '' && !eppAttHasSite($empCode, $site)) {
            apiResponse(false, "Please select one of your sites.", null, 400, ['site' => "Please select one of your sites."]);
        }
        apiResponse(true, "OK", ['groups' => eppNyGroups($site)]);
    }
    [$site, $group, $year] = eppNyFilters($empCode, $_GET);
    apiResponse(true, "OK", eppNyData($site, $group, $year));
} catch (Throwable $e) {
    error_log("getNewYearLeaves: " . $e->getMessage());
    apiResponse(false, "Unable to load. Please try again.", null, 500);
}
