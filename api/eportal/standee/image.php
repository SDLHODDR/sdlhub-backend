<?php
/*
 * GET ?id= -> a Standee Image Master image, only while it is on the board.
 * The file name comes from the database row (basename only), never from the request.
 */
require_once __DIR__ . "/standeeCommon.php";

$id = (string)($_GET['id'] ?? '');
if (!ctype_digit($id)) {
    http_response_code(400);
    exit;
}

$row = singRec("SELECT FILE_PATH FROM EPT_STANDEE_IMG WHERE ID = :id AND " . STANDEE_IMAGE_ACTIVE, [':id' => $id]);
$name = basename((string)($row['FILE_PATH'] ?? ''));
$file = rtrim((string)$_ENV['STANDEE_PATH'], '/') . '/' . $name;
if ($name === '' || !is_file($file)) {
    http_response_code(404);
    exit;
}

$mime = @getimagesize($file)['mime'] ?? '';
if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true)) {
    http_response_code(415);
    exit;
}

header('Content-Type: ' . $mime);
header('Content-Length: ' . filesize($file));
header('Cache-Control: public, max-age=3600');
header('X-Content-Type-Options: nosniff');
readfile($file);
