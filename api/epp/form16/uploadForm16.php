<?php
/*
 * Form 16 Upload - Mail: Upload File (old form16_sv.php?fileupload). A PDF is kept as it is
 * named; a ZIP's PDFs are extracted (by file name, without folders). Same names are replaced.
 * Request:  POST multipart { DOC_PATH }
 * Response: { saved: [file names] }
 */

require_once __DIR__ . "/form16Common.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}
eppItemAccess($empCode, EPP_F16_PROC, EPP_F16_SCREEN, null, true);

$files = eppUploadFiles('DOC_PATH', EPP_F16_UPLOAD_TYPES, 1);
if (!$files) {
    apiResponse(false, "Please choose a PDF or ZIP file.", null, 400, ['DOC_PATH' => "Please choose a PDF or ZIP file."]);
}
$f = $files[0];
$safe = fn($n) => preg_replace('/[^A-Za-z0-9._ -]/', '_', basename(str_replace('\\', '/', $n)));

try {
    $dir = documentRootPath(eppF16Dir(eppF16Year()));
    $saved = [];
    if ($f['ext'] === 'pdf') {
        $name = $safe($f['name']);
        if (!move_uploaded_file($f['tmp'], "{$dir}/{$name}")) {
            throw new RuntimeException("Unable to store the uploaded file.");
        }
        $saved[] = $name;
    } else {
        $zip = new ZipArchive();
        if ($zip->open($f['tmp']) !== true) {
            apiResponse(false, "The ZIP file could not be opened.", null, 400, ['DOC_PATH' => "The ZIP file could not be opened."]);
        }
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entry = (string)$zip->getNameIndex($i);
            $name = $safe($entry);
            if (substr($entry, -1) === '/' || strtolower(pathinfo($name, PATHINFO_EXTENSION)) !== 'pdf' || $name === '' || $name[0] === '.') {
                continue;
            }
            $content = $zip->getFromIndex($i);
            if ($content === false || strncmp($content, '%PDF', 4) !== 0) {
                continue;
            }
            if (file_put_contents("{$dir}/{$name}", $content) === false) {
                throw new RuntimeException("Unable to store {$name}.");
            }
            $saved[] = $name;
        }
        $zip->close();
        if (!$saved) {
            apiResponse(false, "The ZIP file has no PDF files.", null, 400, ['DOC_PATH' => "The ZIP file has no PDF files."]);
        }
    }
    apiResponse(true, count($saved) . " file(s) uploaded successfully.", ['saved' => $saved]);
} catch (Throwable $e) {
    error_log("uploadForm16: " . $e->getMessage());
    apiResponse(false, "Unable to upload the file.", null, 500);
}
