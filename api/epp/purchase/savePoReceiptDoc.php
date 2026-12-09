<?php
/*
 * Purchase Receipt: add a document to an authorized receipt (the old Upload Document; multipart).
 * Request:  POST { tranId } + file "document" (PDF, JPG, PNG, Word, Excel; up to 2 MB)
 * Response: as getPoReceipt.php's { receipt, items, docs }
 */

require_once __DIR__ . "/prcCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

$storedPath = '';
try {
    eppPrcAccess($empCode, true);
    $site = eppPoSite();
    $in = !empty($_POST) ? $_POST : $data;
    $tranId = mb_strtoupper(trim((string)($in['tranId'] ?? '')));
    $r = eppPrcRow($tranId);
    if (!$r || trim((string)$r['SITE_CODE']) !== $site) {
        apiResponse(false, "Receipt {$tranId} wasn't found for the chosen company.", null, 404);
    }
    if ($r['CONFIRMED'] !== 'Y') {
        apiResponse(false, "Documents can be added once the receipt is authorized.", null, 409);
    }
    $doc = eppPrcUploaded('document', array_keys(EPP_PRC_DOC_TYPES));
    if (!$doc) {
        apiResponse(false, "Please choose the document.", null, 400, ['document' => "Please choose the document."]);
    }
    $storedPath = eppPrcStore($doc);
    eppPrcAddDoc($tranId, (string)$r['ID'], $doc['name'], $storedPath, $empCode);
    oci_commit($sql___func___con);
    apiResponse(true, "Document uploaded.", eppPrcLoad($tranId, $site));
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    if ($storedPath !== '') {
        eppPrcDeleteFile($storedPath);
    }
    error_log("savePoReceiptDoc: " . $e->getMessage());
    apiResponse(false, "Unable to upload the document. Please try again.", null, 500);
}
