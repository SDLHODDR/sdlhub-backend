<?php
/*
 * Insurance: Generate PDF (old insurance_sv.php?createFile). Makes the cover letter of every
 * insured employee of the site and group range (replacing the year's earlier one) and keeps
 * the letter details for the year.
 * Request:  POST { site, groupFrom, groupTo, letter: {refSDL|refOPL|refSHL, letterDate, policyFrom, policyTo, circularDate, emailDate, insurer} }
 * Response: { made, rows, letter }
 */

require_once __DIR__ . "/insuranceCommon.php";
require_once __DIR__ . "/../../../vendor/autoload.php";

use Mpdf\Mpdf;

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}
eppItemAccess($empCode, EPP_INS_PROC, EPP_INS_SCREEN, null, true);
@set_time_limit(600);

try {
    $fy = eppInsFy();
    [$site, $from, $to, $co] = eppInsScope($data, $empCode);
    if (!isset(EPP_INS_COMPANIES[$co])) {
        apiResponse(false, "No insurance letter is set up for the company of {$site}.", null, 400, ['site' => "No insurance letter is set up for this site's company."]);
    }
    $letter = eppInsLetterCheck(is_array($data['letter'] ?? null) ? $data['letter'] : [], $co);
    $emps = eppInsEmployees($fy, $site, $from, $to);
    if (!$emps) {
        apiResponse(false, "No insured employees in this range.", null, 400);
    }
    // Keep the year's details (the other companies' references as they were).
    $saved = eppInsLetterGet($fy);
    foreach (EPP_INS_LETTER_FIELDS as $f) {
        if (strpos($f, 'ref') !== 0 || $f === 'ref' . $co) {
            $saved[$f] = $letter[$f];
        }
    }
    eppInsLetterPut($fy, $saved);

    $dir = eppInsDir($fy, 'letters');
    $tmp = sys_get_temp_dir() . '/mpdf';
    $made = 0;
    foreach ($emps as $e) {
        $pdf = new Mpdf(['mode' => 'utf-8', 'format' => 'A4', 'margin_left' => 20, 'margin_right' => 18, 'margin_top' => 10, 'margin_bottom' => 10, 'tempDir' => $tmp]);
        $pdf->WriteHTML(eppInsLetterHtml($fy, $co, $e, $saved));
        $footer = eppInsImg($fy, EPP_INS_COMPANIES[$co]['footer'], 'style="width:190mm"');
        if ($footer !== '') {
            $pdf->SetHTMLFooter('<div style="text-align:center">' . $footer . '</div>');
        }
        $name = $e['code'] . '_letter_' . eppInsFySuffix($fy) . '.pdf';
        $pdf->Output(documentRootPath("{$dir}/{$name}"), \Mpdf\Output\Destination::FILE);
        $made++;
    }
    apiResponse(true, "{$made} letter(s) generated.", [
        'made'   => $made,
        'letter' => $saved,
        'rows'   => array_map(fn($r) => array_intersect_key($r, array_flip(['code', 'name', 'group', 'groupName', 'file', 'sizeKb', 'mailed', 'email'])),
            eppInsEmployees($fy, $site, $from, $to)),
    ]);
} catch (Throwable $e) {
    error_log("generateInsurance: " . $e->getMessage());
    apiResponse(false, "Unable to generate the letters.", null, 500);
}
