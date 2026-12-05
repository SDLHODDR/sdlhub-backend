<?php
/*
 * GET ?file=uploads/member_document/00575_x.jpeg
 * Streams a profile change request upload (bank, family member, address proof)
 * for the HRMS approval screens.
 *
 * Logged-in users only, and only files inside the profile upload folders
 * (config/path.php). Everything else under DOCUMENT_ROOT (income tax, careers,
 * temp files) is never served from here.
 */

require_once __DIR__ . '/../config/session.php';
require_once __DIR__ . '/../config/path.php';

function viewDocumentFail(int $code, string $message): void
{
    http_response_code($code);
    header('Content-Type: text/plain; charset=UTF-8');
    exit($message);
}

if (empty($_SESSION['emp_code'])) {
    viewDocumentFail(401, 'Your session has ended. Please log in again.');
}
session_write_close();

$relativePath = ltrim((string)($_GET['file'] ?? ''), '/');
if ($relativePath === '') {
    viewDocumentFail(400, 'File path is required.');
}

// Resolve the real path (no "..", no symlinks out) and keep it inside the allowed folders.
$fullFilePath = realpath(documentRootPath($relativePath));
$allowed = false;
foreach ([BANK_DOCS_DIR, MEMBER_DOCS_DIR, ADDRESS_PROOF_DIR] as $dir) {
    $base = realpath(documentRootPath($dir));
    if ($base !== false && $fullFilePath !== false && strpos($fullFilePath, $base . '/') === 0) {
        $allowed = true;
        break;
    }
}

if (!$allowed || !is_file($fullFilePath)) {
    viewDocumentFail(404, 'File not found.');
}

$mimeType = mime_content_type($fullFilePath) ?: 'application/octet-stream';
header('Content-Type: ' . $mimeType);
header('Content-Length: ' . filesize($fullFilePath));
header('Content-Disposition: inline; filename="' . basename($fullFilePath) . '"');
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');

readfile($fullFilePath);
exit;
