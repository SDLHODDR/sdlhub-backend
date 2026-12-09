<?php
/*
 * Opens a purchase receipt's document.
 * Request: GET ?id=<BCS_TRAN_DOC.ID>
 * The file path comes from the database, never from the request. Old EPP uploads (assets/tran_doc/tran_doc/...)
 * open only when EPP_OLD_ROOT in .env points to the old EPP folder.
 */

require_once __DIR__ . "/prcCommon.php";

try {
    eppPrcAccess($empCode);
    $id = trim((string)($_GET['id'] ?? ''));
    $doc = ctype_digit($id) ? (multiRec(
        "SELECT D.DOC_NAME, D.DOC_PATH, R.SITE_CODE FROM BCS_TRAN_DOC D JOIN BCS_PO_RECEIPT R ON R.TRAN_ID = D.TRAN_ID
          WHERE D.ID = TO_NUMBER(:p_id) AND D.TRAN_SER = 'P-RCP'",
        [':p_id' => $id]
    )[0] ?? null) : null;
    if (!$doc || trim((string)$doc['SITE_CODE']) !== eppTaskSite()) {
        apiResponse(false, "Document not found.", null, 404);
    }
    $fullPath = eppPrcDocPath(trim((string)$doc['DOC_PATH']));
    if ($fullPath === '' || !is_file($fullPath)) {
        apiResponse(false, "This document is not available here.", null, 404);
    }
    $name = preg_replace('/[^A-Za-z0-9._-]/', '_', trim((string)$doc['DOC_NAME']) . '.' . pathinfo($fullPath, PATHINFO_EXTENSION));

    header_remove('Content-Type');
    header('Content-Type: ' . (mime_content_type($fullPath) ?: 'application/octet-stream'));
    header('Content-Length: ' . filesize($fullPath));
    header("Content-Disposition: inline; filename=\"{$name}\"");
    header('X-Content-Type-Options: nosniff');
    readfile($fullPath);
    exit;
} catch (Throwable $e) {
    error_log("viewPoReceiptDoc: " . $e->getMessage());
    apiResponse(false, "Unable to open the document.", null, 500);
}
