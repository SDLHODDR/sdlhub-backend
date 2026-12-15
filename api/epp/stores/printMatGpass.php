<?php
/*
 * Material Gatepass (P-Ret): the print of an authorized gatepass (old reports/pdfReport/material_gpass.php), as an A5 PDF.
 * Request:  GET ?id=<MPASS_NO>
 * Response: application/pdf (inline); a JSON error otherwise.
 *
 * As the old print: the company's head, the supplier, transport details, and each lot at its cost rate at the rejected
 * location (get_item_lot_costrate). Quantities show their decimals (the old print rounded them to whole numbers).
 */

require_once __DIR__ . "/matGpassCommon.php";
require_once __DIR__ . "/../../../vendor/autoload.php";

use Mpdf\Mpdf;

/** A whole number in Indian words: 125000 -> "One Lakh Twenty Five Thousand". */
function eppMgpWords(int $n): string
{
    $ones = ['', 'One', 'Two', 'Three', 'Four', 'Five', 'Six', 'Seven', 'Eight', 'Nine', 'Ten', 'Eleven', 'Twelve', 'Thirteen',
        'Fourteen', 'Fifteen', 'Sixteen', 'Seventeen', 'Eighteen', 'Nineteen'];
    $tens = ['', '', 'Twenty', 'Thirty', 'Forty', 'Fifty', 'Sixty', 'Seventy', 'Eighty', 'Ninety'];
    foreach ([10000000 => 'Crore', 100000 => 'Lakh', 1000 => 'Thousand', 100 => 'Hundred'] as $unit => $name) {
        if ($n >= $unit) {
            return trim(eppMgpWords(intdiv($n, $unit)) . " {$name} " . eppMgpWords($n % $unit));
        }
    }
    return $n < 20 ? $ones[$n] : trim($tens[intdiv($n, 10)] . ' ' . $ones[$n % 10]);
}

function eppMgpAmountWords(float $amount): string
{
    $paise = (int)round($amount * 100);
    $rs = intdiv($paise, 100);
    $ps = $paise % 100;
    return 'Rupees ' . ($rs ? eppMgpWords($rs) : 'Zero') . ($ps ? ' and ' . eppMgpWords($ps) . ' Paise' : '') . ' Only';
}

$h = fn($v) => htmlspecialchars(trim((string)$v), ENT_QUOTES, 'UTF-8');
$day = fn($iso) => $iso ? date('d-M-Y', strtotime((string)$iso)) : '';

