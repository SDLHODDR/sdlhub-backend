<?php
/*
 * Reads an uploaded CSV file (employee code, amount; a heading line is skipped) and returns its
 * rows checked, without saving (old upload_adcode_data.php?getData).
 * Request: multipart/form-data { period, adCode, file }
 * Response: { period, adCode, rows: [{line, code, typed, name, amount, ok, message, current}] }
 */

require_once __DIR__ . "/monthAdCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppMadAccess($empCode);
    [$period, $adCode] = eppMadPick($_POST);

    $file = $_FILES['file'] ?? null;
    $error = $file['error'] ?? UPLOAD_ERR_NO_FILE;
    $fail = fn($msg) => apiResponse(false, $msg, null, 400, ['file' => $msg]);
    if (!$file || $error === UPLOAD_ERR_NO_FILE) {
        $fail("Please choose the CSV file.");
    }
    if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE || ($file['size'] ?? 0) > EPP_MAD_MAX_BYTES) {
        $fail("The file must not be larger than 2 MB.");
    }
    $tmp = (string)($file['tmp_name'] ?? '');
    if ($error !== UPLOAD_ERR_OK || !is_uploaded_file($tmp)) {
        $fail("The file could not be uploaded. Please try again.");
    }
    if (strtolower(pathinfo(basename((string)$file['name']), PATHINFO_EXTENSION)) !== 'csv') {
        $fail("Please upload a .csv file.");
    }

    $rows = [];
    $handle = fopen($tmp, 'r');
    $line = 0;
    while (($cells = fgetcsv($handle, 0, ',', '"', '\\')) !== false) {
        $line++;
        $code = trim((string)($cells[0] ?? ''));
        if ($line === 1) {
            $code = preg_replace('/^\xEF\xBB\xBF/', '', $code); // Excel's byte-order mark
        }
        $amount = trim((string)($cells[1] ?? ''));
        if ($code === '' && $amount === '') {
            continue; // blank line
        }
        if ($line === 1 && eppMadAmount($amount) === null) {
            continue; // heading
        }
        $rows[] = ['line' => $line, 'code' => $code, 'amount' => $amount];
        if (count($rows) > EPP_MAD_MAX_ROWS) {
            fclose($handle);
            $fail("The file can have at most " . EPP_MAD_MAX_ROWS . " rows.");
        }
    }
    fclose($handle);
    if (!$rows) {
        $fail("The file has no rows.");
    }

    apiResponse(true, "OK", ['period' => $period, 'adCode' => $adCode, 'rows' => eppMadCheck($rows, $period, $adCode)]);
} catch (Throwable $e) {
    error_log("previewMonthAd: " . $e->getMessage());
    apiResponse(false, "Unable to read the file. Please try again.", null, 500);
}
