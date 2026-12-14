<?php
/*
 * Allocation Order: adds a line to a New order.
 * Request:  POST { id, empCode, itemCode, quantity, remarks, lrNo, lrDate (YYYY-MM-DD or ''), address }
 * Response: the order, as getAllocOrder.php's { order, lines, issues, sfm }
 *
 * The employee must be active, the item one of the site's in the order's series, the quantity above 0 (2 decimals).
 * The address is the employee's on this order (one per employee, used for the letter / label): given, it is saved or
 * replaces the earlier one.
 */

require_once __DIR__ . "/allocOrderCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppAloAccess($empCode, true);
    $id = trim((string)($data['id'] ?? ''));
    $o = eppAloEditable($id, eppAdiSite());
    eppAloLock($id);
    $errors = eppAloAddLine($o, $data);
    if ($errors) {
        oci_rollback($sql___func___con);
        apiResponse(false, reset($errors), null, 400, $errors);
    }
    oci_commit($sql___func___con);
    apiResponse(true, "Line added.", eppAloLoad($id));
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("saveAllocOrderLine: " . $e->getMessage());
    apiResponse(false, "Unable to add the line. Please try again.", null, 500);
}
