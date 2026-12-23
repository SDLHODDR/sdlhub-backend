<?php
/*
 * Accounts > Budget > Budget Groups: the Budget Summary / Summary Details as a PDF (old reports/account.php
 * budget_summary / budget_summary_det, A4 landscape).
 * Request:  GET ?kind=summary|detail&id=<BUDGET_ID>&from=<YYYYMM>&to=<YYYYMM>
 * Response: the PDF; errors as JSON.
 */

require_once __DIR__ . "/budgetCommon.php";
require_once __DIR__ . "/../../../vendor/autoload.php";

$h = fn($v) => htmlspecialchars(trim((string)$v), ENT_QUOTES, 'UTF-8');
$n0 = fn($v) => $v === null ? '-' : number_format((float)$v, 0, '.', ',');

try {
    eppBdgAccess($empCode);
    $kind = (string)($_GET['kind'] ?? 'summary');
    if (!in_array($kind, ['summary', 'detail'], true)) {
        apiResponse(false, "Unknown print.", null, 400);
    }
    $bud = eppBdgRow(trim((string)($_GET['id'] ?? '')));
    if (!$bud) {
        apiResponse(false, "This budget wasn't found.", null, 404);
    }
    $periods = array_column(eppBdgPeriods($bud), 'value');
    $from = trim((string)($_GET['from'] ?? ''));
    $to = trim((string)($_GET['to'] ?? ''));
    if (!in_array($from, $periods, true) || !in_array($to, $periods, true)) {
        apiResponse(false, "Please select the months from and to, within the budget.", null, 400);
    }
    if ($to < $from) {
        apiResponse(false, "The month to can't be before the month from.", null, 400);
    }
    $fe = eppBdgT(multiRec("SELECT TRIM(FIN_ENTITY) AS F FROM BCS_BUDGETS WHERE BUDGET_ID = TO_NUMBER(:p_id)", [':p_id' => $bud['id']])[0]['F'] ?? '');
    $co = eppBdgT(multiRec("SELECT DESCR FROM BCS_FINENT WHERE TRIM(FIN_ENTITY) = :p_fe", [':p_fe' => $fe])[0]['DESCR'] ?? '');
    $fromTxt = date('d-M-Y', strtotime(substr($from, 0, 4) . '-' . substr($from, 4, 2) . '-01'));
    $toTxt = date('t-M-Y', strtotime(substr($to, 0, 4) . '-' . substr($to, 4, 2) . '-01'));
    $title = $kind === 'summary' ? 'Budget Summary' : 'Budget Summary Details';
    $head = '<div class="hd"><div class="co">' . $h($co) . '</div>Site Code : ' . $h($bud['sites']) . '<br>Report Name : '
        . $h($title . ' - ' . $bud['descr']) . '<br>Date : ' . $fromTxt . ' To ' . $toTxt . '</div>';
    $css = 'body{font-family:sans-serif;font-size:7.5pt} .hd{font-size:9pt;font-weight:bold;margin-bottom:4mm} .co{font-size:11pt}
        table{border-collapse:collapse;width:100%} th,td{border:0.15mm solid #000;padding:1.2mm 1mm} th{background:#e9ecef}
        .r{text-align:right} .c{text-align:center} .top{background:#e5e5e5} .fx{background:#abf7ab} .gt td{background:#f0f0f0;font-weight:bold}
        .g td{font-weight:bold}';

    if ($kind === 'summary') {
        $s = eppBdgSummary($bud, $from, $to);
        $th1 = '';
        $th2 = '';
        foreach ($s['periods'] as $p) {
            $th1 .= '<th colspan="2">' . $h($p['label']) . '</th>';
            $th2 .= '<th>Budget</th><th>Actual</th>';
        }
        $body = '';
        foreach ($s['rows'] as $r) {
            $cls = $r['formula'] ? 'fx' : ($r['top'] ? 'top' : '');
            $body .= '<tr class="' . $cls . '"><td>' . $h(trim($r['ser'] . '  ' . $r['descr'])) . '</td>';
            foreach ($s['periods'] as $p) {
                [$b, $a] = $r['months'][$p['value']];
                $body .= '<td class="r">' . $n0($b) . '</td><td class="r">' . $n0($a) . '</td>';
            }
            $body .= '<td class="r">' . $n0($r['total'][0]) . '</td><td class="r">' . $n0($r['total'][1]) . '</td></tr>';
        }
        if ($body === '') {
            $body = '<tr><td class="c" colspan="' . (3 + 2 * count($s['periods'])) . '">No groups in this budget.</td></tr>';
        }
        $html = $head . '<table><thead><tr><th rowspan="2">Description</th>' . $th1 . '<th colspan="2">Total</th></tr><tr>' . $th2
            . '<th>Budget</th><th>Actual</th></tr></thead><tbody>' . $body . '</tbody></table>';
    } else {
        $s = eppBdgSummaryDetail($bud, $from, $to);
        $th = '';
        foreach ($s['periods'] as $p) {
            $th .= '<th>' . $h($p['label']) . '</th>';
        }
        $dash = str_repeat('<td class="c">-</td>', count($s['periods']));
        $body = '';
        foreach ($s['groups'] as $g) {
            $body .= '<tr class="g"><td colspan="3">' . $h($g['descr']) . '</td>' . $dash . '<td class="r">'
                . ($g['total'] === null ? '' : $n0($g['total'])) . '</td></tr>';
            foreach ($g['lines'] as $l) {
                $body .= '<tr><td>' . $h($l['acct']) . '</td><td>' . $h($l['cctr']) . '</td><td>' . $h($l['anal']) . '</td>';
                foreach ($s['periods'] as $p) {
                    $v = $l['months'][$p['value']];
                    $body .= $v === null ? '<td class="c">-</td>' : '<td class="r">' . $n0($v) . '</td>';
                }
                $body .= '<td class="r"><b>' . $n0($l['total']) . '</b></td></tr>';
            }
        }
        $gt = '';
        foreach ($s['periods'] as $p) {
            $v = $s['totals'][$p['value']];
            $gt .= '<td class="r">' . ($v != 0 ? $n0($v) : '-') . '</td>';
        }
        $body .= '<tr class="gt"><td colspan="3">Grand Total</td>' . $gt . '<td class="r">' . $n0($s['total']) . '</td></tr>';
        $html = $head . '<div style="margin-bottom:2mm">Actual amounts</div><table><thead><tr><th>Account</th><th>Cost Center</th>'
            . '<th>Analysis Code</th>' . $th . '<th>Total</th></tr></thead><tbody>' . $body . '</tbody></table>';
    }

    $tempDir = sys_get_temp_dir() . '/mpdf';
    if (!is_dir($tempDir)) {
        @mkdir($tempDir, 0775, true);
    }
    $mpdf = new \Mpdf\Mpdf(['format' => 'A4-L', 'margin_left' => 8, 'margin_right' => 8, 'margin_top' => 8, 'margin_bottom' => 12, 'tempDir' => $tempDir]);
    $file = preg_replace('/[^A-Za-z0-9._-]/', '_', str_replace(' ', '_', $title) . '_' . $bud['id']);
    $mpdf->SetTitle($file);
    $mpdf->SetFooter('|Printed on ' . date('d-m-Y h:i:s A') . '|Page {PAGENO} of {nbpg}');
    $mpdf->WriteHTML($css, \Mpdf\HTMLParserMode::HEADER_CSS);
    $mpdf->WriteHTML($html, \Mpdf\HTMLParserMode::HTML_BODY);
    $pdf = $mpdf->Output('', \Mpdf\Output\Destination::STRING_RETURN);

    header_remove('Content-Type');
    header('Content-Type: application/pdf');
    header('Content-Length: ' . strlen($pdf));
    header('Content-Disposition: inline; filename="' . $file . '.pdf"');
    header('X-Content-Type-Options: nosniff');
    echo $pdf;
    exit;
} catch (Throwable $e) {
    error_log("printBudget: " . $e->getMessage());
    apiResponse(false, "Unable to print. Please try again.", null, 500);
}
