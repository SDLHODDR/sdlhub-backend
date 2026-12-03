<?php
/*
 * Development Portal: opens a document of a point the user may see.
 * Request: GET ?id=<document id>
 * The file path comes from the database, never from the request. Files uploaded here are
 * under DEV_DOC_DIR; old EPP uploads (assets/tran_doc/devlop_portal/...) open only when
 * EPP_OLD_ROOT in .env points to the old EPP folder on this server.
 */

require_once __DIR__ . "/devPortalCommon.php";

try {
    $docId = (int)($_GET['id'] ?? 0);
    $rows = $docId > 0 ? multiRec(
        "SELECT QID, DOC_LABEL, DOC_PATH FROM BCS_SUPPORT_Q_LOGDOC WHERE ID = :p_id",
        [':p_id' => $docId]
    ) : [];
    $doc = $rows[0] ?? null;
    if (!$doc) {
        apiResponse(false, "Document not found.", null, 404);
    }
    devQuestion($empCode, $doc['QID']); // 404 unless the user may see the point

    $path = (string)$doc['DOC_PATH'];
    $fullPath = '';
    if (strpos($path, '..') === false) {
        if (strpos($path, DEV_DOC_DIR . '/') === 0) {
            $fullPath = documentRootPath($path);
        } elseif (strpos($path, DEV_DOC_LEGACY_DIR . '/') === 0 && !empty($_ENV['EPP_OLD_ROOT'])) {
            $fullPath = rtrim($_ENV['EPP_OLD_ROOT'], '/') . '/' . $path;
        }
    }
    if ($fullPath === '' || !is_file($fullPath)) {
        apiResponse(false, "This document is not available here.", null, 404);
    }

    $name = basename((string)($doc['DOC_LABEL'] ?: $fullPath));
    if (!pathinfo($name, PATHINFO_EXTENSION)) {
        $name .= '.' . pathinfo($fullPath, PATHINFO_EXTENSION); // old labels have no extension
    }
    $asciiName = preg_replace('/[^A-Za-z0-9._-]/', '_', $name);

    header_remove('Content-Type');
    header('Content-Type: ' . (mime_content_type($fullPath) ?: 'application/octet-stream'));
    header('Content-Length: ' . filesize($fullPath));
    header("Content-Disposition: inline; filename=\"{$asciiName}\"; filename*=UTF-8''" . rawurlencode($name));
    header('X-Content-Type-Options: nosniff');
    readfile($fullPath);
    exit;
} catch (Throwable $e) {
    error_log("viewDevPortalDocument: " . $e->getMessage());
    apiResponse(false, "Unable to open the document.", null, 500);
}
