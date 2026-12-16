<?php
/*
 * Work Order: the material list (old reports wo_material_list), as a PDF.
 * Request:  GET ?no=<WORK_ORDER>[&type=F]
 * Response: application/pdf (inline); a JSON error otherwise.
 */

require_once __DIR__ . "/workOrderCommon.php";
require_once __DIR__ . "/../../../vendor/autoload.php";

use Mpdf\Mpdf;

$h = fn($v) => htmlspecialchars(trim((string)$v), ENT_QUOTES, 'UTF-8');
$day = fn($iso) => $iso ? date('d-M-Y', strtotime((string)$iso)) : '-';

try {
    eppWoAccess($empCode, eppWoType($_GET['type'] ?? ''));
    $no = mb_strtoupper(trim((string)($_GET['no'] ?? '')));
    $d = eppWoLoad($no);
    if (!$d || $d['order']['site'] !== eppTaskSite()) {
        apiResponse(false, "This work order wasn't found for the chosen company.", null, 404);
    }
    $o = $d['order'];
    $bom = $d['bom'] ?? ['descr' => '', 'itemName' => '', 'batchQty' => '', 'unit' => ''];
    $comp = multiRec(
        "SELECT F.DESCR FROM BCS_FINENT F JOIN BCS_SITE S ON S.FIN_ENTITY = F.FIN_ENTITY WHERE S.SITE_CODE = :p_s",
        [':p_s' => $o['site']]
    )[0]['DESCR'] ?? '';

    $pair = fn($k, $v) => '<td style="width:14%"><b>' . $h($k) . '</b></td><td style="width:36%">: ' . $h($v) . '</td>';
    $html = '<div class="co">' . $h($comp) . '</div><div class="sub">Site Code : ' . $h($o['site']) . '<br>Work Order Material List<br>Work Order : '
        . $h($no) . ' (' . $h($o['statusText']) . ')</div><table class="w">'
        . '<tr>' . $pair('BOM', $o['bomCode'] . ' - ' . $bom['descr']) . $pair('Item', $bom['itemName']) . '</tr>'
        . '<tr>' . $pair('BOM Quantity', $bom['batchQty'] . ' ' . $bom['unit']) . $pair('WO Quantity', $o['quantity'] . ' ' . $bom['unit']) . '</tr>'
        . '<tr>' . $pair('Order Date', $day($o['date'])) . $pair('Release Date', $day($o['relDate'])) . '</tr></table>'
        . '<table class="grid"><thead><tr><th class="c" style="width:6%">Sr No</th><th style="width:14%">Item Code</th><th style="width:44%">Item Description</th>'
        . '<th class="c" style="width:10%">Unit</th><th class="r" style="width:13%">BOM Qty</th><th class="r" style="width:13%">Required Qty</th></tr></thead><tbody>';
    $opr = null;
    foreach ($d['lines'] as $i => $l) {
        if ($opr !== $l['operation']) {
            $opr = $l['operation'];
            $html .= '<tr><td colspan="6" class="opr"><b>Operation : ' . $h($opr) . '</b></td></tr>';
        }
        $html .= '<tr><td class="c">' . ($i + 1) . '</td><td>' . $h($l['itemCode']) . '</td><td>' . $h($l['descr']) . '</td><td class="c">' . $h($l['unit'])
            . '</td><td class="r">' . $h($l['bomQty']) . '</td><td class="r">' . $h($l['required']) . '</td></tr>';
    }
    $html .= '</tbody></table>';

    $css = 'body{font-family:helvetica,sans-serif;font-size:8.5pt} table{border-collapse:collapse;width:100%;font-size:8.5pt} td{vertical-align:top}
        .co{font-size:12pt;font-weight:bold} .sub{font-size:9.5pt;font-weight:bold;margin-bottom:3mm} .w td{padding:0.8mm 1mm} .c{text-align:center} .r{text-align:right}
        .grid{margin-top:3mm} .grid th,.grid td{border:0.2mm solid #000;padding:1mm 1.5mm} .grid th{background:#d5d3d3;text-align:left} .grid th.c{text-align:center}
        .grid th.r{text-align:right} .opr{background:#f1f1f1}';
    $tempDir = sys_get_temp_dir() . '/mpdf';
    if (!is_dir($tempDir)) {
        @mkdir($tempDir, 0775, true);
    }
    $mpdf = new Mpdf(['format' => 'A4', 'margin_left' => 10, 'margin_right' => 10, 'margin_top' => 10, 'margin_bottom' => 14, 'margin_footer' => 6, 'tempDir' => $tempDir]);
    $mpdf->SetTitle("Work Order Material List {$no}");
    $mpdf->SetHTMLFooter('<div style="text-align:right;font-size:7.5pt">Page {PAGENO} of {nbpg}</div>');
    $mpdf->WriteHTML($css, \Mpdf\HTMLParserMode::HEADER_CSS);
    $mpdf->WriteHTML($html, \Mpdf\HTMLParserMode::HTML_BODY);
    $pdf = $mpdf->Output('', \Mpdf\Output\Destination::STRING_RETURN);

    header_remove('Content-Type');
    header('Content-Type: application/pdf');
    header('Content-Length: ' . strlen($pdf));
    header('Content-Disposition: inline; filename="WO_Material_List_' . preg_replace('/[^A-Z0-9]/', '', $no) . '.pdf"');
    header('X-Content-Type-Options: nosniff');
    echo $pdf;
    exit;
} catch (Throwable $e) {
    error_log("printWorkOrder: " . $e->getMessage());
    apiResponse(false, "Unable to print. Please try again.", null, 500);
}
