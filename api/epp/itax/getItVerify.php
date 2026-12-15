<?php
/*
 * Income Tax Verify: the page's data.
 * Request:  GET ?fy=   (empty: the current accounting year, else the newest)
 * Response: { years, fy, rows: [{code, name, site, regime, gross, summaryUrl, files, remarks, verified}] }
 */

require_once __DIR__ . "/itaxCommon.php";

eppItemAccess($empCode, EPP_ITV_PROC, EPP_ITV_SCREEN);
try {
    $years = eppItvYears();
    $fy = trim((string)($_GET['fy'] ?? ''));
    if ($fy === '') {
        $cur = eppItCurrentFy();
        $fy = in_array($cur, $years, true) ? $cur : ($years[0] ?? '');
    } elseif (!in_array($fy, $years, true)) {
        apiResponse(false, "Please select a financial year.", null, 400, ['fy' => "Please select a financial year."]);
    }
    apiResponse(true, EPP_ITV_SCREEN, [
        'years' => array_map(fn($y) => ['value' => $y, 'label' => $y], $years),
        'fy'    => $fy,
        'rows'  => $fy !== '' ? eppItvRows($fy, $empCode) : [],
    ]);
} catch (Throwable $e) {
    error_log("getItVerify: " . $e->getMessage());
    apiResponse(false, "Unable to load the income tax list.", null, 500);
}
