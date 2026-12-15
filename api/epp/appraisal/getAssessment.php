<?php
/*
 * Assessment Form (old assesmnt.php): the page's data.
 * Request:  GET                            -> { year, sites }
 *           GET ?site=                     -> { groups }
 *           GET ?site=&group=              -> { depts }
 *           GET ?site=&group=&dept=        -> { rows: [{emp, name, doj, doc, reportingTo}] }
 */

require_once __DIR__ . "/appraisalCommon.php";

eppItemAccess($empCode, EPP_APR_ASM_PROC, EPP_APR_ASM_SCREEN);
try {
    $sites = eppAprAsmSites($empCode);
    $site = trim((string)($_GET['site'] ?? ''));
    $group = trim((string)($_GET['group'] ?? ''));
    $dept = trim((string)($_GET['dept'] ?? ''));
    if ($site === '') {
        apiResponse(true, EPP_APR_ASM_SCREEN, ['year' => eppAprYear()['prd'], 'sites' => $sites]);
    }
    if (!in_array($site, array_column($sites, 'value'), true)) {
        apiResponse(false, "You don't have access to this site.", null, 403);
    }
    if ($group === '') {
        apiResponse(true, EPP_APR_ASM_SCREEN, ['groups' => eppAprAsmGroups($site)]);
    }
    if ($dept === '') {
        apiResponse(true, EPP_APR_ASM_SCREEN, ['depts' => eppAprAsmDepts($site, $group)]);
    }
    apiResponse(true, EPP_APR_ASM_SCREEN, ['rows' => eppAprAsmEmployees($site, $group, $dept)]);
} catch (Throwable $e) {
    error_log("getAssessment: " . $e->getMessage());
    apiResponse(false, "Unable to load the assessment list.", null, 500);
}
