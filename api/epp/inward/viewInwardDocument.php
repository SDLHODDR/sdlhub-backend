<?php
/*
 * Inward: opens a document of an active inward.
 * Request: GET ?id=<document id>
 * The file path comes from the database, never from the request. Files uploaded here are
 * under EPP_INW_DOC_DIR; old EPP uploads (assets/tran_doc/inward/...) open only when
 * EPP_OLD_ROOT in .env points to the old EPP folder on this server.
 */

require_once __DIR__ . "/inwardCommon.php";

try {
    $docId = (int)($_GET['id'] ?? 0);
    $rows = $docId > 0 ? multiRec(
        "SELECT D.DOC_NAME, D.DOC_PATH FROM BCS_INWARD_DOCS D JOIN BCS_INWARD I ON I.ID = D.INWARD_ID AND I.STATUS = 'A'
          WHERE D.ID = :p_id AND NVL(D.STATUS, 'A') <> 'D'",
        [':p_id' => $docId]
    ) : [];
    $doc = $rows[0] ?? null;
    if (!$doc) {
        apiResponse(false, "Document not found.", null, 404);
    }

    $path = str_replace('\\', '/', (string)$doc['DOC_PATH']);
    $fullPath = '';
    if (strpos($path, '..') === false) {
        if (strpos($path, EPP_INW_DOC_DIR . '/') === 0) {
            $fullPath = documentRootPath($path);
        } elseif (strpos($path, EPP_INW_DOC_LEGACY_DIR . '/') === 0 && !empty($_ENV['EPP_OLD_ROOT'])) {
            $fullPath = rtrim($_ENV['EPP_OLD_ROOT'], '/') . '/' . $path;
        }
    }
    if ($fullPath === '' || !is_file($fullPath)) {
        apiResponse(false, "This document is not available here.", null, 404);
    }

    $name = basename((string)($doc['DOC_NAME'] ?: $fullPath));
    if (!pathinfo($name, PATHINFO_EXTENSION)) {
        $name .= '.' . pathinfo($fullPath, PATHINFO_EXTENSION); // old names have no extension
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
    error_log("viewInwardDocument: " . $e->getMessage());
    apiResponse(false, "Unable to open the document.", null, 500);
}
