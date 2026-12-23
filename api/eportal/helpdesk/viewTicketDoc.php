<?php
/*
 * Opens a file attached to a helpdesk ticket.
 * Request: GET ?id=<ept_hd_ticket_doc.id>
 * For the raiser (not internal files) and the desk (manager, assignee, admins).
 * The path comes from the database, never from the request.
 */

require_once __DIR__ . "/hdCommon.php";

try {
    $me = (string)$empCode;
    $docId = (string)($_GET['id'] ?? '');
    $doc = preg_match('/^\d{1,15}$/', $docId)
        ? plainRec(singRec("SELECT TICKET_ID, FILE_NAME, FILE_PATH, INTERNAL FROM EPT_HD_TICKET_DOC WHERE ID = :id AND STATUS = 'A'", [':id' => $docId]) ?: [])
        : [];
    if (!$doc) {
        apiResponse(false, "File not found.", null, 404);
    }
    $t = hdTicketFor((string)$doc['TICKET_ID'], $me);   // 404 when not theirs
    if ($doc['INTERNAL'] === 'Y' && !hdIsDesk($t['_roles'])) {
        apiResponse(false, "File not found.", null, 404);
    }
    $path = (string)$doc['FILE_PATH'];
    $full = documentRootPath($path);
    if (strpos($path, HD_DOC_DIR . '/') !== 0 || strpos($path, '..') !== false || !is_file($full)) {
        apiResponse(false, "File not found.", null, 404);
    }
    $name = $doc['FILE_NAME'] ?: basename($full);
    $ascii = preg_replace('/[^A-Za-z0-9._-]/', '_', $name);
    header_remove('Content-Type');
    header('Content-Type: ' . (mime_content_type($full) ?: 'application/octet-stream'));
    header('Content-Length: ' . filesize($full));
    header("Content-Disposition: inline; filename=\"{$ascii}\"; filename*=UTF-8''" . rawurlencode($name));
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store');
    readfile($full);
    exit;
} catch (Throwable $e) {
    error_log("helpdesk viewTicketDoc: " . $e->getMessage());
    apiResponse(false, "Unable to open the file.", null, 500);
}
