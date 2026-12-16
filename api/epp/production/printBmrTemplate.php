<?php
/*
 * BMR Template: the blank batch manufacturing record of a template (old reports/pdfReport/rept_wo_bmr_template.php), as a PDF.
 * Request:  GET ?id=<ID>
 * Response: application/pdf (inline); a JSON error otherwise.
 */

require_once __DIR__ . "/bmrTemplateCommon.php";
require_once __DIR__ . "/../../../vendor/autoload.php";

use Mpdf\Mpdf;

$h = fn($v) => htmlspecialchars(trim((string)$v), ENT_QUOTES, 'UTF-8');

try {
    eppBtpAccess($empCode);
    $id = trim((string)($_GET['id'] ?? ''));
    $t = ctype_digit($id) ? (multiRec(
        "SELECT M.TEMP_DESCR, M.SITE_CODE, M.REF_URL,
                (SELECT MAX(P.BPROC_DESC) FROM BCS_BMR_PROCESSES P WHERE P.BPROC_ID = M.BPROC_ID) AS PROCESS
           FROM BCS_BMR_TEMPLATE M WHERE M.ID = :p_id",
        [':p_id' => $id]
    )[0] ?? null) : null;
    if (!$t) {
        apiResponse(false, "This template wasn't found.", null, 404);
    }
    $file = eppBtpLayoutFile((string)$t['REF_URL']);
    if ($file === null) {
        apiResponse(false, "This template's form isn't available in SDL Hub yet.", null, 404);
    }
    // The company's head, from the template's own company.
    $site = trim((string)$t['SITE_CODE']) ?: eppTaskSite();
    $comp = multiRec(
        "SELECT F.* FROM BCS_FINENT F JOIN BCS_SITE S ON S.FIN_ENTITY = F.FIN_ENTITY WHERE S.SITE_CODE = :p_s",
        [':p_s' => $site]
    )[0] ?? [];
    $fe = trim((string)($comp['FIN_ENTITY'] ?? ''));
    $title = fn($v) => $h(ucwords(strtolower(trim((string)$v))));
    $logoFile = __DIR__ . '/../payroll/payslipLogo/' . preg_replace('/[^A-Z0-9]/', '', $fe) . '.jpg';
    $logo = is_file($logoFile) ? '<img src="' . $h($logoFile) . '" style="height:14mm" />' : '';
    $tele = implode(' / ', array_filter([trim((string)($comp['TELE1'] ?? '')), trim((string)($comp['TELE2'] ?? ''))]));

    $process = $h($t['PROCESS'] ?? '');
    $html = '<table class="w"><tr><td style="width:20%">' . $logo . '</td><td class="c" style="width:60%">'
        . '<div class="co">' . $h($comp['DESCR'] ?? '') . '</div>Regd. ' . ($fe !== 'OPL' ? '&amp; Admn. ' : '') . 'office : '
        . $title($comp['ADDR1'] ?? '') . '<br>' . $title($comp['ADDR2'] ?? '') . '<br>'
        . $title($comp['CITY'] ?? '') . ' - ' . $h($comp['PIN'] ?? '') . '.<br>Phone : ' . $h($tele) . '</td><td style="width:20%"></td></tr></table>'
        . '<div class="title">BATCH MANUFACTURING RECORD</div><div class="title">' . $process . '</div>'
        . '<table class="w info"><tr><td colspan="2"><b>Product :</b></td><td colspan="2"><b>Batch No. :</b></td></tr>'
        . '<tr><td style="width:25%"><b>Started at :</b></td><td style="width:25%"><b>Completed at :</b></td>'
        . '<td style="width:25%"><b>Total time :</b> [HH:MI]</td><td style="width:25%"><b>Work Order No :</b></td></tr></table>'
        . file_get_contents($file);

    $css = 'body{font-family:helvetica,sans-serif;font-size:8pt} table.w{width:100%;font-size:8pt} .c{text-align:center}'
        . '.co{font-size:12pt;font-weight:bold} .title{border-top:0.2mm solid #000;text-align:center;font-size:10pt;font-weight:bold;padding:1.5mm 0}'
        . '.info td{padding:1.5mm 1mm} .info{margin-bottom:2mm} table{border-collapse:collapse}';

    $tempDir = sys_get_temp_dir() . '/mpdf';
    if (!is_dir($tempDir)) {
        @mkdir($tempDir, 0775, true);
    }
    $mpdf = new Mpdf(['format' => 'A4', 'margin_left' => 10, 'margin_right' => 10, 'margin_top' => 10, 'margin_bottom' => 12, 'margin_footer' => 5, 'tempDir' => $tempDir]);
    $mpdf->SetTitle('BMR - ' . trim((string)$t['TEMP_DESCR']));
    $mpdf->WriteHTML($css, \Mpdf\HTMLParserMode::HEADER_CSS);
    $mpdf->WriteHTML($html, \Mpdf\HTMLParserMode::HTML_BODY);
    $pdf = $mpdf->Output('', \Mpdf\Output\Destination::STRING_RETURN);

    header_remove('Content-Type');
    header('Content-Type: application/pdf');
    header('Content-Length: ' . strlen($pdf));
    header('Content-Disposition: inline; filename="BMR_' . preg_replace('/[^A-Za-z0-9]+/', '_', (string)($t['PROCESS'] ?? $id)) . '.pdf"');
    header('X-Content-Type-Options: nosniff');
    echo $pdf;
    exit;
} catch (Throwable $e) {
    error_log("printBmrTemplate: " . $e->getMessage());
    apiResponse(false, "Unable to print. Please try again.", null, 500);
}
