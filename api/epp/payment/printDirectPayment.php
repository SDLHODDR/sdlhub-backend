<?php
/*
 * Payment > Direct Payment: the print of an authorized payment (old
 * reports/pdfReport/direct_payment.php): party, bank, mode, reference no, the lines as posted
 * (BCS_GL_TRACE). The cheque print stays in the old EPP.
 * Request:  GET ?id=<TRAN_ID>
 * Response: application/pdf (inline); a JSON error otherwise.
 */

require_once __DIR__ . "/dpCommon.php";

try {
    eppDpAccess($empCode);
    $ctx = eppVchContext();
    $dp = eppDpRow(eppItemText($_GET['id'] ?? ''), $ctx['site']);
    if (!$dp) {
        apiResponse(false, "Payment not found.", null, 404);
    }
    if ($dp['STATE'] !== 'Y') {
        apiResponse(false, "Only an authorized payment can be printed.", null, 400);
    }
    $mode = '';
    foreach (eppPayModes([(string)$dp['PAY_MODE']]) as $o) {
        $mode = $o['value'] === $dp['PAY_MODE'] ? $o['label'] : $mode;
    }
    $party = $dp['TYPE'] === 'O' ? (trim((string)$dp['CHQ_NAME']) ?: 'Other') : eppPayPartyName($dp['TYPE'], $dp['CODE'], (string)$dp['PARTY']);
    $info = [
        'Party' => $party, 'Bank' => trim((string)$dp['BANK_NAME']) ?: (string)$dp['BANK'], 'Mode' => $mode,
        'Reference No' => trim((string)$dp['REF_NO']),
    ];
    eppVchGlPrint($ctx, 'DIRECT PAYMENT', $dp['TRAN_ID'], $dp['TRAN_DATE'], $info, (string)$dp['REMARKS'], "DP_{$dp['TRAN_ID']}");
} catch (Throwable $e) {
    eppAcFail($e, "printDirectPayment", "Unable to make the print.");
}
