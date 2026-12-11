<?php
/*
 * GET ?id=  -> the standee image of EPT_STANDEE_IMG.ID (preview in the Standee Image Master).
 * Only for users with that page. The file name comes from the database row (basename only),
 * never from the request, so no other file can be read.
 */
require_once __DIR__ . "/mastersCommon.php";

mastersRequireMenu('eportal/standee-image-master', $empCode);
session_write_close();

$id = (string)($_GET['id'] ?? '');
if (!ctype_digit($id)) {
    http_response_code(400);
    exit;
}

$row = singRec("SELECT FILE_PATH FROM EPT_STANDEE_IMG WHERE ID = :id", [':id' => $id]);
$name = basename((string)($row['FILE_PATH'] ?? ''));
$file = rtrim((string)$_ENV['STANDEE_PATH'], '/') . '/' . $name;

if ($name === '' || !is_file($file)) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=UTF-8');
    exit('Image not found on this server.');
}

$info = @getimagesize($file);
$mime = $info['mime'] ?? '';
if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true)) {
    http_response_code(415);
    exit;
}

header('Content-Type: ' . $mime);
header('Content-Length: ' . filesize($file));
header('Cache-Control: private, max-age=300');
header('X-Content-Type-Options: nosniff');
readfile($file);
exit;
