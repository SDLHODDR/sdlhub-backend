<?php
/*
 * QC Order: the Certificate of Analysis of a completed order (old reports/pdfReport/qc_coa.php), as a PDF.
 * Request:  GET ?no=<QORDER_NO>
 * Response: application/pdf (inline); a JSON error otherwise.
 * As the old report: Mfg Date = the receipt's month, Exp Date = that + the item's shelf life - 1 month, Date Analyzed = when
 * the order was authorized.
 */

require_once __DIR__ . "/qcOrderCommon.php";
require_once __DIR__ . "/../../../vendor/autoload.php";

use Mpdf\Mpdf;

$h = fn($v) => htmlspecialchars(trim((string)$v), ENT_QUOTES, 'UTF-8');
$day = fn($iso) => $iso ? date('d-M-Y', strtotime((string)$iso)) : '';
$mon = fn($iso) => $iso ? strtoupper(date('M', strtotime((string)$iso))) . './' . date('Y', strtotime((string)$iso)) : '';

try {
    eppQcoAccess($empCode);
    $no = mb_strtoupper(trim((string)($_GET['no'] ?? '')));
    $r = eppQcoRow($no);
    if (!$r || eppQcoT($r['SITE_CODE']) !== eppTaskSite()) {
        apiResponse(false, "QC order {$no} wasn't found for the chosen company.", null, 404);
    }
    if (eppQcoT($r['STATUS']) !== 'C') {
        apiResponse(false, "The certificate can be printed once QC order {$no} is completed.", null, 409);
    }
    $site = eppQcoT($r['SITE_CODE']);
    $type = eppQcoT($r['QORDER_TYPE']);
    $s = multiRec("SELECT DESCR, ADD1, ADD2, CITY, PIN, TELE1, TELE2 FROM BCS_SITE WHERE SITE_CODE = :p_s", [':p_s' => $site])[0] ?? [];
    $fe = eppQcoT($r['FIN_ENTITY']);
    $comp = eppQcoT(multiRec("SELECT DESCR FROM BCS_FINENT WHERE FIN_ENTITY = :p_fe", [':p_fe' => $fe])[0]['DESCR'] ?? '');
    $ref = multiRec(
        $type === 'I'
            ? "SELECT TO_CHAR(TRAN_DATE, 'YYYY-MM-DD') AS D FROM BCS_PO_RECEIPT WHERE TRAN_ID = :p_id"
            : "SELECT TO_CHAR(TRAN_DATE, 'YYYY-MM-DD') AS D FROM BCS_WO_RECEIPT WHERE TRAN_ID = :p_id",
        [':p_id' => eppQcoT($r['PORCP_NO'])]
    )[0]['D'] ?? '';
    $shelf = (int)(multiRec("SELECT NVL(SHELF_LIFE, 0) AS S FROM BCS_ITEM WHERE ITEM_CODE = :p_i", [':p_i' => eppQcoT($r['ITEM_CODE'])])[0]['S'] ?? 0);
    $exp = '';
    $life = '';
    if ($shelf > 0 && $ref !== '') {
        $exp = $mon((new DateTime($ref))->modify('first day of this month')->modify('+' . ($shelf - 1) . ' months')->format('Y-m-d'));
        $life = ($shelf % 12 === 0 ? (string)($shelf / 12) : number_format($shelf / 12, 1)) . ' Yrs';
    }
    $serName = eppQcoT(multiRec("SELECT MAX(DESCR) AS D FROM BCS_ITEMSER WHERE ITEM_SER = :p_s", [':p_s' => eppQcoT($r['ITEM_SER'])])[0]['D'] ?? '');
    $conf = eppTaskMaster(EPP_QCO_CONF);
    $authOn = $conf ? (string)(multiRec(
        "SELECT TO_CHAR(MAX(AUTH_ON), 'YYYY-MM-DD') AS D FROM BCS_USER_TASKS WHERE TASK_ID = :p_t AND TRAN_CODE = :p_no AND STATUS = 'C'",
        [':p_t' => $conf['ID'], ':p_no' => $no]
    )[0]['D'] ?? '') : '';
    if ($authOn === '') {
        // Orders completed by the old page: any of its closed tasks.
        $authOn = (string)(multiRec(
            "SELECT TO_CHAR(MAX(AUTH_ON), 'YYYY-MM-DD') AS D FROM BCS_USER_TASKS WHERE TRAN_CODE = :p_no AND STATUS = 'C'",
            [':p_no' => $no]
        )[0]['D'] ?? '');
    }
    $tests = multiRec(
        "SELECT D.SPEC_CODE, D.EXPECTED_RESULT, D.ACTUAL_RESULT, (SELECT MAX(S.SPEC_DESCR) FROM BCS_QUALITY_SPECS S WHERE S.SPEC_CODE = D.SPEC_CODE) AS DESCR
           FROM BCS_QC_ORDER_DETAILS D WHERE D.QORDER_NO = :p_no ORDER BY D.SPEC_SEQ, D.CHG_ON",
        [':p_no' => $no]
    ) ?: [];
    $num = fn($v) => number_format((float)$v, 3, '.', '');
    $unit = eppQcoT($r['UNIT']);
    $passed = eppQcoMilli($r['PASSED']) > 0;
    $title = fn($v) => $h(ucwords(strtolower(trim((string)$v))));

    $logoFile = __DIR__ . '/../payroll/payslipLogo/' . preg_replace('/[^A-Z0-9]/', '', $fe) . '.jpg';
    $logo = is_file($logoFile) ? '<img src="' . $h($logoFile) . '" style="height:14mm" />' : '';
    $tele = implode(' / ', array_filter([trim((string)($s['TELE1'] ?? '')), trim((string)($s['TELE2'] ?? ''))]));
    $pair = fn($k, $v, $line = true) => '<td style="width:18%">' . $h($k) . '</td><td style="width:32%' . ($line ? ';border-right:0.2mm solid #000' : '') . '">: ' . $h($v) . '</td>';

    $html = '<div class="box"><table class="w"><tr><td style="width:20%" class="r">' . $logo . '</td><td class="c" style="width:60%">'
        . '<div class="co">' . $h($comp) . '</div><div class="addr">' . $title(($s['ADD1'] ?? '') . ' ' . ($s['ADD2'] ?? '')) . ' '
        . $title($s['CITY'] ?? '') . ' - ' . $h($s['PIN'] ?? '') . '.<br>Phone : ' . $h($tele) . '</div></td><td style="width:20%"></td></tr></table>'
        . '<div class="ser">' . $h(strtoupper($serName)) . '</div><div class="title">CERTIFICATE OF ANALYSIS</div>'
        . '<div class="ar">AR No : <b>' . $h($no) . '</b></div>'
        . '<table class="info"><tr><td colspan="4" class="bb"><b>Product Name : </b>' . $h(strtoupper(eppQcoT($r['ITEM_DESCR']) ?: eppQcoT($r['ITEM_CODE']))) . '</td></tr>'
        . '<tr>' . $pair('Batch No', eppQcoT($r['LOT_NO'])) . $pair($type === 'I' ? 'Receipt Qty' : 'Batch Size', $num($r['QTY']) . ' ' . $unit, false) . '</tr>'
        . '<tr>' . $pair('Mfg Date', $mon($ref)) . $pair('Sample Qty', $num($r['SAMPLE']) . ' ' . $unit, false) . '</tr>'
        . '<tr>' . $pair('Exp Date', $exp) . $pair('Retention Sample', $num($r['RET']) . ' ' . $unit, false) . '</tr>'
        . '<tr>' . $pair('Shelf Life', $life) . $pair('Date Received', $day($ref), false) . '</tr>'
        . '<tr><td></td><td style="border-right:0.2mm solid #000"></td>' . $pair('Date Analyzed', $day($authOn), false) . '</tr></table>'
        . '<table class="grid"><thead><tr><th style="width:5%">SR</th><th style="width:31%">TEST</th><th style="width:32%">OBSERVATION</th>'
        . '<th style="width:32%">STANDARD LIMIT</th></tr></thead><tbody>';
    foreach ($tests as $i => $t) {
        $html .= '<tr><td class="c">' . ($i + 1) . '</td><td>' . $h($t['DESCR'] ?: $t['SPEC_CODE']) . '</td><td>' . nl2br($h($t['ACTUAL_RESULT']))
            . '</td><td>' . nl2br($h($t['EXPECTED_RESULT'])) . '</td></tr>';
    }
    if (!$tests) {
        $html .= '<tr><td colspan="4" class="c">No results were recorded.</td></tr>';
    }
    $html .= '</tbody></table></div>';

    $foot = '<table class="foot"><tr><td colspan="3" style="height:11mm">Remarks : ' . ($passed
            ? 'In the opinion of the undersigned the sample referred as above is of standard quality &amp; meets all in-house specifications'
            : 'In the opinion of the undersigned the sample referred as above is not of standard quality') . '</td></tr>'
        . '<tr><td colspan="2" class="bt">Final Disposition : ' . ($passed ? 'Approved' : 'Rejected') . '</td><td class="bt c">Date : ' . $h($day($authOn)) . '</td></tr>'
        . '<tr><td class="c sig">PREPARED BY<br><br><br>_______________<br>QC Analyst</td><td class="c sig">CHECKED BY<br><br><br>_______________<br>QC Officer</td>'
        . '<td class="c sig">APPROVED BY<br><br><br>_______________<br>Head QC</td></tr></table>'
        . '<div class="pg">Page {PAGENO}/{nbpg}</div>';

    $css = 'body{font-family:helvetica,sans-serif;font-size:9pt} table{border-collapse:collapse;width:100%} td{vertical-align:top}
        .box{border:0.2mm solid #000} .w td{padding:1mm} .c{text-align:center} .r{text-align:right}
        .co{font-size:14pt;font-weight:bold} .addr{font-size:7pt} .ser{text-align:center;font-weight:bold;text-decoration:underline;border-top:0.2mm solid #000;padding:1mm}
        .title{text-align:center;font-weight:bold;font-size:11pt;border-bottom:0.2mm solid #000;padding:1mm} .ar{text-align:right;padding:1mm}
        .info{border-top:0.2mm solid #000} .info td{padding:1mm 1.5mm} .bb{border-bottom:0.2mm solid #000}
        .grid th,.grid td{border-top:0.2mm solid #000;border-right:0.2mm solid #000;padding:1mm 1.5mm;font-size:8.5pt} .grid th:last-child,.grid td:last-child{border-right:none}
        .grid th{text-align:center} .foot{border:0.2mm solid #000} .foot td{padding:1.5mm;border-right:0.2mm solid #000} .bt{border-top:0.2mm solid #000;border-bottom:0.2mm solid #000}
        .sig{font-size:8pt;width:33%} .pg{text-align:right;font-size:7.5pt;margin-top:1mm}';
    $tempDir = sys_get_temp_dir() . '/mpdf';
    if (!is_dir($tempDir)) {
        @mkdir($tempDir, 0775, true);
    }
    $mpdf = new Mpdf(['format' => 'A4', 'margin_left' => 10, 'margin_right' => 10, 'margin_top' => 8, 'margin_bottom' => 58, 'margin_footer' => 6, 'tempDir' => $tempDir]);
    $mpdf->SetTitle("Certificate of Analysis {$no}");
    $mpdf->WriteHTML($css, \Mpdf\HTMLParserMode::HEADER_CSS);
    $mpdf->SetHTMLFooter($foot);
    $mpdf->WriteHTML($html, \Mpdf\HTMLParserMode::HTML_BODY);
    $pdf = $mpdf->Output('', \Mpdf\Output\Destination::STRING_RETURN);

    header_remove('Content-Type');
    header('Content-Type: application/pdf');
    header('Content-Length: ' . strlen($pdf));
    header('Content-Disposition: inline; filename="QC_COA_' . preg_replace('/[^A-Z0-9]/', '', $no) . '.pdf"');
    header('X-Content-Type-Options: nosniff');
    echo $pdf;
    exit;
} catch (Throwable $e) {
    error_log("printQcCoa: " . $e->getMessage());
    apiResponse(false, "Unable to print the certificate. Please try again.", null, 500);
}
