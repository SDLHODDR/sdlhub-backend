<?php
/*
 * Accounts > Receipt > Misc Credit Note / Misc Debit Note: the print of an authorized note (old
 * reports/pdfReport/misc_crdr_note.php, "Misc. Credit Note" / "Misc. Debit Note"): the site and its GSTIN, the customer's address and GSTIN, the lines (account, amount before
 * tax), the note's taxes, the total in words, the remarks, the IRN, prepared by / authorised signatory.
 * Not carried over: the e-invoice QR image (a file the old server made), and the old total that added the note's
 * amount once per line.
 * Request:  GET ?id=<TRAN_ID>[&kind=D]
 * Response: application/pdf (inline); a JSON error otherwise.
 */

require_once __DIR__ . "/crNoteCommon.php";

try {
    $kd = eppCrnKind($_GET['kind'] ?? '');
    eppItemAccess($empCode, $kd['proc'], $kd['screen'], $kd['task']);
    $ctx = eppVchContext();
    $id = trim((string)($_GET['id'] ?? ''));
    $r = multiRec(
        "SELECT A.TRAN_ID, TO_CHAR(A.TRAN_DATE, 'DD-Mon-YYYY') AS DT, TO_CHAR(A.TRAN_DATE, 'YYYY-MM-DD') AS ISO, A.REMARKS,
                A.AMOUNT, TRIM(A.SITE_CODE) AS SITE_CODE, NVL(GET_EMP_NAME(A.CHG_USER), A.CHG_USER) AS PREP,
                NVL(GET_EMP_NAME(A.EMP_CODE_APRV), A.EMP_CODE_APRV) AS APRV,
                C.CUST_NAME, C.ADDR1, C.ADDR2, C.ADDR3, C.CITY, C.PIN, C.GST_NO
           FROM BCS_MISC_DRCR_RCP A
           LEFT JOIN BCS_CUSTOMER C ON C.CUST_CODE = A.SUNDRY_CODE
          WHERE A.TRAN_ID = :p_id AND A.SITE_CODE = :p_site AND A.TRAN_SER = :p_ser AND A.DRCR_FLAG = :p_flag AND A.CONFIRMED = 'Y'",
        [':p_id' => $id, ':p_site' => $ctx['site'], ':p_ser' => $kd['ser'], ':p_flag' => $kd['flag']]
    )[0] ?? null;
    if (!$r) {
        apiResponse(false, "Only an authorized " . strtolower($kd['name']) . " of your site can be printed.", null, 400);
    }
    $rows = multiRec(
        "SELECT TRIM(D.ACCT_CODE) AS ACCT, A.DESCR AS ACCT_DESC, NVL(D.AMOUNT, 0) - NVL(D.TAX_AMT, 0) AS AMT
           FROM BCS_MISC_DRCR_RCPDET D
           LEFT JOIN BCS_ACCOUNTS A ON TRIM(A.ACCT_CODE) = TRIM(D.ACCT_CODE)
          WHERE D.TRAN_ID = :p_id
          ORDER BY D.ID",
        [':p_id' => $id]
    ) ?: [];
    // As the old print: the note's taxes (bcs_tax_tran), by tax and rate.
    $taxes = multiRec(
        "SELECT * FROM (
            SELECT DECODE(D.TAX_TYPE, 'P', B.DESCR || ' @ ' || A.TAX_PERC || '% on ' || TRIM(TO_CHAR(SUM(A.TAXABLE_AMT), '99999990.00')),
                          'F', B.DESCR, 'Q', B.DESCR || ' @ Rs ' || ABS(A.TAX_PERC) || ' P/UNIT') AS DESCR,
                   A.TAX_SEQ, SUM(A.TAX_AMT) AS TAX_AMT
              FROM BCS_TAX_TRAN A, BCS_TAX_CODES B, BCS_TAX_SET C, BCS_TAX_SET_RATE D, BCS_TAX_ENVIRONMENTS E
             WHERE A.TRAN_ID = :p_id AND A.TAX_CODE = B.TAX_CODE AND C.TAX_CODE = A.TAX_CODE AND C.TAX_SET = D.TAX_SET
               AND A.ITEM_CODE = E.TAX_ENV
               AND TO_DATE(:p_dt, 'YYYY-MM-DD') BETWEEN D.EFF_FROM AND NVL(D.EFF_TO, TO_DATE('31-03-3000', 'DD-MM-YYYY'))
             GROUP BY B.DESCR, A.TAX_SEQ, A.TAX_PERC, D.TAX_TYPE) Z
          WHERE Z.TAX_AMT != 0
          ORDER BY TO_NUMBER(Z.TAX_SEQ)",
        [':p_id' => $id, ':p_dt' => $r['ISO']]
    ) ?: [];
    $gstin = trim((string)(multiRec(
        "SELECT REG_NO FROM BCS_SITE_REGNO WHERE SITE_CODE = :p_site AND REF_CODE = 'GSTIN' AND ROWNUM = 1",
        [':p_site' => $r['SITE_CODE']]
    )[0]['REG_NO'] ?? ''));
    $irn = trim((string)(multiRec(
        "SELECT IRN FROM BCS_SO_INVOICE_GSTAPI WHERE INVOICE_NO = :p_id AND ROWNUM = 1",
        [':p_id' => $id]
    )[0]['IRN'] ?? ''));

    $h = fn($v) => htmlspecialchars(trim((string)$v), ENT_QUOTES, 'UTF-8');
    $m = fn($v) => number_format((float)$v, 2);
    $name = fn($v) => $h(ucwords(strtolower(trim((string)$v))));
    [$comp, $addr, $logo] = eppVchPrintHead($r['SITE_CODE']);
    $body = '';
    foreach ($rows as $i => $x) {
        $body .= '<tr><td class="c">' . ($i + 1) . '</td><td>' . $h(trim($x['ACCT'] . ' - ' . $x['ACCT_DESC'], ' -')) . '</td>'
            . '<td class="r">' . $m($x['AMT']) . '</td></tr>';
    }
    foreach ($taxes as $t) {
        $body .= '<tr><td></td><td class="r">' . $h($t['DESCR']) . '</td><td class="r">' . $m($t['TAX_AMT']) . '</td></tr>';
    }
    $total = (float)$r['AMOUNT'];
    $cust = '<b>' . $h($r['CUST_NAME']) . '</b>';
    foreach (['ADDR1', 'ADDR2', 'ADDR3'] as $c) {
        if (trim((string)$r[$c]) !== '') {
            $cust .= '<br>' . $h($r[$c]);
        }
    }
    $cust .= '<br>' . $h($r['CITY']) . ', ' . $h($r['PIN']) . '<br>GSTIN : ' . $h($r['GST_NO']);
    $html = '<table class="w box"><tr>'
        . '<td style="width:50%"><table class="w"><tr><td style="width:22%" class="c">' . $logo . '</td>'
        . '<td class="c"><div class="co">' . $h($comp) . '</div><div style="font-size:7pt">' . $addr
        . ($gstin !== '' ? '<br>GSTIN : ' . $h($gstin) : '') . '</div></td></tr></table></td>'
        . '<td style="width:50%;border-left:0.2mm solid #000"><div class="title" style="padding:2mm">Misc. ' . ($kd['flag'] === 'D' ? 'Debit' : 'Credit') . ' Note</div>'
        . '<table class="w" style="border-top:0.2mm solid #000"><tr><td>Note No : <b>' . $h($r['TRAN_ID']) . '</b></td>'
        . '<td class="r">Date : ' . $h($r['DT']) . '</td></tr></table></td></tr>'
        . '<tr><td colspan="2" style="border-top:0.2mm solid #000">' . $cust . '</td></tr></table>'
        . '<table class="grid" style="margin-top:2mm"><tr><th class="c" style="width:8%">Sr No</th><th style="width:72%">Description</th>'
        . '<th class="r" style="width:20%">Amount (Rs.)</th></tr>'
        . $body
        . '<tr><td colspan="2" class="r"><b>Total Amount</b></td><td class="r"><b>' . $m($total) . '</b></td></tr>'
        . '<tr><td colspan="3">Amount in Words : ' . $h(eppVchAmountWords(number_format($total, 2, '.', ''))) . '.</td></tr>'
        . (trim((string)$r['REMARKS']) !== '' ? '<tr><td colspan="3">Remarks : ' . $h($r['REMARKS']) . '.</td></tr>' : '')
        . ($irn !== '' ? '<tr><td colspan="3">IRN : ' . $h($irn) . '</td></tr>' : '')
        . '</table>';
    $foot = '<table class="w"><tr><td style="height:10mm"></td></tr><tr>'
        . '<td class="c" style="width:30%">' . $name($r['PREP']) . '<br>Prepared By</td><td style="width:40%"></td>'
        . '<td class="c" style="width:30%">' . $name($r['APRV']) . '<br>Authorised Signatory</td></tr></table>';
    $what = $kd['flag'] === 'D' ? 'Debit' : 'Credit';
    eppVchSendPdf(eppVchPdf($html, $foot, "Misc {$what} Note {$id}"), "Misc_{$what}_Note_{$id}.pdf");
} catch (Throwable $e) {
    eppAcFail($e, "printCrNote", "Unable to make the print.");
}
