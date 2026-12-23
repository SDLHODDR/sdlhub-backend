<?php
/*
 * Voucher > Miscellaneous / Advance Voucher: the print of an authorized voucher (old
 * reports/pdfReport/misc_voucher.php): party, bill no / date, the lines as posted (BCS_GL_TRACE).
 * Request:  GET ?kind=&id=<TRAN_ID>
 * Response: application/pdf (inline); a JSON error otherwise.
 */

require_once __DIR__ . "/miscCommon.php";

try {
    $kind = eppMvKind($_GET['kind'] ?? '');
    eppMvAccess($empCode, $kind);
    $ctx = eppVchContext();
    $mv = eppMvRow($kind, eppItemText($_GET['id'] ?? ''), $ctx['site']);
    if (!$mv) {
        apiResponse(false, "Voucher not found.", null, 404);
    }
    if ($mv['CONFIRMED'] !== 'Y') {
        apiResponse(false, "Only an authorized voucher can be printed.", null, 400);
    }
    $party = $mv['TYPE'] === 'E' ? trim((string)$mv['PARTY']) : preg_replace('/^' . preg_quote($mv['CODE'], '/') . ' - /', '', trim((string)$mv['PARTY']));
    $info = ['Party' => $party, 'Bill No' => trim((string)$mv['BILL_NO'])];
    if ($mv['BILL_DATE']) {
        $info['Bill Date'] = date('d-m-Y', strtotime($mv['BILL_DATE']));
    }
    eppVchGlPrint($ctx, EPP_MV_KINDS[$kind]['title'], $mv['TRAN_ID'], $mv['TRAN_DATE'], $info, (string)$mv['REMARKS'], "{$kind}_{$mv['TRAN_ID']}");
} catch (Throwable $e) {
    eppAcFail($e, "printMisc", "Unable to make the print.");
}
