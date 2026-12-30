<?php
/*
 * Opens a PDO attachment.
 * Request: GET ?id=<BCS_PDO_DOC.ID>
 * The file path comes from the database, never from the request.
 */

require_once __DIR__ . "/pdoCommon.php";

try {
    eppPdoAccess($empCode);
    $id = trim((string)($_GET['id'] ?? ''));
    $doc = ctype_digit($id) ? (multiRec(
        "SELECT DOC_LABEL, DOC_PATH FROM BCS_PDO_DOC WHERE ID = TO_NUMBER(:p_id)",
        [':p_id' => $id]
    )[0] ?? null) : null;
    if (!$doc) {
        apiResponse(false, "Attachment not found.", null, 404);
    }
    $fullPath = eppPdoDocPath(trim((string)$doc['DOC_PATH']));
    if ($fullPath === '' || !is_file($fullPath)) {
        apiResponse(false, "This attachment is not available here.", null, 404);
    }
    $name = preg_replace('/[^A-Za-z0-9._-]/', '_', (trim((string)$doc['DOC_LABEL']) ?: 'document') . '.' . pathinfo($fullPath, PATHINFO_EXTENSION));

    header_remove('Content-Type');
    header('Content-Type: ' . (mime_content_type($fullPath) ?: 'application/octet-stream'));
    header('Content-Length: ' . filesize($fullPath));
    header("Content-Disposition: inline; filename=\"{$name}\"");
    header('X-Content-Type-Options: nosniff');
    readfile($fullPath);
    exit;
} catch (Throwable $e) {
    error_log("viewPdoDoc: " . $e->getMessage());
    apiResponse(false, "Unable to open the attachment.", null, 500);
}
