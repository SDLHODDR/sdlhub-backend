<?php
/*
 * Sales Order: the order report (old reports/sales.php rep_so_report), as PDF.
 * Request:  GET ?so=<SALE_ORDER>[&task=1]
 * Response: application/pdf (inline); a JSON error otherwise.
 *
 * Per line: chargeable and free quantity, the order's price list rate, the trade price (MIS list, else the order's
 * list) and the total at the order's rate, as before.
 */

require_once __DIR__ . "/soCommon.php";
require_once __DIR__ . "/../../../vendor/autoload.php";

use Mpdf\Mpdf;

$h = fn($v) => htmlspecialchars(trim((string)$v), ENT_QUOTES, 'UTF-8');

try {
    eppSoAccess($empCode);
    $soNo = mb_strtoupper(trim((string)($_GET['so'] ?? '')));
    $fromTask = ($_GET['task'] ?? '') === '1';
    $so = eppSoRow($soNo);
    if (!$so || (!$fromTask && eppSoT($so['SITE_CODE']) !== eppTaskSite())) {
        apiResponse(false, "Sale order {$soNo} wasn't found for the chosen company.", null, 404);
    }
    $site = eppSoT($so['SITE_CODE']);
    [$fe] = eppSoFin($site);
    $company = eppSoT(multiRec("SELECT DESCR FROM BCS_FINENT WHERE FIN_ENTITY = :p_fe", [':p_fe' => $fe])[0]['DESCR'] ?? '');
    $rows = multiRec(
        "SELECT D.ID, D.ITEM_CODE, C.DESCR, S.UNIT, TO_CHAR(NVL(D.QUANTITY, 0)) AS QTY,
                (SELECT TO_CHAR(NVL(SUM(I.QUANTITY), 0)) FROM BCS_SO_ITEMS I WHERE I.SALE_ORDER = D.SALE_ORDER AND I.ITEM_REF = D.ID AND I.NATURE = 'F') AS FREE,
                TO_CHAR(" . eppSoRateSql(':p_pl', 'D.ITEM_CODE') . ") AS RATE,
                TO_CHAR(NVL(NULLIF(" . eppSoRateSql(':p_mis', 'D.ITEM_CODE') . ", 0), " . eppSoRateSql(':p_pl2', 'D.ITEM_CODE') . ")) AS TP
           FROM BCS_SO_DETAILS D JOIN BCS_ITEM C ON C.ITEM_CODE = D.ITEM_CODE
           LEFT JOIN BCS_SITE_ITEMS S ON S.ITEM_CODE = D.ITEM_CODE AND S.SITE_CODE = :p_site
          WHERE D.SALE_ORDER = :p_so ORDER BY D.ID",
        [':p_pl' => eppSoT($so['PRICE_LIST']), ':p_mis' => eppSoMisList($fe), ':p_pl2' => eppSoT($so['PRICE_LIST']), ':p_site' => $site, ':p_so' => $soNo]
    ) ?: [];

    $n = fn($v, $d) => number_format((float)eppPoNumText($v), $d, '.', '');
    $body = '';
    $sum = 0.0;
    foreach ($rows as $i => $r) {
        $free = (float)eppPoNumText($r['FREE']);
        $chg = (float)eppPoNumText($r['QTY']) - $free;
        $total = $chg * (float)eppPoNumText($r['RATE']);
        $sum += $total;
        $body .= '<tr><td class="c">' . ($i + 1) . '</td><td>' . $h($r['DESCR']) . ' - ' . $h($r['ITEM_CODE']) . '</td>'
            . '<td class="c">' . $h($r['UNIT']) . '</td><td class="r">' . number_format($chg, 0, '.', '') . '</td>'
            . '<td class="r">' . number_format($free, 0, '.', '') . '</td><td class="r">' . $n($r['RATE'], 2) . '</td>'
            . '<td class="r">' . $n($r['TP'], 2) . '</td><td class="r">' . number_format($total, 2, '.', '') . '</td></tr>';
    }
    if (!$rows) {
        $body = '<tr><td colspan="8" class="c">No items.</td></tr>';
    }
    $html = '<div class="head"><div class="co">' . $h($company) . '</div>Site Code : ' . $h($site) . '<br>Report Name : Sale Order<br>'
        . 'Order No : ' . $h($soNo) . ' &nbsp; Date : ' . $h(date('d-M-Y', strtotime((string)$so['ORD_ISO']))) . '<br>'
        . 'Customer : ' . $h($so['CUST_CODE']) . ' - ' . $h($so['CUST_NAME']) . '</div>'
        . '<table class="grid"><thead><tr><th style="width:5%">Sr</th><th style="width:32%">Item Description</th><th style="width:10%">Unit</th>'
        . '<th style="width:11%">Quantity</th><th style="width:10%">Free Qty</th><th style="width:10%">Rate</th><th style="width:10%">TP</th>'
        . '<th style="width:12%">Total</th></tr></thead><tbody>' . $body
        . '<tr><td colspan="7" class="r"><b>Total Amount</b></td><td class="r"><b>' . number_format($sum, 2, '.', '') . '</b></td></tr></tbody></table>';
    $css = 'body { font-family: sans-serif; font-size: 9pt; } .head { font-size: 10pt; font-weight: bold; margin-bottom: 5mm; }
        .co { font-size: 12pt; } table.grid { width: 100%; border-collapse: collapse; font-size: 8pt; }
        table.grid th, table.grid td { border: 0.2mm solid #000; padding: 1.2mm; vertical-align: top; } table.grid th { background: #eee; }
        .r { text-align: right; } .c { text-align: center; }';

    $tempDir = sys_get_temp_dir() . '/mpdf';
    if (!is_dir($tempDir)) {
        @mkdir($tempDir, 0775, true);
    }
    $mpdf = new Mpdf(['format' => 'A4', 'margin_left' => 10, 'margin_right' => 10, 'margin_top' => 10, 'margin_bottom' => 12, 'tempDir' => $tempDir]);
    $mpdf->SetTitle("Sale Order {$soNo}");
    $mpdf->SetFooter('Sale Order ' . $soNo . '||Page {PAGENO} of {nbpg}');
    $mpdf->WriteHTML($css, \Mpdf\HTMLParserMode::HEADER_CSS);
    $mpdf->WriteHTML($html, \Mpdf\HTMLParserMode::HTML_BODY);
    $pdf = $mpdf->Output('', \Mpdf\Output\Destination::STRING_RETURN);

    header_remove('Content-Type');
    header('Content-Type: application/pdf');
    header('Content-Length: ' . strlen($pdf));
    header('Content-Disposition: inline; filename="Sale_Order_' . $soNo . '.pdf"');
    header('X-Content-Type-Options: nosniff');
    echo $pdf;
    exit;
} catch (Throwable $e) {
    error_log("printSalesOrder: " . $e->getMessage());
    apiResponse(false, "Unable to print. Please try again.", null, 500);
}
