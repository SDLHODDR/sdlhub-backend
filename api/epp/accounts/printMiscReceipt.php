<?php
/*
 * Accounts > Receipt > Misc Receipt: the print of an authorized receipt (old reports/pdfReport/misc_receipt.php,
 * "MISC RECEIPT", A5 landscape): the bank and cheque details, the receipt's rows (account, cost centre, description,
 * amount), the total in words.
 * Request:  GET ?id=<TRAN_ID>
 * Response: application/pdf (inline); a JSON error otherwise.
 */

require_once __DIR__ . "/miscReceiptCommon.php";

try {
    eppItemAccess($empCode, EPP_MRC_PROC, EPP_MRC_SCREEN, EPP_MRC_TASK);
    $ctx = eppVchContext();
    $id = trim((string)($_GET['id'] ?? ''));
    $r = multiRec(
        "SELECT A.TRAN_ID, TO_CHAR(A.TRAN_DATE, 'DD-Mon-YYYY') AS DT, TRIM(A.BANK_CODE) AS BANK_CODE, K.BANK_NAME, A.REF_NO,
                TO_CHAR(A.REF_DATE, 'DD-Mon-YYYY') AS RDT, A.REMARKS, " . eppVchPartySql('A') . " AS PARTY
           FROM BCS_MISC_RECEIPT A
           LEFT JOIN BCS_BANK K ON TRIM(K.BANK_CODE) = TRIM(A.BANK_CODE)
           " . eppVchPartyJoins('A') . "
          WHERE A.TRAN_ID = :p_id AND A.SITE_CODE = :p_site AND A.TRAN_TYPE = 'RCP' AND A.CONFIRMED = 'Y'",
        [':p_id' => $id, ':p_site' => $ctx['site']]
    )[0] ?? null;
    if (!$r) {
        apiResponse(false, "Only an authorized misc receipt of your site can be printed.", null, 400);
    }
    $rows = multiRec(
        "SELECT TRIM(D.ACCT_CODE) AS ACCT, A.DESCR AS ACCT_DESC, TRIM(D.CCTR_CODE) AS CCTR, C.DESCR AS CCTR_DESC, D.REMARKS, D.AMOUNT
           FROM BCS_MISC_RCPDET D
           LEFT JOIN BCS_ACCOUNTS A ON TRIM(A.ACCT_CODE) = TRIM(D.ACCT_CODE)
           LEFT JOIN BCS_COSTCTR C ON TRIM(C.CCTR_CODE) = TRIM(D.CCTR_CODE)
          WHERE D.TRAN_ID = :p_id
          ORDER BY D.ID",
        [':p_id' => $id]
    ) ?: [];

    $h = fn($v) => htmlspecialchars(trim((string)$v), ENT_QUOTES, 'UTF-8');
    $m = fn($v) => number_format((float)$v, 2);
    $code = fn($c, $d) => trim((string)$c) . (trim((string)$d) !== '' ? ' - ' . trim((string)$d) : '');
    [$comp, $addr, $logo] = eppVchPrintHead($ctx['site']);
    $body = '';
    $total = 0.0;
    foreach ($rows as $i => $x) {
        $total += (float)$x['AMOUNT'];
        $body .= '<tr><td class="c">' . ($i + 1) . '</td><td>' . $h($code($x['ACCT'], $x['ACCT_DESC'])) . '</td>'
            . '<td>' . $h($code($x['CCTR'], $x['CCTR_DESC'])) . '</td><td>' . $h($x['REMARKS']) . '</td>'
            . '<td class="r">' . $m($x['AMOUNT']) . '</td></tr>';
    }
    $cheque = trim((string)$r['REF_NO']) . (trim((string)$r['RDT']) !== '' ? ' DT: ' . $r['RDT'] : '');
    $html = '<table class="w box"><tr>'
        . '<td style="width:50%"><table class="w"><tr><td style="width:22%" class="c">' . $logo . '</td>'
        . '<td class="c"><div class="co">' . $h($comp) . '</div><div style="font-size:7pt">' . $addr . '</div></td></tr></table></td>'
        . '<td style="width:50%;border-left:0.2mm solid #000"><div class="title" style="padding:2mm">MISC RECEIPT</div>'
        . '<table class="w" style="border-top:0.2mm solid #000"><tr><td>Receipt No : <b>' . $h($r['TRAN_ID']) . '</b></td>'
        . '<td class="r">Date : ' . $h($r['DT']) . '</td></tr></table></td></tr>'
        . '<tr><td colspan="2" style="border-top:0.2mm solid #000">Received From : <b>' . $h($r['PARTY']) . '</b></td></tr>'
        . '<tr><td colspan="2" style="border-top:0.2mm solid #000">Bank : ' . $h($r['BANK_CODE'] . ' - ' . $r['BANK_NAME']) . '</td></tr>'
        . '<tr><td colspan="2" style="border-top:0.2mm solid #000">Cheque Details : ' . $h($cheque) . '</td></tr></table>'
        . '<table class="grid" style="margin-top:2mm"><tr><th class="c" style="width:6%">Sr No</th><th style="width:26%">Acct Code</th>'
        . '<th style="width:24%">Cctr Code</th><th style="width:29%">Description</th><th class="r" style="width:15%">Amount</th></tr>'
        . $body
        . '<tr><td colspan="4" class="r"><b>Total Amount</b></td><td class="r"><b>' . $m($total) . '</b></td></tr>'
        . '<tr><td colspan="5">Amount in Words : ' . $h(eppVchAmountWords(number_format($total, 2, '.', ''))) . '.</td></tr>'
        . '</table>';
    $foot = '<table class="w"><tr><td style="height:12mm"></td></tr><tr><td class="r">Authorised Signatory</td></tr></table>';
    eppVchSendPdf(eppVchPdf($html, $foot, "Misc Receipt {$id}"), "Misc_Receipt_{$id}.pdf");
} catch (Throwable $e) {
    eppAcFail($e, "printMiscReceipt", "Unable to make the print.");
}
