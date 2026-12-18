<?php
/*
 * MRP Calculation report (old reports mrp_calculation), as a PDF: the batches of every level per item, then the RM and PM
 * per item type.
 * Request:  GET ?id=<ID>
 * Response: application/pdf (inline); a JSON error otherwise.
 */

require_once __DIR__ . "/mrpCalcCommon.php";
require_once __DIR__ . "/../../../vendor/autoload.php";

use Mpdf\Mpdf;

$h = fn($v) => htmlspecialchars(trim((string)$v), ENT_QUOTES, 'UTF-8');

try {
    eppMrpAccess($empCode);
    $site = eppAdiSite();
    $id = trim((string)($_GET['id'] ?? ''));
    if (!preg_match('/^\d{1,15}$/', $id) || !($calc = eppMrpCalc($site, $id))) {
        apiResponse(false, "This calculation wasn't found for the chosen company.", null, 404);
    }
    $comp = multiRec(
        "SELECT F.DESCR FROM BCS_FINENT F JOIN BCS_SITE S ON S.FIN_ENTITY = F.FIN_ENTITY WHERE S.SITE_CODE = :p_s",
        [':p_s' => $site]
    )[0]['DESCR'] ?? '';

    $batches = multiRec(
        "SELECT P.ITEM_CODE, I.DESCR, SI.UNIT, " . eppWoNum('SUM(P.REQ_QTY)') . " AS REQ,
                " . eppWoNum('NVL(PRODUCTION_PROC.GET_ITEM_STOCK(SYSDATE, P.ITEM_CODE, :p_site, SI.LOC_CODE_APRV), 0)') . " AS STK,
                " . eppWoNum('NVL(PRODUCTION_PROC.GET_WO_ITEM_INPROG(P.ITEM_CODE, :p_site), 0)') . " AS INP,
                " . eppWoNum('NVL(PRODUCTION_PROC.GET_WO_ITEM_OPEN(P.ITEM_CODE, :p_site), 0)') . " AS OPN
           FROM BCS_SF_CALC_BATCH_PLAN P
           JOIN BCS_ITEM I ON I.ITEM_CODE = P.ITEM_CODE
           LEFT JOIN BCS_SITE_ITEMS SI ON SI.ITEM_CODE = P.ITEM_CODE AND SI.SITE_CODE = :p_site
          WHERE P.SFCALC_ID = " . eppItemNumSql(':p_id') . "
          GROUP BY P.ITEM_CODE, I.DESCR, SI.UNIT, SI.LOC_CODE_APRV
          ORDER BY I.DESCR, P.ITEM_CODE",
        [':p_site' => $site, ':p_id' => $id]
    ) ?: [];

    $html = '<div class="co">' . $h($comp) . '</div><div class="sub">Site Code : ' . $h($site)
        . '<br>Report Name : Material Requirement Planning (MRP Calculation)<br>Month : ' . $h(eppMrpMonthText($calc['month'])) . '</div>';
    $html .= '<table class="grid"><thead><tr><th class="c" style="width:4%">No</th><th style="width:11%">Item Code</th><th style="width:41%">Description</th>'
        . '<th class="c" style="width:6%">Unit</th><th class="r" style="width:9.5%">Stock</th><th class="r" style="width:9.5%">In Progress</th>'
        . '<th class="r" style="width:9.5%">Not In Progress</th><th class="r" style="width:9.5%">Required Quantity</th></tr></thead><tbody>';
    foreach ($batches as $i => $r) {
        $html .= '<tr><td class="c">' . ($i + 1) . '</td><td>' . $h($r['ITEM_CODE']) . '</td><td>' . $h($r['DESCR']) . '</td><td class="c">'
            . $h($r['UNIT']) . '</td><td class="r">' . eppWoQ3($r['STK']) . '</td><td class="r">' . eppWoQ3($r['INP']) . '</td><td class="r">'
            . eppWoQ3($r['OPN']) . '</td><td class="r">' . eppWoQ3($r['REQ']) . '</td></tr>';
    }
    if (!$batches) {
        $html .= '<tr><td colspan="8" class="c">No batches calculated.</td></tr>';
    }
    $html .= '</tbody></table>';

    $html .= '<table class="grid"><thead><tr><th class="c" style="width:4%">No</th><th style="width:11%">Item Code</th><th style="width:41%">Description</th>'
        . '<th class="c" style="width:6%">Unit</th><th class="r" style="width:9.5%">Stock</th><th class="r" style="width:9.5%">Purchase Lead Time (Days)</th>'
        . '<th class="r" style="width:9.5%">Norms of Stock (Days)</th><th class="r" style="width:9.5%">Req Order Qty</th></tr></thead><tbody>';
    $any = false;
    foreach (EPP_MRP_SERIES as $ser) {
        $rows = eppMrpMaterials($site, $id, $ser);
        usort($rows, fn($a, $b) => [$a['itemType'], $a['descr']] <=> [$b['itemType'], $b['descr']]);
        if (!$rows) {
            continue;
        }
        $any = true;
        $html .= '<tr><td colspan="8" class="ser"><b>' . $ser . '</b></td></tr>';
        $type = null;
        foreach ($rows as $i => $r) {
            if ($type !== $r['itemType']) {
                $type = $r['itemType'];
                $html .= '<tr><td colspan="8" class="typ">' . $h($r['itemTypeText']) . '</td></tr>';
            }
            $html .= '<tr><td class="c">' . ($i + 1) . '</td><td>' . $h($r['itemCode']) . '</td><td>' . $h($r['descr']) . '</td><td class="c">'
                . $h($r['unit']) . '</td><td class="r">' . $h($r['stock']) . '</td><td class="r">' . $h($r['leadTime']) . '</td><td class="r">'
                . $h($r['normDays']) . '</td><td class="r">' . $h($r['reqOrder']) . '</td></tr>';
        }
    }
    if (!$any) {
        $html .= '<tr><td colspan="8" class="c">No materials calculated.</td></tr>';
    }
    $html .= '</tbody></table>';

    $css = 'body{font-family:helvetica,sans-serif;font-size:8pt} table{border-collapse:collapse;width:100%;font-size:8pt}
        .co{font-size:12pt;font-weight:bold} .sub{font-size:9.5pt;font-weight:bold;margin-bottom:3mm} .c{text-align:center} .r{text-align:right}
        .grid{margin-top:3mm} .grid th,.grid td{border:0.2mm solid #000;padding:1mm 1.5mm;vertical-align:top} .grid th{background:#d5d3d3;text-align:left}
        .grid th.c{text-align:center} .grid th.r{text-align:right} .ser{background:#e4e4e4} .typ{background:#f4f4f4}';
    $tempDir = sys_get_temp_dir() . '/mpdf';
    if (!is_dir($tempDir)) {
        @mkdir($tempDir, 0775, true);
    }
    $mpdf = new Mpdf(['format' => 'A4-L', 'margin_left' => 10, 'margin_right' => 10, 'margin_top' => 10, 'margin_bottom' => 14, 'margin_footer' => 6, 'tempDir' => $tempDir]);
    $mpdf->SetTitle("MRP Calculation {$calc['month']}");
    $mpdf->SetHTMLFooter('<div style="text-align:right;font-size:7.5pt">Page {PAGENO} of {nbpg}</div>');
    $mpdf->WriteHTML($css, \Mpdf\HTMLParserMode::HEADER_CSS);
    $mpdf->WriteHTML($html, \Mpdf\HTMLParserMode::HTML_BODY);
    $pdf = $mpdf->Output('', \Mpdf\Output\Destination::STRING_RETURN);

    header_remove('Content-Type');
    header('Content-Type: application/pdf');
    header('Content-Length: ' . strlen($pdf));
    header('Content-Disposition: inline; filename="MRP_Calculation_' . $calc['month'] . '.pdf"');
    header('X-Content-Type-Options: nosniff');
    echo $pdf;
    exit;
} catch (Throwable $e) {
    error_log("printMrpCalc: " . $e->getMessage());
    apiResponse(false, "Unable to print. Please try again.", null, 500);
}
