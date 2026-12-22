<?php
/*
 * Bluedart Remittance upload: POST { action: "upload", fileName, csv } (the CSV file's text). One transaction.
 * Response: { result {rows, saved, duplicates, reupload, skippedHeader}, rows, reupload }
 */

require_once __DIR__ . "/bluedartCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppBdrAccess($empCode, true);
    if ((string)($data['action'] ?? '') !== 'upload') {
        apiResponse(false, "Unknown action.", null, 400);
    }
    $name = trim((string)($data['fileName'] ?? ''));
    if ($name !== '' && strtolower(pathinfo($name, PATHINFO_EXTENSION)) !== 'csv') {
        apiResponse(false, "Only CSV files can be uploaded.", null, 400);
    }
    $csv = (string)($data['csv'] ?? '');
    if (trim($csv) === '') {
        apiResponse(false, "Please choose the CSV file.", null, 400);
    }
    $res = eppBdrUpload($csv, $empCode);
    oci_commit($sql___func___con);
    $msg = "{$res['saved']} remittance(s) saved"
        . ($res['duplicates'] ? ", " . count($res['duplicates']) . " already uploaded" : '')
        . ($res['reupload'] ? ", {$res['reupload']} to re-upload" : '') . '.';
    $out = ['result' => $res, 'rows' => eppBdrRows(), 'reupload' => eppBdrRows(true)];
    oci_rollback($sql___func___con);
    apiResponse(true, $msg, $out);
} catch (Throwable $e) {
    oci_rollback($sql___func___con);
    error_log("bluedartRemitAction: " . $e->getMessage());
    apiResponse(false, "Unable to upload the file. Please try again.", null, 500);
}