try {
    eppMgpAccess($empCode);
    $no = mb_strtoupper(trim((string)($_GET['id'] ?? '')));
    $a = eppMgpRow($no);
    if (!$a || trim((string)$a['SITE_CODE']) !== eppTaskSite()) {
        apiResponse(false, "This gatepass wasn't found for the chosen company.", null, 404);
    }
    if ($a['STATUS'] !== 'A') {
        apiResponse(false, "Only an authorized gatepass can be printed.", null, 400);
    }
    $site = trim((string)$a['SITE_CODE']);
    $s = multiRec("SELECT S.*, GET_STATE_DESC(S.STATE_CODE) AS STATE_NAME FROM BCS_SITE S WHERE S.SITE_CODE = :p_s", [':p_s' => $site])[0] ?? [];
    $fe = trim((string)($s['FIN_ENTITY'] ?? ''));
    $comp = multiRec("SELECT * FROM BCS_FINENT WHERE FIN_ENTITY = :p_f", [':p_f' => $fe])[0] ?? [];
    $reg = [];
    foreach (multiRec("SELECT TRIM(REF_CODE) AS K, MAX(REG_NO) AS V FROM BCS_SITE_REGNO WHERE SITE_CODE = :p_s GROUP BY TRIM(REF_CODE)", [':p_s' => $site]) ?: [] as $r) {
        $reg[$r['K']] = $r['V'];
    }
    $sup = multiRec(
        "SELECT S.*, (SELECT MAX(T.DESCR) FROM BCS_STATE T WHERE T.STATE_CODE = S.STATE_CODE) AS STATE_NAME FROM BCS_SUPPLIER S WHERE S.SUPP_CODE = :p_c",
        [':p_c' => trim((string)$a['SUPP_CODE'])]
    )[0] ?? [];
    $lots = multiRec(
        "SELECT D.ITEM_CODE, NVL(D.LOT_NO, D.BATCH_NO) AS LOT, " . eppMgpNumSql('D.QTY_RETURN') . " AS QTY,
                (SELECT MAX(I.DESCR) FROM BCS_ITEM I WHERE I.ITEM_CODE = D.ITEM_CODE) AS DESCR, GET_ITEM_UNIT(D.ITEM_CODE) AS UNIT,
                " . eppMgpNumSql("GET_ITEM_LOT_COSTRATE(D.ITEM_CODE, :p_s, NVL(D.LOT_NO, D.BATCH_NO), '" . EPP_MGP_LOC . "')") . " AS RATE
           FROM BCS_REJMAT_GPASS_DET D WHERE D.MPASS_NO = :p_no ORDER BY D.ID",
        [':p_s' => $site, ':p_no' => $no]
    ) ?: [];
    if (!$lots) {
        apiResponse(false, "This gatepass has no lots to print.", null, 404);
    }

    $title = fn($v) => $h(ucwords(strtolower(trim((string)$v))));
    $join = fn(array $v, string $sep = ', ') => implode($sep, array_filter(array_map(fn($x) => trim((string)$x), $v), fn($x) => $x !== ''));
    $logoFile = __DIR__ . '/../payroll/payslipLogo/' . preg_replace('/[^A-Z0-9]/', '', $fe) . '.jpg';
    $logo = is_file($logoFile) ? '<img src="' . $h($logoFile) . '" style="height:14mm" />' : '';

    $html = '<table class="w"><tr><td style="width:18%">' . $logo . '</td><td class="c" style="width:64%">'
        . '<div class="co">' . $h($comp['DESCR'] ?? '') . '</div>' . $title(($s['ADD1'] ?? '') . ' ' . ($s['ADD2'] ?? '')) . '<br>'
        . $title($s['CITY'] ?? '') . ' - ' . $h($s['PIN'] ?? '') . '. ' . $title($s['STATE_NAME'] ?? '') . '<br>'
        . 'Phone : ' . $h($join([$s['TELE1'] ?? '', $s['TELE2'] ?? ''], ' / ')) . ' Email : ' . $h($s['EMAIL_ADDR'] ?? '') . '<br>'
        . 'CIN : ' . $h(($comp['CIN_NO'] ?? '') ?: ($reg['CIN_NO'] ?? '')) . '<br>GSTIN : ' . $h($reg['GSTIN'] ?? '') . ' PAN No : ' . $h($reg['PAN_NO'] ?? '')
        . '</td><td style="width:18%"></td></tr></table><div class="title">Material Gatepass</div>';

    $addr = '';
    foreach (['ADDR1', 'ADDR2', 'ADDR3'] as $k) {
        $addr .= trim((string)($sup[$k] ?? '')) !== '' ? $h($sup[$k]) . '<br>' : '';
    }
    $info = '';
    foreach (['Gatepass No' => $a['MPASS_NO'], 'Gatepass Date' => $day($a['DT_ISO']), 'Transport' => $a['TRANS_NAME'], 'Vehicle No.' => $a['LORRY_NO'],
        'LR No' => $a['LR_NO'], 'LR Date' => $day($a['LR_ISO']), 'No. of Boxes' => $a['NOOF_BOXES']] as $k => $v) {
        $info .= '<tr><td style="width:32%">' . $h($k) . '</td><td>: ' . $h($v) . '</td></tr>';
    }
    $html .= '<table class="w" style="margin-bottom:2mm"><tr><td style="width:55%"><b>Details of Receiver</b><br>' . $h($sup['SUPP_NAME'] ?? '') . '<br>' . $addr
        . $h($join([$sup['CITY'] ?? '', $sup['PIN'] ?? ''])) . '. Tel : ' . $h($join([$sup['TELE1'] ?? '', $sup['TELE2'] ?? '', $sup['TELE3'] ?? ''])) . '<br>'
        . 'STATE : ' . $h($sup['STATE_NAME'] ?? '') . '<br>GSTIN : ' . $h($sup['GST_NO'] ?? '') . ' PAN No. : ' . $h($sup['PAN_NO'] ?? '')
        . '</td><td><table class="w">' . $info . '</table></td></tr></table>';

    $rows = '';
    $qtyTot = 0.0;
    $amtTot = 0.0;
    foreach ($lots as $i => $l) {
        $qty = (float)eppPoNumText($l['QTY']);
        $rate = (float)eppPoNumText($l['RATE']);
        $amt = round($qty * $rate, 2);
        $qtyTot += $qty;
        $amtTot += $amt;
        $rows .= '<tr><td class="c">' . ($i + 1) . '</td><td>' . $h($l['DESCR']) . '</td><td>' . $h($l['LOT']) . '</td><td>' . $h($l['UNIT']) . '</td>'
            . '<td class="r">' . number_format($rate, 2, '.', '') . '</td><td class="r">' . number_format($qty, 3, '.', '') . '</td>'
            . '<td class="r">' . number_format($amt, 2, '.', '') . '</td></tr>';
    }
    $html .= '<table class="grid"><thead><tr><th class="c" style="width:5%">Sr</th><th style="width:34%">Description &amp; Specification of Goods</th>'
        . '<th style="width:17%">Batch No</th><th style="width:8%">Unit</th><th class="r" style="width:11%">Rate</th><th class="r" style="width:12%">Quantity</th>'
        . '<th class="r">Amount (Rs.)</th></tr></thead><tbody>' . $rows
        . '<tr><td></td><td colspan="4"><b>Total</b></td><td class="r"><b>' . number_format($qtyTot, 3, '.', '') . '</b></td><td class="r"><b>'
        . number_format($amtTot, 2, '.', '') . '</b></td></tr>'
        . '<tr><td colspan="7"><b>Amount In Words :</b> ' . $h(eppMgpAmountWords($amtTot)) . '</td></tr></tbody></table>';

    $foot = '<table class="w foot"><tr><td style="width:62%;padding-top:4mm"><b># Rejected Material Return to Party.</b></td>'
        . '<td class="c" style="border-left:0.2mm solid #000">for ' . $h($comp['DESCR'] ?? '') . '<br><br><br><br><br>Authorised Signatory</td></tr></table>';

    $css = 'body { font-family: sans-serif; font-size: 7.5pt; } table.w { width: 100%; border-collapse: collapse; font-size: 7.5pt; } td { vertical-align: top; }
        .co { font-size: 12pt; font-weight: bold; } .title { text-align: center; font-size: 10pt; font-weight: bold; text-decoration: underline;
        border-top: 0.2mm solid #000; margin-top: 1.5mm; padding: 1.5mm 0; } .c { text-align: center; } .r { text-align: right; }
        table.grid { width: 100%; border-collapse: collapse; font-size: 7.5pt; } table.grid th, table.grid td { border: 0.2mm solid #000; padding: 1mm; }
        table.grid th { background: #d5d3d3; text-align: left; } table.grid th.r { text-align: right; } table.grid th.c { text-align: center; }
        .foot { border-top: 0.2mm solid #000; }';
    $tempDir = sys_get_temp_dir() . '/mpdf';
    if (!is_dir($tempDir)) {
        @mkdir($tempDir, 0775, true);
    }
    $mpdf = new Mpdf(['format' => 'A5', 'margin_left' => 8, 'margin_right' => 8, 'margin_top' => 8, 'margin_bottom' => 34, 'margin_footer' => 6, 'tempDir' => $tempDir]);
    $mpdf->SetTitle("Material Gatepass {$no}");
    $mpdf->WriteHTML($css, \Mpdf\HTMLParserMode::HEADER_CSS);
    $mpdf->SetHTMLFooter($foot);
    $mpdf->WriteHTML($html, \Mpdf\HTMLParserMode::HTML_BODY);
    $pdf = $mpdf->Output('', \Mpdf\Output\Destination::STRING_RETURN);

    header_remove('Content-Type');
    header('Content-Type: application/pdf');
    header('Content-Length: ' . strlen($pdf));
    header('Content-Disposition: inline; filename="Material_Gatepass_' . preg_replace('/[^A-Z0-9]/', '', $no) . '.pdf"');
    header('X-Content-Type-Options: nosniff');
    echo $pdf;
    exit;
} catch (Throwable $e) {
    error_log("printMatGpass: " . $e->getMessage());
    apiResponse(false, "Unable to print. Please try again.", null, 500);
}
