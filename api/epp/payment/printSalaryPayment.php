<?php
/*
 * Payment > Salary Payment: the print of an authorized salary payment (old
 * reports/pdfReport/payment_voucher.php, as Payment Voucher's): bank, mode, reference no and the
 * lines as posted (BCS_GL_TRACE). The cheque, letters and Excel stay in the old EPP.
 * Request:  GET ?id=<TRAN_ID>
 * Response: application/pdf (inline); a JSON error otherwise.
 */

require_once __DIR__ . "/spCommon.php";

try {
    eppSpAccess($empCode);
    $ctx = eppVchContext();
    $sp = eppSpRow(eppItemText($_GET['id'] ?? ''), $ctx['site']);
    if (!$sp) {
        apiResponse(false, "Salary payment not found.", null, 404);
    }
    if ($sp['STATE'] !== 'Y') {
        apiResponse(false, "Only an authorized payment can be printed.", null, 400);
    }
    $mode = '';
    foreach (eppPayModes([(string)$sp['PAY_MODE']]) as $o) {
        $mode = $o['value'] === $sp['PAY_MODE'] ? $o['label'] : $mode;
    }
    $info = [
        'Party' => 'Salary', 'Bank' => trim((string)$sp['BANK_NAME']) ?: (string)$sp['BANK'], 'Mode' => $mode,
        'Reference No' => trim((string)$sp['REF_NO']),
    ];
    eppVchGlPrint($ctx, 'PAYMENT VOUCHER', $sp['TRAN_ID'], $sp['TRAN_DATE'], $info, (string)$sp['REMARKS'], "MP_{$sp['TRAN_ID']}");
} catch (Throwable $e) {
    eppAcFail($e, "printSalaryPayment", "Unable to make the print.");
}
