<?php
/*
 * PDO Entry: add an attachment (multipart).
 * Request:  POST { ref, kind: C | R | D } + file "document" (PDF, JPG, PNG, Word, Excel; up to 2 MB)
 * Response: the complaint, as getPdo.php?ref=
 * Only the holder, for their step's kind (C complaint: entry / HCS to QC; R HCS report: HCS to Marketing; D dispatch copy: closing).
 */

require_once __DIR__ . "/pdoCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

$storedPath = '';
try {
    eppPdoAccess($empCode);
    $in = !empty($_POST) ? $_POST : $data;
    $ref = mb_strtoupper(trim((string)($in['ref'] ?? '')));
    $kind = mb_strtoupper(trim((string)($in['kind'] ?? '')));
    $loaded = $ref === '' ? null : eppPdoLoad($ref, $empCode);
    if (!$loaded) {
        apiResponse(false, "Please save the PDO first.", null, 404);
    }
    if (!isset(EPP_PDO_DOC_KINDS[$kind]) || !in_array($kind, $loaded['docKinds'], true)) {
        apiResponse(false, "You can't add this attachment now.", null, 403);
    }
    $doc = eppPrcUploaded('document', array_keys(EPP_PRC_DOC_TYPES));
    if (!$doc) {
        apiResponse(false, "Please choose the document.", null, 400, ['document' => "Please choose the document."]);
    }
    $relativeDir = EPP_PDO_DOC_DIR . '/' . date('Y/m');
    $dir = documentRootPath($relativeDir);
    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
        throw new RuntimeException("Unable to create the folder " . $relativeDir);
    }
    $relativePath = $relativeDir . '/pdo_' . bin2hex(random_bytes(12)) . '.' . $doc['ext'];
    if (!move_uploaded_file($doc['tmp'], documentRootPath($relativePath))) {
        throw new RuntimeException("Unable to store the uploaded document.");
    }
    $storedPath = $relativePath;
    $b = [
        ':p_ref' => $ref, ':p_kind' => $kind, ':p_name' => mb_substr($doc['name'], 0, eppPdoSizes()['docName']),
        ':p_path' => $relativePath, ':p_by' => mb_substr(mb_strtoupper($empCode), 0, 10),
    ];
    eppTaskExec(
        "INSERT INTO BCS_PDO_DOC (ID, REF_NO, DOC_KIND, DOC_LABEL, DOC_PATH, CHG_ON, CHG_BY)
         VALUES (BCS_PDO_DOC_SEQ.NEXTVAL, :p_ref, :p_kind, :p_name, :p_path, SYSDATE, :p_by)",
        $b
    );
    oci_commit($sql___func___con);
    apiResponse(true, "Attachment uploaded.", eppPdoLoad($ref, $empCode));
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    if ($storedPath !== '' && is_file(documentRootPath($storedPath))) {
        @unlink(documentRootPath($storedPath));
    }
    error_log("savePdoDoc: " . $e->getMessage());
    apiResponse(false, "Unable to upload the attachment. Please try again.", null, 500);
}
