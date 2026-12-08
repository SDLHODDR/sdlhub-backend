<?php
/*
 * Opens a loan's document.
 * Request: GET ?loanNo=
 * The file path comes from the database, never from the request. Old EPP uploads
 * (assets/tran_doc/loan/...) open only when EPP_OLD_ROOT in .env points to the old EPP folder.
 */

require_once __DIR__ . "/loanCommon.php";

try {
    eppLoanAccess($empCode);
    $loanNo = trim((string)($_GET['loanNo'] ?? ''));
    if (!eppLoanGet($loanNo, eppLoanSite())) {
        apiResponse(false, "Loan not found.", null, 404);
    }
    $path = (string)(multiRec("SELECT DOC_URL FROM " . EPP_LOAN_TABLE . " WHERE TRIM(LOAN_NO) = :p_loan", [':p_loan' => $loanNo])[0]['DOC_URL'] ?? '');
    $fullPath = eppLoanDocPath(trim($path));
    if ($fullPath === '' || !is_file($fullPath)) {
        apiResponse(false, "This document is not available here.", null, 404);
    }
    $name = preg_replace('/[^A-Za-z0-9._-]/', '_', "loan_{$loanNo}." . pathinfo($fullPath, PATHINFO_EXTENSION));

    header_remove('Content-Type');
    header('Content-Type: ' . (mime_content_type($fullPath) ?: 'application/octet-stream'));
    header('Content-Length: ' . filesize($fullPath));
    header("Content-Disposition: inline; filename=\"{$name}\"");
    header('X-Content-Type-Options: nosniff');
    readfile($fullPath);
    exit;
} catch (Throwable $e) {
    error_log("viewLoanDocument: " . $e->getMessage());
    apiResponse(false, "Unable to open the document.", null, 500);
}
