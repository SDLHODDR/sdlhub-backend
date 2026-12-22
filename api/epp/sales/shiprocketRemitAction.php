<?php
/*
 * Shiprocket Remittance upload (EPP administrators only): POST { action: "upload", fileName, csv } (the file's text).
 * One transaction. Response: { rows, saved, crfIds, skipped [{line, reason}] }
 */

require_once __DIR__ . "/shiprocketCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppSprAccess($empCode, true);
    if (!eppSprCanUpload($empCode)) {
        apiResponse(false, "Only EPP administrators can upload Shiprocket remittances.", null, 403);
    }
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
    $res = eppSprUpload($csv, $empCode);
    oci_commit($sql___func___con);
    $msg = "{$res['saved']} remittance row(s) saved for {$res['crfIds']} CRF id(s)"
        . ($res['skipped'] ? ", " . count($res['skipped']) . " row(s) skipped" : '') . '.';
    apiResponse(true, $msg, $res);
} catch (Throwable $e) {
    oci_rollback($sql___func___con);
    error_log("shiprocketRemitAction: " . $e->getMessage());
    apiResponse(false, "Unable to upload the file. Please try again.", null, 500);
}
