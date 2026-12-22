<?php
/*
 * Uploaded documents of the EPP screens (Address Book photo, ticket / bill documents):
 * checked by extension and content type, stored under uploads/epp/<folder>/YYYY/MM with a
 * random name, and opened only by the path saved in the database.
 * Old EPP uploads (assets/tran_doc/...) are read from EPP_OLD_ROOT (the old EPP folder) when it
 * is set; otherwise those under assets/tran_doc/ are fetched from the old EPP site (EPP_OLD_URL).
 */

require_once __DIR__ . "/../../config/path.php"; // DOCUMENT_ROOT, documentRootPath()

// Folders of the old EPP whose files open from EPP_OLD_ROOT (uploads, insurance documents, Form 16).
const EPP_UPLOAD_OLD_DIRS = ['assets/tran_doc/', 'assets/insurance_doc/', 'reports/tcpdf/temp_file/form16/'];
const EPP_UPLOAD_MAX_BYTES = 2 * 1024 * 1024; // PHP upload_max_filesize on this server is 2M
const EPP_UPLOAD_IMAGES = [
    'jpg'  => ['image/jpeg'],
    'jpeg' => ['image/jpeg'],
    'png'  => ['image/png'],
];
const EPP_UPLOAD_DOCS = EPP_UPLOAD_IMAGES + [
    'pdf'  => ['application/pdf'],
    'doc'  => ['application/msword', 'application/vnd.ms-office', 'application/octet-stream'],
    'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip', 'application/octet-stream'],
    'xls'  => ['application/vnd.ms-excel', 'application/vnd.ms-office', 'application/octet-stream'],
    'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip', 'application/octet-stream'],
];

/**
 * The uploaded files of $field (one or many), checked; [] when none.
 * Each: ['tmp', 'ext', 'name' (original base name)]. Stops with a field error when one is not allowed.
 */
