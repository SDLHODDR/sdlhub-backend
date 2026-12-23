<?php
/*
 * PDC Mail (see pdcMailCommon.php), as PDF.
 * Request:  GET ?type=T&ageing=<cust> -> the customer's receivable ageing (what the mail encloses)
 *           GET ?type=T&report=1      -> the Collection Report of the type's customers
 * Response: application/pdf (inline); a JSON error otherwise.
 */

require_once __DIR__ . "/pdcMailCommon.php";

try {
    eppPdcmAccess($empCode);
    [$site, $fin] = eppAcSite();
    $type = eppPdcmType($_GET['type'] ?? '');
    $period = eppPdcmPeriod();
    $company = eppPdcmCompany($fin);
    $h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');

    if (isset($_GET['ageing'])) {
        $cust = eppItemText($_GET['ageing']);
        if (!eppPdcmRows($site, $type, $period, [$cust])) {
            apiResponse(false, "This customer isn't set up for PDC at {$site}.", null, 404);
        }
        $a = eppPdcmAgeing($site, $type, [$cust], $period['asOn'])[$cust] ?? null;
        $pdf = eppPdcmPdf(eppPdcmAgeingHtml($company, $site, $cust, $a, $period['asOnText']), "Receivable Ageing {$cust}");
        eppPdcmSendPdf($pdf, "ageing_{$cust}.pdf");
    }

    $rows = eppPdcmRows($site, $type, $period);
    $counts = [];
    foreach ($rows as $r) {
        $counts[$r['code']] = count($r['cheques']);
    }
    $body = '';
    foreach ($rows as $i => $r) {
        $body .= '<tr><td class="c">' . ($i + 1) . '</td><td>' . $h($r['state']) . '</td><td>' . $h($r['code']) . '</td><td>' . $h($r['name']) . '</td>'
            . '<td>' . $h($r['tele']) . '</td><td>' . $h($r['email']) . '</td><td class="r">' . $h($r['total']) . '</td>'
            . '<td class="c">' . $counts[$r['code']] . '</td></tr>';
    }
    if (!$rows) {
        $body = '<tr><td colspan="8" class="c">No data found.</td></tr>';
    }
    $html = '<div class="head"><div class="co">' . $h($company) . '</div>Site Code : ' . $h($site) . '<br>Report Name : Collection Report<br>'
        . 'As On Date : ' . $h($period['asOnText']) . '</div>'
        . '<table class="grid"><thead><tr><th style="width:4%">No</th><th style="width:6%">State Code</th><th style="width:8%">Code</th>'
        . '<th style="width:30%">Customer Name</th><th style="width:20%">Phone</th><th style="width:16%">Email Id</th>'
        . '<th style="width:9%">Due Amount</th><th style="width:7%">Cheque Count</th></tr></thead><tbody>' . $body . '</tbody></table>';
    eppPdcmSendPdf(eppPdcmPdf($html, 'Collection Report', 'P'), 'collection_report.pdf');
} catch (Throwable $e) {
    eppAcFail($e, "printPdcMail", "Unable to make the report.");
}
