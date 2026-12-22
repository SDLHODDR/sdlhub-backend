<?php
/*
 * Voucher > Fund Transfer: the print of an authorized transfer (old reports/pdfReport/
 * fund_transfer.php): banks from / to, cheque details, the lines as posted (BCS_GL_TRACE).
 * Request:  GET ?id=<TRAN_ID>
 * Response: application/pdf (inline); a JSON error otherwise.
 */

require_once __DIR__ . "/fundCommon.php";

try {
    eppFtAccess($empCode);
    $ctx = eppVchContext();
    $ft = eppFtRow(eppItemText($_GET['id'] ?? ''), $ctx['site']);
    if (!$ft) {
        apiResponse(false, "Transfer not found.", null, 404);
    }
    if ($ft['STATUS'] !== 'C') {
        apiResponse(false, "Only an authorized transfer can be printed.", null, 400);
    }
    $r = multiRec(
        "SELECT UTILITY_PROC.GET_SUNDRY_NAME('B', :p_bf) AS BF, UTILITY_PROC.GET_SUNDRY_NAME('B', :p_bt) AS BT,
                GET_CHEQUE_DET('F-XFR', :p_id) AS CHQ
           FROM DUAL",
        [':p_bf' => $ft['BANK_FROM'], ':p_bt' => $ft['BANK_TO'], ':p_id' => $ft['TRAN_ID']]
    )[0] ?? [];
    $info = [
        'Bank From' => $ft['BANK_FROM'] . ' - ' . trim((string)($r['BF'] ?? '')),
        'Bank To' => $ft['BANK_TO'] . ' - ' . trim((string)($r['BT'] ?? '')),
        'Cheque / Ref' => trim((string)($r['CHQ'] ?? '')),
    ];
    eppVchGlPrint($ctx, 'FUND TRANSFER', $ft['TRAN_ID'], $ft['TRAN_DATE'], $info, (string)$ft['REMARKS'], "FT_{$ft['TRAN_ID']}");
} catch (Throwable $e) {
    eppAcFail($e, "printFund", "Unable to make the print.");
}
