<?php
/*
 * Ticket Booking Voucher: the tax on a line's service charges (old ticket_book_sv.php?getTax).
 * Request:  POST { id: <bill id>, env, amount }
 * Nothing is kept (the tax procedure's rows are rolled back).
 * Response: { tax, total }
 */

require_once __DIR__ . "/ticketVoucherCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}
eppItemAccess($empCode, EPP_TKV_PROC, EPP_TKV_SCREEN);
$ctx = eppTktContext();
$bill = eppTkvGetBill(trim((string)($data['id'] ?? '')), $ctx['site']);
if (!$bill) {
    apiResponse(false, "This bill is not of your EPP site.", null, 404);
}
$amount = eppTktNum($data['amount'] ?? '');
$env = trim((string)($data['env'] ?? ''));
if ($amount === null) {
    apiResponse(false, "Service charges must be a number.", null, 400);
}
if ($env !== '' && !in_array($env, array_column(eppTkvTaxEnvs($bill['SUPP_CODE'], $ctx['site']), 'value'), true)) {
    apiResponse(false, "Please select a tax environment from the list.", null, 400);
}
try {
    [$tax, $total] = eppTkvPreviewTax($bill['ID'], $bill['TRAN_DATE'], $env, (float)$amount, $empCode);
    oci_rollback($sql___func___con);
    apiResponse(true, "Tax", ['tax' => round($tax, 2), 'total' => round($total, 2)]);
} catch (Throwable $e) {
    oci_rollback($sql___func___con);
    error_log("getTicketVoucherTax: " . $e->getMessage());
    apiResponse(false, "Unable to work out the tax.", null, 500);
}
