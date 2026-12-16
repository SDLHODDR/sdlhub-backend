<?php
require_once __DIR__ . "/../../config/session.php";
require_once __DIR__ . "/../../config/path.php"; // also loads env.php; profilePhotoFiles()
require_once __DIR__ . "/../../cors.php";
require_once __DIR__ . "/../../config/utils.php";

header("Content-Type: application/json");

try {

    /* ===========================================
       SESSION VALIDATION
    =========================================== */

    $empCode = $_SESSION['emp_code'] ?? '';

    if (empty($empCode)) {
        apiResponse(false, "Unauthorized access.", null, 401);
    }

    /* ===========================================
       FILE VALIDATION
    =========================================== */

    $upload = $_FILES['profile_image'] ?? null;
    if (!$upload || ($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        $code = $upload['error'] ?? UPLOAD_ERR_NO_FILE;
        if ($code === UPLOAD_ERR_INI_SIZE || $code === UPLOAD_ERR_FORM_SIZE) {
            apiResponse(false, "The image is too large for the server's upload limit.", null, 400);
        }
        if ($code !== UPLOAD_ERR_NO_FILE) {
            error_log("uploadProfileImage: PHP upload error code {$code} for {$empCode}");
        }
        apiResponse(false, $code === UPLOAD_ERR_NO_FILE ? "No file uploaded." : "The image could not be received. Please try again.", null, 400);
    }

    if ($upload['size'] > 5 * 1024 * 1024) {
        apiResponse(false, "Profile image cannot exceed 5 MB.", null, 400);
    }

    // Must really be an image (it is saved in a public folder), not just named like one.
    // The real type decides the extension, whatever the uploaded file was called.
    $info = @getimagesize($upload['tmp_name']);
    $extension = [
        IMAGETYPE_JPEG => 'jpg',
        IMAGETYPE_PNG  => 'png',
        IMAGETYPE_GIF  => 'gif',
        IMAGETYPE_WEBP => 'webp',
    ][$info[2] ?? 0] ?? null;
    if ($extension === null) {
        apiResponse(false, "Please choose a JPG, PNG, GIF or WebP image.", null, 400);
    }

    /* ===========================================
       FOLDER: must exist and be writable by the web server user
    =========================================== */

    $uploadDir = rtrim($_ENV["PUBLIC_PATH"], "/") . "/profiles/";
    $phpUser = function_exists('posix_geteuid') && function_exists('posix_getpwuid')
        ? (posix_getpwuid(posix_geteuid())['name'] ?? 'unknown')
        : get_current_user();

    if (!is_dir($uploadDir) && !@mkdir($uploadDir, 0775, true) && !is_dir($uploadDir)) {
        error_log("uploadProfileImage: cannot create folder {$uploadDir} (PHP runs as {$phpUser})");
        apiResponse(false, "Profile photos folder is missing on the server. Please contact IT.", null, 500);
    }
    if (!is_writable($uploadDir)) {
        error_log("uploadProfileImage: folder {$uploadDir} is not writable by {$phpUser}");
        apiResponse(false, "Profile photos folder is not writable on the server. Please contact IT.", null, 500);
    }

    /* ===========================================
       SAVE IMAGE
    =========================================== */

    $fileName = trim($empCode) . "." . $extension;
    $filePath = $uploadDir . $fileName;

    // An older photo owned by another user (e.g. copied in by a deploy) cannot be overwritten in place.
    if (is_file($filePath) && !is_writable($filePath)) {
        if (!@unlink($filePath)) {
            error_log("uploadProfileImage: cannot replace {$filePath} (not writable by {$phpUser})");
            apiResponse(false, "Your old profile photo cannot be replaced on the server. Please contact IT.", null, 500);
        }
    }

    if (!move_uploaded_file($upload['tmp_name'], $filePath)) {
        $err = error_get_last()['message'] ?? 'unknown';
        error_log("uploadProfileImage: move to {$filePath} failed as {$phpUser}: {$err}");
        apiResponse(false, "Failed to upload profile image.", null, 500);
    }
    @chmod($filePath, 0664);

    // One photo per employee: remove the earlier one when it had another extension
    // (if that fails, the new photo is still the one shown: the newest wins).
    clearstatcache();
    foreach (profilePhotoFiles($empCode) as $oldFile) {
        if (basename($oldFile) !== $fileName && !@unlink($oldFile)) {
            error_log("uploadProfileImage: cannot delete the earlier photo {$oldFile}");
        }
    }

    /* ===========================================
       BUILD IMAGE URL
    =========================================== */

    $imageUrl = rtrim($_ENV["PROFILES_URL"], "/")
        . "/"
        . $fileName
        . "?v="
        . filemtime($filePath);

    // The header photo comes from the session (session_check.php): keep it current, so
    // a page refresh shows the new photo too, not only the next login.
    $_SESSION['profile_image'] = $imageUrl;

    apiResponse(
        true,
        "Profile image uploaded successfully.",
        [
            "image" => $imageUrl
        ]
    );

} catch (Throwable $e) {

    error_log("uploadProfileImage: " . $e->getMessage());

    apiResponse(false, "Unable to upload profile image.", null, 500);
}