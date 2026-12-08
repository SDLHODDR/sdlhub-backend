<?php
/*
 * One supplier: basic info, sites and its open task, if any.
 * Request: GET ?code=
 */

require_once __DIR__ . "/supplierCommon.php";

try {
    eppSuppAccess($empCode);
    $code = mb_strtoupper(trim((string)($_GET['code'] ?? '')));
    if ($code === '') {
        apiResponse(false, "Please select a supplier.", null, 400);
    }
    $supplier = eppSuppGet($code);
    if (!$supplier) {
        apiResponse(false, "Supplier not found.", null, 404);
    }
    apiResponse(true, "OK", $supplier);
} catch (Throwable $e) {
    error_log("getSupplier: " . $e->getMessage());
    apiResponse(false, "Unable to load the supplier. Please try again.", null, 500);
}
