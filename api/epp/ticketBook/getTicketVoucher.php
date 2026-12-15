<?php
/*
 * Ticket Booking Voucher: the page's data.
 * Request:  GET ?kind=setup (default) | bill&id=
 * Response: setup { site, bills: [{value, label}], options: {suppliers, types, rndAccounts}, today, frDate, toDate }
 *           bill  see eppTkvRecord() in ticketVoucherCommon.php
 */

require_once __DIR__ . "/ticketVoucherCommon.php";

eppItemAccess($empCode, EPP_TKV_PROC, EPP_TKV_SCREEN);
$ctx = eppTktContext();

try {
    if (($_GET['kind'] ?? '') === 'bill') {
        $bill = eppTkvGetBill(trim((string)($_GET['id'] ?? '')), $ctx['site']);
        if (!$bill) {
            apiResponse(false, "This bill is not of your EPP site.", null, 404);
        }
        apiResponse(true, "Bill", eppTkvRecord($bill, $ctx));
    }
    apiResponse(true, "Ticket Booking Voucher", [
        'site'    => $ctx['site'],
        'bills'   => eppTkvBills($ctx),
        'options' => [
            'suppliers'   => eppTktSuppliers($ctx['site'], true),
            'types'       => array_map(fn($k, $v) => ['value' => $k, 'label' => $v], array_keys(EPP_TKV_TYPES), EPP_TKV_TYPES),
            'rndAccounts' => eppTkvRoundingAccounts(),
        ],
        'today'  => date('Y-m-d'),
        'frDate' => $ctx['frDate'],
        'toDate' => $ctx['toDate'],
    ]);
} catch (Throwable $e) {
    error_log("getTicketVoucher: " . $e->getMessage());
    apiResponse(false, "Unable to load the ticket booking voucher page.", null, 500);
}
