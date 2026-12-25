<?php
/*
 * Payment > Payment Voucher: the print of an authorized payment (old
 * reports/pdfReport/payment_voucher.php): party, bank, mode, reference no, the lines as posted
 * (BCS_GL_TRACE). The cheque, text file and letters stay in the old EPP.
 * Request:  GET ?id=<TRAN_ID>
 * Response: application/pdf (inline); a JSON error otherwise.
 */

require_once __DIR__ . "/mpCommon.php";

try {
    eppMpAccess($empCode);
    $ctx = eppVchContext();
    $mp = eppMpRow(eppItemText($_GET['id'] ?? ''), $ctx['site']);
    if (!$mp) {
        apiResponse(false, "Payment not found.", null, 404);
    }
    if ($mp['STATE'] !== 'Y') {
        apiResponse(false, "Only an authorized payment can be printed.", null, 400);
    }
    $mode = '';
    foreach (eppPayModes([(string)$mp['PAY_MODE']]) as $o) {
        $mode = $o['value'] === $mp['PAY_MODE'] ? $o['label'] : $mode;
    }
    $info = [
        'Party' => eppPayPartyName($mp['TYPE'], $mp['CODE'], (string)$mp['PARTY']),
        'Bank' => trim((string)$mp['BANK_NAME']) ?: (string)$mp['BANK'], 'Mode' => $mode, 'Reference No' => trim((string)$mp['REF_NO']),
    ];
    eppVchGlPrint($ctx, 'PAYMENT VOUCHER', $mp['TRAN_ID'], $mp['TRAN_DATE'], $info, (string)$mp['REMARKS'], "MP_{$mp['TRAN_ID']}");
} catch (Throwable $e) {
    eppAcFail($e, "printPayment", "Unable to make the print.");
}
