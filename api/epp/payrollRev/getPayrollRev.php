<?php
/*
 * Payroll Voucher Reversal: the page's data.
 * Request:  GET ?id=<voucher>   (id empty: only the list)
 * Response: { vouchers: [{value, label}] (menu users only), record: (payrollRevCommon.php) | null, canSend }
 * Opened from the "misc_voucher_rev" task by its authorizers too (read-only).
 */

require_once __DIR__ . "/payrollRevCommon.php";

$access = eppItemAccess($empCode, EPP_PVR_PROC, EPP_PVR_SCREEN, EPP_PVR_TASK);
try {
    $id = mb_strtoupper(trim((string)($_GET['id'] ?? '')));
    $record = null;
    if ($id !== '') {
        if (!preg_match('/^[A-Z0-9\/\-]{1,20}$/', $id) || !($record = eppPvrRecord($id))) {
            apiResponse(false, "This payroll voucher was not found.", null, 404);
        }
        if ($access !== 'edit') {
            $record['canSend'] = false;
        }
    }
    apiResponse(true, EPP_PVR_SCREEN, [
        'vouchers' => $access === 'edit' ? eppPvrVouchers() : [],
        'record'   => $record,
        'canEdit'  => $access === 'edit',
    ]);
} catch (Throwable $e) {
    error_log("getPayrollRev: " . $e->getMessage());
    apiResponse(false, "Unable to load the payroll voucher.", null, 500);
}
