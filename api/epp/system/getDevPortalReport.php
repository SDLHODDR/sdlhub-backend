<?php
/*
 * Development Portal: PDF report of the points the List tab shows (old "Report",
 * reports/admin.php dev_portal()).
 * Request:  GET - the List filters { from, to, type, status, pointNo }
 * Response: application/pdf (inline). Points grouped by type, each with its number, date,
 *           user, status, title, description and the rest of its log, oldest first; each
 *           type starts on a new page, as before.
 */

require_once __DIR__ . "/devPortalCommon.php";
require_once __DIR__ . "/../../../vendor/autoload.php";

use Mpdf\Mpdf;

try {
    [$whereSql, $binds] = devListWhere($empCode, $_GET);

    $points = multiRec(
        "SELECT Q.ID, TO_CHAR(Q.QDATE, 'DD-Mon-YYYY') AS QDT, Q.QTYPE, Q.QLABEL, Q.STATUS,
                TO_CHAR(Q.CL_DATE, 'DD-Mon-YYYY') AS CLDT,
                TRIM(Q.CHG_BY) AS CHG_BY, " . devUserNameSql('Q.CHG_BY') . " AS USER_NAME
           FROM BCS_SUPPORT_Q Q
          WHERE {$whereSql}
          ORDER BY Q.QTYPE, Q.QDATE, Q.ID",
        $binds
    );
    if (!$points) {
        apiResponse(false, "There are no points to report for these filters.", null, 404);
    }

    $logs = multiRec(
        "SELECT L.QID, L.ID, TO_CHAR(L.QLOG_DATE, 'DD-Mon-YYYY') AS LDT, L.QDESCR,
                TRIM(L.CHG_BY) AS CHG_BY, " . devUserNameSql('L.CHG_BY') . " AS USER_NAME
           FROM BCS_SUPPORT_Q_LOG L
           JOIN BCS_SUPPORT_Q Q ON Q.ID = L.QID
          WHERE {$whereSql}
          ORDER BY L.QID, L.ID",
        $binds
    );
    $logsByPoint = [];
    foreach ($logs as $l) {
        $logsByPoint[(string)$l['QID']][] = $l;
    }

    $e = fn($v) => nl2br(htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'));

    // What the report covers, from the filters.
    $pointNo = trim((string)($_GET['pointNo'] ?? ''));
    if ($pointNo !== '') {
        $covers = "Point No {$pointNo}";
    } else {
        $covers = date('d-M-Y', strtotime($_GET['from'])) . " to " . date('d-M-Y', strtotime($_GET['to']));
        $type = strtoupper(trim((string)($_GET['type'] ?? '')));
        $status = strtoupper(trim((string)($_GET['status'] ?? '')));
        $covers .= " | Type: " . ($type !== '' ? $type : 'All') . " | Status: " . (DEV_STATUS[$status] ?? 'All');
    }

    $byType = [];
    foreach ($points as $p) {
        $byType[$p['QTYPE']][] = $p;
    }

    $css = "
        body { font-family: sans-serif; font-size: 9pt; color: #1f2937; }
        .rep-head { border-bottom: 1.5px solid #0d2b4d; padding-bottom: 4px; margin-bottom: 10px; }
        .rep-title { font-size: 13pt; font-weight: bold; color: #0d2b4d; }
        .rep-sub { font-size: 8.5pt; color: #4b5563; }
        .type { font-size: 11pt; font-weight: bold; color: #e67e00; margin: 6px 0 6px; }
        .point { border: 0.6px solid #6b7280; padding: 6px 8px; margin-bottom: 8px; }
        .meta td { font-size: 8.5pt; padding: 0 0 3px 0; }
        .label { color: #6b7280; }
        .log { margin-top: 4px; }
        .log-title { text-decoration: underline; font-size: 8.5pt; }
        .log-line { font-size: 8.5pt; margin: 2px 0 0 0; }
    ";

    $html = '';
    $typeNo = 0;
    foreach ($byType as $type => $list) {
        if ($typeNo++ > 0) {
            $html .= '<pagebreak />';
        }
        $html .= '<div class="rep-head">
                    <div class="rep-title">Development Point</div>
                    <div class="rep-sub">As on ' . date('d-M-Y') . ' &nbsp;|&nbsp; ' . $e($covers) . '</div>
                  </div>
                  <div class="type">' . $e($type) . ' (' . count($list) . ')</div>';

        foreach ($list as $p) {
            $entries = $logsByPoint[(string)$p['ID']] ?? [];
            $first = array_shift($entries); // the description
            $status = DEV_STATUS[$p['STATUS']] ?? $p['STATUS'];
            if ($p['STATUS'] === 'C' && $p['CLDT']) {
                $status .= " on {$p['CLDT']}";
            }

            $logHtml = '';
            if ($entries) {
                $logHtml = '<div class="log"><span class="log-title">Log</span>';
                foreach ($entries as $i => $l) {
                    $logHtml .= '<div class="log-line">' . ($i + 1) . ') ' . $e($l['LDT']) . ' : '
                        . $e($l['USER_NAME'] ?: $l['CHG_BY']) . ' : ' . $e($l['QDESCR']) . '</div>';
                }
                $logHtml .= '</div>';
            }

            $html .= '<div class="point">
                <table class="meta" width="100%" cellspacing="0"><tr>
                    <td width="14%"><span class="label">No :</span> <b>' . $e($p['ID']) . '</b></td>
                    <td width="24%"><span class="label">Date :</span> ' . $e($p['QDT']) . '</td>
                    <td width="36%"><span class="label">By :</span> ' . $e($p['USER_NAME'] ?: $p['CHG_BY']) . '</td>
                    <td width="26%"><span class="label">Status :</span> ' . $e($status) . '</td>
                </tr></table>
                <div><span class="label">Title :</span> <b>' . $e($p['QLABEL']) . '</b></div>
                <div style="margin-top:3px;"><span class="label">Description :</span> ' . $e($first['QDESCR'] ?? '') . '</div>
                ' . $logHtml . '
            </div>';
        }
    }

    $tempDir = sys_get_temp_dir() . '/mpdf';
    if (!is_dir($tempDir)) {
        @mkdir($tempDir, 0775, true);
    }
    $mpdf = new Mpdf([
        'format' => 'A4',
        'margin_left' => 12, 'margin_right' => 12, 'margin_top' => 12, 'margin_bottom' => 14,
        'tempDir' => $tempDir,
    ]);
    $mpdf->SetTitle('Development Point');
    $mpdf->SetFooter('Development Point|Printed ' . date('d-M-Y H:i') . '|Page {PAGENO} of {nbpg}');
    $mpdf->WriteHTML($css, \Mpdf\HTMLParserMode::HEADER_CSS);
    $mpdf->WriteHTML($html, \Mpdf\HTMLParserMode::HTML_BODY);
    $pdf = $mpdf->Output('', \Mpdf\Output\Destination::STRING_RETURN);

    header_remove('Content-Type');
    header('Content-Type: application/pdf');
    header('Content-Length: ' . strlen($pdf));
    header('Content-Disposition: inline; filename="Development_Point_' . date('Ymd') . '.pdf"');
    header('X-Content-Type-Options: nosniff');
    echo $pdf;
    exit;
} catch (Throwable $e) {
    error_log("getDevPortalReport: " . $e->getMessage());
    apiResponse(false, "Unable to create the report.", null, 500);
}
