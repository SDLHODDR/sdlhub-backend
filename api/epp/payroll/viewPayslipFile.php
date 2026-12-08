<?php
/*
 * Opens a generated payslip PDF.
 * Request: GET ?period&file (a name from Get Data; only payslip names are accepted)
 */

require_once __DIR__ . "/payslipGenCommon.php";

try {
    eppPsgAccess($empCode);
    $period = trim((string)($_GET['period'] ?? ''));
    $file = trim((string)($_GET['file'] ?? ''));
    $path = eppPsgFilePath($period, $file);
    if ($path === '' || !is_file($path)) {
        apiResponse(false, "This payslip is not available.", null, 404);
    }
    header_remove('Content-Type');
    header('Content-Type: application/pdf');
    header('Content-Length: ' . filesize($path));
    header("Content-Disposition: inline; filename=\"{$file}\"");
    header('X-Content-Type-Options: nosniff');
    readfile($path);
    exit;
} catch (Throwable $e) {
    error_log("viewPayslipFile: " . $e->getMessage());
    apiResponse(false, "Unable to open the payslip.", null, 500);
}
