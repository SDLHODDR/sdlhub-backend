<?php
/*
 * Accounts > Receipt > Receipt: the print of an authorized receipt (old reports/pdfReport/receipt_voucher.php,
 * "BANK RECEIPT", A5 landscape): the customer, bank and cheque details, the bills settled, the total in words.
 * Request:  GET ?id=<TRAN_ID>
 * Response: application/pdf (inline); a JSON error otherwise.
 */

require_once __DIR__ . "/receiptCommon.php";

try {
    eppItemAccess($empCode, EPP_RCP_PROC, EPP_RCP_SCREEN, EPP_RCP_TASK);
    $ctx = eppVchContext();
    $id = trim((string)($_GET['id'] ?? ''));
    $r = multiRec(
        "SELECT A.TRAN_ID, TO_CHAR(A.TRAN_DATE, 'DD-Mon-YYYY') AS DT, B.CUST_NAME, TRIM(A.BANK_CODE) AS BANK_CODE, K.BANK_NAME,
                A.REMARKS, GET_CHEQUE_DET(A.TRAN_TYPE, A.TRAN_ID) AS CHEQ_NO
           FROM BCS_RECEIPT A
           JOIN BCS_CUSTOMER B ON B.CUST_CODE = A.CUST_CODE
           LEFT JOIN BCS_BANK K ON K.BANK_CODE = A.BANK_CODE
          WHERE A.TRAN_ID = :p_id AND A.SITE_CODE = :p_site AND A.CONFIRMED = 'Y'",
        [':p_id' => $id, ':p_site' => $ctx['site']]
    )[0] ?? null;
    if (!$r) {
        apiResponse(false, "Only an authorized receipt of your site can be printed.", null, 400);
    }
    $rows = multiRec(
        "SELECT RECV.REF_NO, TO_CHAR(RCP.REF_DATE, 'DD-Mon-YYYY') AS RDT, RCP.RCP_AMT, RECV.TOT_AMT,
                ABS(RECV.ADJ_AMT) - ABS(RCP.RCP_AMT) AS RECEIVED
           FROM BCS_RECEIPT_DETAILS RCP
           JOIN BCS_RECEIVABLES RECV ON (RCP.REF_NO = RECV.TRAN_ID OR RCP.REF_NO = RECV.REF_NO)
          WHERE RCP.TRAN_ID = :p_id",
        [':p_id' => $id]
    ) ?: [];

    $h = fn($v) => htmlspecialchars(trim((string)$v), ENT_QUOTES, 'UTF-8');
    $m = fn($v) => number_format((float)$v, 2);
    [$comp, $addr, $logo] = eppVchPrintHead($ctx['site']);
    $body = '';
    $total = 0.0;
    foreach ($rows as $i => $x) {
        $ref = trim((string)$x['REF_NO']) === $id ? 'Un-Adjusted Amount as Advance' : $x['REF_NO'];
        $total += (float)$x['RCP_AMT'];
        $body .= '<tr><td class="c">' . ($i + 1) . '</td><td>' . $h($ref) . '</td><td class="c">' . $h($x['RDT']) . '</td>'
            . '<td class="r">' . $m($x['TOT_AMT']) . '</td><td class="r">' . $m($x['RECEIVED']) . '</td><td class="r">' . $m($x['RCP_AMT']) . '</td></tr>';
    }
    $html = '<table class="w box"><tr>'
        . '<td style="width:50%"><table class="w"><tr><td style="width:22%" class="c">' . $logo . '</td>'
        . '<td class="c"><div class="co">' . $h($comp) . '</div><div style="font-size:7pt">' . $addr . '</div></td></tr></table></td>'
        . '<td style="width:50%;border-left:0.2mm solid #000"><div class="title" style="padding:2mm">BANK RECEIPT</div>'
        . '<table class="w" style="border-top:0.2mm solid #000"><tr><td>Note No : <b>' . $h($r['TRAN_ID']) . '</b></td>'
        . '<td class="r">Date : ' . $h($r['DT']) . '</td></tr></table></td></tr>'
        . '<tr><td colspan="2" style="border-top:0.2mm solid #000">Name : <b>' . $h($r['CUST_NAME']) . '</b></td></tr>'
        . '<tr><td style="border-top:0.2mm solid #000">Bank Details : ' . $h($r['BANK_CODE'] . ' - ' . $r['BANK_NAME']) . '</td>'
        . '<td style="border-top:0.2mm solid #000">Cheque Details : ' . $h($r['CHEQ_NO']) . '</td></tr></table>'
        . '<table class="grid" style="margin-top:2mm"><tr><th class="c" style="width:6%">Sr No</th><th style="width:23%">Ref No</th>'
        . '<th class="c" style="width:17%">Ref Date</th><th class="r" style="width:18%">Ref Amount (Rs.)</th>'
        . '<th class="r" style="width:18%">Received Amount (Rs.)</th><th class="r" style="width:18%">Receipt Amount (Rs.)</th></tr>'
        . $body
        . '<tr><td colspan="5" class="r"><b>Total Receipt Amount</b></td><td class="r"><b>' . $m($total) . '</b></td></tr>'
        . '<tr><td colspan="6">Amount in Words : ' . $h(eppVchAmountWords(number_format($total, 2, '.', ''))) . '.</td></tr>'
        . (trim((string)$r['REMARKS']) !== '' ? '<tr><td colspan="6">Remarks : ' . $h($r['REMARKS']) . '.</td></tr>' : '')
        . '</table>';
    $foot = '<table class="w"><tr><td style="height:12mm"></td></tr><tr><td class="r">Authorised Signatory</td></tr></table>';
    eppVchSendPdf(eppVchPdf($html, $foot, "Bank Receipt {$id}"), "Bank_Receipt_{$id}.pdf");
} catch (Throwable $e) {
    eppAcFail($e, "printReceipt", "Unable to make the print.");
}
