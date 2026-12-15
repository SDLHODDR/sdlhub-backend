<?php
/*
 * Opens a Form 16 file of the year by its name (?file=); the folder is chosen here.
 */

require_once __DIR__ . "/form16Common.php";

eppItemAccess($empCode, EPP_F16_PROC, EPP_F16_SCREEN);
try {
    $name = (string)($_GET['file'] ?? '');
    $files = eppF16Files(eppF16Year());
    if (!isset($files[$name])) {
        apiResponse(false, "File not found.", null, 404);
    }
    eppUploadSend($files[$name], $name);
} catch (Throwable $e) {
    error_log("viewForm16: " . $e->getMessage());
    apiResponse(false, "Unable to open the file.", null, 500);
}
