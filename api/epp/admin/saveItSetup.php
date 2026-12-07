<?php
/*
 * Adds heads to a financial year + section (old it_return_setup_sv.php?saveData): a row each
 * (no limit yet). Heads already set up for the year + section are refused (the old page only
 * hid them from the list).
 * Request: POST { FY, SECTION, SUB_SECTION, heads: [ids] }
 * Response: { rows }. Field errors come back in `errors` (400).
 */

require_once __DIR__ . "/itSetupCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppItsAccess($empCode, true);
    $fy = trim((string)($data['FY'] ?? ''));
    $section = trim((string)($data['SECTION'] ?? ''));
    $sub = trim((string)($data['SUB_SECTION'] ?? ''));
    $heads = array_values(array_unique(array_filter(array_map(
        fn($h) => trim((string)$h),
        is_array($data['heads'] ?? null) ? $data['heads'] : []
    ))));
    $errors = [];
    if ($fy === '' || !in_array($fy, array_column(eppItsYears($empCode), 'value'), true)) {
        $errors['FY'] = "Please select the financial year.";
    }
    if ($section === '' || !in_array($section, array_column(eppItsSections(), 'value'), true)) {
        $errors['SECTION'] = "Please select the section.";
    }
    if ($sub !== '' && !in_array($sub, EPP_ITS_SUB_SECTIONS, true)) {
        $errors['SUB_SECTION'] = "Please select a valid sub section.";
    }
    if (!$heads) {
        $errors['heads'] = "Please select the heads.";
    } elseif (!isset($errors['FY']) && !isset($errors['SECTION'])
        && array_diff($heads, array_column(eppItsHeads($fy, $section), 'value'))) {
        $errors['heads'] = "Some of the heads are already set up for this year and section. Please select them again.";
    }
    eppVndStopOnErrors($errors);

    foreach ($heads as $head) {
        $binds = [':p_fy' => $fy, ':p_section' => $section, ':p_sub' => $sub !== '' ? $sub : null, ':p_head' => $head];
        eppTaskExec(
            "INSERT INTO " . EPP_ITS_TABLE . " (FY, SECTION, SUB_SECTION, HEAD) VALUES (:p_fy, :p_section, :p_sub, :p_head)",
            $binds
        );
    }
    oci_commit($sql___func___con);

    apiResponse(true, count($heads) . " head(s) added. Set their limits in the list below.", ['rows' => eppItsRows()]);
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("saveItSetup: " . $e->getMessage());
    apiResponse(false, "Unable to save. Please try again.", null, 500);
}
