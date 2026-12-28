<?php
/*
 * Accounts > Receipt > Dr/Cr Note List: the print of an authorized sale return credit note (old
 * reports/pdfReport/cr_dr_note.php?REPT_TYPE=s, "CREDIT NOTE"): the site and its GSTIN, the customer's address, state,
 * GSTIN and PAN, the returned items (quantity, rate, amount, tax, net), the totals, round off, net amount in words and
 * the remarks with the invoice.
 * Request:  GET ?id=<TRAN_ID>
 * Response: application/pdf (inline); a JSON error otherwise.
 */

require_once __DIR__ . "/drcrNoteCommon.php";

try {
    eppItemAccess($empCode, EPP_DCN_PROC, EPP_DCN_SCREEN, EPP_DCN_TASK);
    $ctx = eppVchContext();
    $id = trim((string)($_GET['id'] ?? ''));
    $r = multiRec(
        "SELECT A.TRAN_ID, TO_CHAR(A.TRAN_DATE, 'DD-Mon-YYYY') AS DT, A.REMARKS, A.INVOICE_ID, A.AMOUNT, NVL(A.ROUND_ADJ, 0) AS RND,
                TRIM(A.SITE_CODE) AS SITE_CODE, C.CUST_NAME, C.ADDR1, C.ADDR2, C.ADDR3, C.CITY, C.PIN, C.GST_NO, C.PAN_NO,
                G.GSTAT_CODE, G.GSTAT_DESC
           FROM BCS_DRCR_RCP A
           LEFT JOIN BCS_CUSTOMER C ON C.CUST_CODE = A.CUST_CODE
           LEFT JOIN BCS_SITE_CUSTOMER S ON S.CUST_CODE = A.CUST_CODE AND S.SITE_CODE = A.SITE_CODE
           LEFT JOIN BCS_GST_STATES G ON G.GSTAT_CODE = S.GST_STATE_CODE
          WHERE A.TRAN_ID = :p_id AND A.SITE_CODE = :p_site AND A.TRAN_SER = :p_ser AND A.CONFIRMED = 'Y'",
        [':p_id' => $id, ':p_site' => $ctx['site'], ':p_ser' => EPP_DCN_SER]
    )[0] ?? null;
    if (!$r) {
        apiResponse(false, "Only an authorized credit note of your site can be printed.", null, 400);
    }
    $rows = multiRec(
        "SELECT TRIM(A.ITEM_CODE) AS ITEM, B.DESCR, A.QUANTITY, A.RATE, A.DRCR_AMT, ABS(NVL(A.TAX_AMT, 0)) AS TAX_AMT, A.NET_AMT
           FROM BCS_DRCR_RCP_DET A JOIN BCS_ITEM B ON B.ITEM_CODE = A.ITEM_CODE
          WHERE A.TRAN_ID = :p_id
          ORDER BY A.ID",
        [':p_id' => $id]
    ) ?: [];
    $gstin = trim((string)(multiRec(
        "SELECT REG_NO FROM BCS_SITE_REGNO WHERE SITE_CODE = :p_site AND REF_CODE = 'GSTIN' AND ROWNUM = 1",
        [':p_site' => $r['SITE_CODE']]
    )[0]['REG_NO'] ?? ''));

    $h = fn($v) => htmlspecialchars(trim((string)$v), ENT_QUOTES, 'UTF-8');
    $m = fn($v) => number_format((float)$v, 2);
    [$comp, $addr, $logo] = eppVchPrintHead($r['SITE_CODE']);
    $body = '';
    $tot = ['amt' => 0.0, 'tax' => 0.0, 'net' => 0.0];
    foreach ($rows as $i => $x) {
        $tot['amt'] += (float)$x['DRCR_AMT'];
        $tot['tax'] += (float)$x['TAX_AMT'];
        $tot['net'] += (float)$x['NET_AMT'];
        $body .= '<tr><td class="c">' . ($i + 1) . '</td><td>' . $h(mb_strtoupper(trim($x['ITEM'] . ' - ' . $x['DESCR'], ' -'))) . '</td>'
            . '<td class="r">' . number_format((float)$x['QUANTITY'], 3) . '</td><td class="r">' . number_format((float)$x['RATE'], 3) . '</td>'
            . '<td class="r">' . $m($x['DRCR_AMT']) . '</td><td class="r">' . $m($x['TAX_AMT']) . '</td><td class="r">' . $m($x['NET_AMT']) . '</td></tr>';
    }
    $cust = '<b>' . $h($r['CUST_NAME']) . '</b>';
    foreach (['ADDR1', 'ADDR2', 'ADDR3'] as $c) {
        if (trim((string)$r[$c]) !== '') {
            $cust .= '<br>' . $h($r[$c]);
        }
    }
    $cust .= '<br>' . $h($r['CITY']) . ', ' . $h($r['PIN'])
        . '<br>STATE : ' . $h($r['GSTAT_DESC']) . ' &nbsp; &nbsp; STATE CODE : ' . $h($r['GSTAT_CODE'])
        . '<br>GSTIN : ' . $h($r['GST_NO']) . ' &nbsp; &nbsp; PAN No. : ' . $h($r['PAN_NO']);
    $amount = (float)$r['AMOUNT'];
    $html = '<table class="w box"><tr>'
        . '<td style="width:50%"><table class="w"><tr><td style="width:22%" class="c">' . $logo . '</td>'
        . '<td class="c"><div class="co">' . $h($comp) . '</div><div style="font-size:7pt">' . $addr
        . ($gstin !== '' ? '<br>GSTIN : ' . $h($gstin) : '') . '</div></td></tr></table></td>'
        . '<td style="width:50%;border-left:0.2mm solid #000"><div class="title" style="padding:2mm">CREDIT NOTE</div>'
        . '<table class="w" style="border-top:0.2mm solid #000"><tr><td>Note No : <b>' . $h($r['TRAN_ID']) . '</b></td>'
        . '<td class="r">Date : ' . $h($r['DT']) . '</td></tr></table></td></tr>'
        . '<tr><td colspan="2" style="border-top:0.2mm solid #000">' . $cust . '</td></tr></table>'
        . '<table class="grid" style="margin-top:2mm"><tr><th class="c" style="width:5%">Sr No</th><th style="width:39%">Return Item Details</th>'
        . '<th class="r" style="width:9%">Quantity</th><th class="r" style="width:10%">Rate (Rs.)</th><th class="r" style="width:12%">Amount (Rs.)</th>'
        . '<th class="r" style="width:11%">Tax (Rs.)</th><th class="r" style="width:14%">Net Amount (Rs.)</th></tr>'
        . $body
        . '<tr><td colspan="4" class="r"><b>Total</b></td><td class="r"><b>' . $m($tot['amt']) . '</b></td><td class="r"><b>' . $m($tot['tax'])
        . '</b></td><td class="r"><b>' . $m($tot['net']) . '</b></td></tr>'
        . ((float)$r['RND'] != 0 ? '<tr><td colspan="6" class="r">Round off</td><td class="r">' . $m($r['RND']) . '</td></tr>' : '')
        . '<tr><td colspan="6" class="r"><b>Net Amount</b></td><td class="r"><b>' . $m($amount) . '</b></td></tr>'
        . '<tr><td colspan="7">Amount in Words : ' . $h(eppVchAmountWords(number_format($amount, 2, '.', ''))) . '.</td></tr>'
        . (trim((string)$r['REMARKS']) !== '' ? '<tr><td colspan="7">Remarks : ' . $h($r['REMARKS']) . ' - ' . $h($r['INVOICE_ID']) . '.</td></tr>' : '')
        . '</table>';
    $foot = '<table class="w"><tr><td style="height:12mm"></td></tr><tr><td class="r">Authorised Signatory</td></tr></table>';
    eppVchSendPdf(eppVchPdf($html, $foot, "Credit Note {$id}"), "CREDIT_NOTE_{$id}.pdf");
} catch (Throwable $e) {
    eppAcFail($e, "printDrcrNote", "Unable to make the print.");
}