function eppUploadFiles(string $field, array $types = EPP_UPLOAD_DOCS, int $max = 10): array
{
    $f = $_FILES[$field] ?? null;
    if (!$f) {
        return [];
    }
    $list = [];
    if (is_array($f['name'])) {
        foreach ($f['name'] as $i => $n) {
            $list[] = ['name' => $n, 'tmp_name' => $f['tmp_name'][$i], 'error' => $f['error'][$i], 'size' => $f['size'][$i]];
        }
    } else {
        $list[] = $f;
    }
    $list = array_values(array_filter($list, fn($x) => ($x['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE));
    if (count($list) > $max) {
        apiResponse(false, "At most {$max} files at a time.", null, 400, [$field => "At most {$max} files at a time."]);
    }
    $exts = strtoupper(implode(', ', array_keys($types)));
    $tooBig = "A file must not be larger than 2 MB.";
    $allowed = "Only {$exts} files are allowed.";
    $out = [];
    foreach ($list as $file) {
        $error = $file['error'];
        if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE || ($file['size'] ?? 0) > EPP_UPLOAD_MAX_BYTES) {
            apiResponse(false, $tooBig, null, 400, [$field => $tooBig]);
        }
        $tmp = (string)($file['tmp_name'] ?? '');
        if ($error !== UPLOAD_ERR_OK || !is_uploaded_file($tmp)) {
            apiResponse(false, "The file could not be uploaded. Please try again.", null, 400, [$field => "The file could not be uploaded."]);
        }
        $base = basename(str_replace('\\', '/', (string)$file['name']));
        $ext = strtolower(pathinfo($base, PATHINFO_EXTENSION));
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($tmp) ?: '';
        if (!isset($types[$ext]) || !in_array($mime, $types[$ext], true)) {
            apiResponse(false, $allowed, null, 400, [$field => $allowed]);
        }
        $out[] = ['tmp' => $tmp, 'ext' => $ext, 'name' => $base];
    }
    return $out;
}

/** Stores a checked file under uploads/epp/<folder>/YYYY/MM; returns its path (relative to DOCUMENT_ROOT). */
function eppUploadStore(array $file, string $folder, string $prefix): string
{
    $relativeDir = "uploads/epp/{$folder}/" . date('Y/m');
    $dir = documentRootPath($relativeDir);
    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
        throw new RuntimeException("Unable to create the folder " . $relativeDir);
    }
    $relativePath = $relativeDir . '/' . $prefix . bin2hex(random_bytes(6)) . '.' . $file['ext'];
    if (!move_uploaded_file($file['tmp'], documentRootPath($relativePath))) {
        throw new RuntimeException("Unable to store the uploaded file.");
    }
    return $relativePath;
}

/** Removes files this server stored (after a failed save, or a deleted document). */
function eppUploadDelete(array $paths): void
{
    foreach ($paths as $path) {
        $path = (string)$path;
        if (strpos($path, 'uploads/epp/') === 0 && strpos($path, '..') === false && is_file(documentRootPath($path))) {
            @unlink(documentRootPath($path));
        }
    }
}

const EPP_UPLOAD_OLD_URL_DIR = 'assets/tran_doc/'; // what may be fetched from the old EPP site
const EPP_UPLOAD_OLD_URL_MAX = 25 * 1024 * 1024;

/** The old EPP site's address of an old upload ('' when it isn't one, or EPP_OLD_URL is not set). */
function eppUploadOldUrl(string $path): string
{
    $path = trim($path);
    $base = trim((string)($_ENV['EPP_OLD_URL'] ?? ''));
    if ($base === '' || strpos($path, EPP_UPLOAD_OLD_URL_DIR) !== 0 || strpos($path, '..') !== false || strpos($path, '\\') !== false) {
        return '';
    }
    return rtrim($base, '/') . '/' . implode('/', array_map('rawurlencode', explode('/', $path)));
}

/** Whether a saved file can be opened: on this server, or an old upload on the old EPP site. */
function eppUploadAvailable(string $path): bool
{
    $full = eppUploadFullPath($path);
    return ($full !== '' && is_file($full)) || eppUploadOldUrl($path) !== '';
}

/** Sends an old upload fetched from the old EPP site (stops); false when it couldn't be fetched. */
function eppUploadSendOld(string $path, string $name): bool
{
    $url = eppUploadOldUrl($path);
    if ($url === '' || !function_exists('curl_init')) {
        return false;
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 60, CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_MAXFILESIZE => EPP_UPLOAD_OLD_URL_MAX,
    ]);
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if (!is_string($body) || $code !== 200 || $body === '') {
        error_log("eppUploadSendOld: {$url} -> HTTP {$code} {$err}");
        return false;
    }
    $type = (new finfo(FILEINFO_MIME_TYPE))->buffer($body) ?: 'application/octet-stream';
    if (stripos($type, 'text/html') === 0) { // the old site's error / login page, not the file
        error_log("eppUploadSendOld: {$url} -> an HTML page");
        return false;
    }
    $name = preg_replace('/[^A-Za-z0-9._-]/', '_', $name) ?: 'document';
    if (pathinfo($name, PATHINFO_EXTENSION) === '') {
        $name .= '.' . strtolower(pathinfo($path, PATHINFO_EXTENSION));
    }
    header_remove('Content-Type');
    header('Content-Type: ' . $type);
    header('Content-Length: ' . strlen($body));
    header("Content-Disposition: inline; filename=\"{$name}\"");
    header('X-Content-Type-Options: nosniff');
    echo $body;
    exit;
}

/** The full path of a saved file ('' when it isn't on this server). */
function eppUploadFullPath(string $path): string
{
    $path = trim($path);
    if ($path === '' || strpos($path, '..') !== false) {
        return '';
    }
    if (strpos($path, 'uploads/epp/') === 0) {
        return documentRootPath($path);
    }
    foreach (EPP_UPLOAD_OLD_DIRS as $dir) {
        if (strpos($path, $dir) === 0 && !empty($_ENV['EPP_OLD_ROOT'])) {
            return rtrim($_ENV['EPP_OLD_ROOT'], '/') . '/' . $path;
        }
    }
    return '';
}

/** Sends a saved file inline (stops). */
function eppUploadSend(string $path, string $name): void
{
    $full = eppUploadFullPath($path);
    if ($full === '' || !is_file($full)) {
        eppUploadSendOld($path, $name); // an old EPP upload: from the old EPP site
        apiResponse(false, "This file is not available here.", null, 404);
    }
    $name = preg_replace('/[^A-Za-z0-9._-]/', '_', $name) ?: 'document';
    if (pathinfo($name, PATHINFO_EXTENSION) === '') {
        $name .= '.' . pathinfo($full, PATHINFO_EXTENSION);
    }
    header_remove('Content-Type');
    header('Content-Type: ' . (mime_content_type($full) ?: 'application/octet-stream'));
    header('Content-Length: ' . filesize($full));
    header("Content-Disposition: inline; filename=\"{$name}\"");
    header('X-Content-Type-Options: nosniff');
    readfile($full);
    exit;
}
