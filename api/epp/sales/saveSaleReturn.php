<?php
/*
 * Sale Return: saves the header (a complete return also gets every invoice line).
 * Request:  POST { id?, invoiceId, retOpt: C|P, remarks }
 * Response: { ret, lines, summary, items }
 */

require_once __DIR__ . "/sretCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppSrtAccess($empCode, true);
    $site = eppPoSite();
    $isNew = trim((string)($data['id'] ?? '')) === '';
    $id = eppSrtSave((array)$data, $site, $empCode);
    oci_commit($sql___func___con);
    apiResponse(true, $isNew ? "Sale return {$id} saved." : "Saved.", eppSrtLoad($id, $site));
} catch (Throwable $e) {
    oci_rollback($sql___func___con);
    error_log("saveSaleReturn: " . $e->getMessage());
    apiResponse(false, "Unable to save the sale return. Please try again.", null, 500);
}
