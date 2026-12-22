<?php
/*
 * SO Close: POST { action: "close", orders: [SALE_ORDER], cust? } - closes the ticked orders with their purchase order
 * and the next sale order (one transaction).
 * Response: { closed, date, customers, rows } (the list again, of the same customer filter)
 */

require_once __DIR__ . "/closeSoCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppCsoAccess($empCode, true);
    $site = eppPoSite();
    if ((string)($data['action'] ?? '') !== 'close') {
        apiResponse(false, "Unknown action.", null, 400);
    }
    $date = eppCsoDefaultDate();
    $n = eppCsoClose($site, $date, (array)($data['orders'] ?? []));
    oci_commit($sql___func___con);
    $cust = mb_strtoupper(trim((string)($data['cust'] ?? '')));
    $out = ['closed' => $n, 'date' => $date, 'customers' => eppCsoCustomers($site, $date), 'rows' => eppCsoRows($site, $date, $cust)];
    oci_rollback($sql___func___con);
    apiResponse(true, "{$n} sale order(s) closed.", $out);
} catch (Throwable $e) {
    oci_rollback($sql___func___con);
    error_log("closeSoAction: " . $e->getMessage());
    apiResponse(false, "Unable to close the sale orders. Please try again.", null, 500);
}
