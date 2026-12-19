<?php
/*
 * QC Order: add a document (the old Upload Document; multipart).
 * Request:  POST { no } + file "document" (PDF, JPG, PNG, Word, Excel; up to 2 MB)
 * Response: the order, as getQcOrder.php?no=
 * QC working on the order, or anyone with QC Order in the menu (also once completed), may add one.
 */

require_once __DIR__ . "/qcOrderCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

$storedPath = '';
try {
    $access = eppQcoAccess($empCode);
    $in = !empty($_POST) ? $_POST : $data;
    $no = mb_strtoupper(trim((string)($in['no'] ?? '')));
    $loaded = eppQcoLoad($no, $empCode, $access);
    if (!$loaded || $loaded['order']['site'] !== eppTaskSite()) {
        apiResponse(false, "QC order {$no} wasn't found for the chosen company.", null, 404);
    }
    if (!$loaded['canDocs']) {
        apiResponse(false, "You can't add documents to this QC order.", null, 403);
    }
    $doc = eppPrcUploaded('document', array_keys(EPP_PRC_DOC_TYPES));
    if (!$doc) {
        apiResponse(false, "Please choose the document.", null, 400, ['document' => "Please choose the document."]);
    }
    $relativeDir = EPP_QCO_DOC_DIR . '/' . date('Y/m');
    $dir = documentRootPath($relativeDir);
    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
        throw new RuntimeException("Unable to create the folder " . $relativeDir);
    }
    $relativePath = $relativeDir . '/qc_' . bin2hex(random_bytes(12)) . '.' . $doc['ext'];
    if (!move_uploaded_file($doc['tmp'], documentRootPath($relativePath))) {
        throw new RuntimeException("Unable to store the uploaded document.");
    }
    $storedPath = $relativePath;
    $b = [':p_no' => $no, ':p_name' => mb_substr($doc['name'], 0, eppQcoSizes()['docName']), ':p_path' => $relativePath];
    eppTaskExec("INSERT INTO BCS_QC_ORDER_DOC (QORDER_NO, DOC_LABEL, DOC_PATH) VALUES (:p_no, :p_name, :p_path)", $b);
    oci_commit($sql___func___con);
    apiResponse(true, "Document uploaded.", eppQcoLoad($no, $empCode, $access));
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    if ($storedPath !== '' && is_file(documentRootPath($storedPath))) {
        @unlink(documentRootPath($storedPath));
    }
    error_log("saveQcOrderDoc: " . $e->getMessage());
    apiResponse(false, "Unable to upload the document. Please try again.", null, 500);
}
