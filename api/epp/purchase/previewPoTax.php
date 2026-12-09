<?php
/*
 * Purchase Order: works out a line's tax as it is typed (nothing is saved).
 * Request:  POST { po, itemCode, taxChap?, taxClass?, taxEnv, quantity, rate }
 * Response: { amount, tax, total }   (null data when the values aren't complete yet)
 */

require_once __DIR__ . "/poCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppPoAccess($empCode, true);
    $po = eppPoEditable(mb_strtoupper(trim((string)($data['po'] ?? ''))), eppPoSite());
    $item = mb_strtoupper(trim((string)($data['itemCode'] ?? '')));
    $qty = eppPoNum($data['quantity'] ?? '', 3, true);
    $rate = eppPoNum($data['rate'] ?? '', 4);
    if ($item === '' || $qty === '' || $rate === '') {
        apiResponse(true, "OK", null);
    }
    $d = isset($data['taxChap']) ? null : eppPoItemDefaults($po, $item);
    $chap = $d ? $d['taxChap'] : mb_strtoupper(eppPoText($data['taxChap'] ?? ''));
    $class = $d ? $d['taxClass'] : mb_strtoupper(eppPoText($data['taxClass'] ?? ''));
    $tax = eppPoTax($po, $item, $chap, $class, mb_strtoupper(eppPoText($data['taxEnv'] ?? '')), $qty, $rate, '', $empCode);
    oci_rollback($sql___func___con); // only worked out
    if (!$tax) {
        apiResponse(false, "Unable to work out the tax with these tax details.", null, 400);
    }
    apiResponse(true, "OK", $tax);
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("previewPoTax: " . $e->getMessage());
    apiResponse(false, "Unable to work out the tax. Please try again.", null, 500);
}
