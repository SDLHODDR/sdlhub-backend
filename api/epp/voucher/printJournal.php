<?php
/*
 * Voucher > Journal Voucher: the print of an authorized voucher (old reports/pdfReport/journal_voucher.php),
 * A5 landscape: the lines as posted (BCS_GL_TRACE of the voucher), totals, amount in words and remarks.
 * Request:  GET ?id=<TRAN_ID>
 * Response: application/pdf (inline); a JSON error otherwise.
 */

require_once __DIR__ . "/journalCommon.php";

try {
    eppJvAccess($empCode);
    $ctx = eppVchContext();
    $jv = eppJvRow(eppItemText($_GET['id'] ?? ''), $ctx['site']);
    if (!$jv) {
        apiResponse(false, "Voucher not found.", null, 404);
    }
    if ($jv['CONFIRMED'] !== 'Y') {
        apiResponse(false, "Only an authorized voucher can be printed.", null, 400);
    }
    eppVchGlPrint($ctx, 'JOURNAL VOUCHER', $jv['TRAN_ID'], $jv['TRAN_DATE'], [], (string)$jv['REMARKS'], "JV_{$jv['TRAN_ID']}");
} catch (Throwable $e) {
    eppAcFail($e, "printJournal", "Unable to make the print.");
}
