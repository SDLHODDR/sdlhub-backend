<?php
/*
 * Allocation Order: prints of a confirmed issue (old reports/pdfReport/item_issue.php), as PDF.
 * Request:  GET ?issueId=<BCS_ITEM_ISSUE.ID>&kind=letter    the covering letter: to the customer (one letter with every
 *                                                           line, grouped by division), else one letter per employee
 *           GET ?issueId=<id>&kind=address                  address labels (A5 landscape), one per employee (orders
 *                                                           without a customer)
 * Response: application/pdf (inline); a JSON error otherwise.
 *
 * The employee's address is the one saved on the order, else HRMS's. The old letter's signature images aren't
 * available here: the signatory's name is printed with space to sign.
 */

require_once __DIR__ . "/allocIssueCommon.php"; // allocOrderCommon.php + eppAliAccess (Allocation Order or Allocation Issue)
require_once __DIR__ . "/../../../vendor/autoload.php";

use Mpdf\Mpdf;

$h = fn($v) => htmlspecialchars(trim((string)$v), ENT_QUOTES, 'UTF-8');
$nl = fn($v) => nl2br($h($v));

try {
    eppAliAccess($empCode);
    $issueId = trim((string)($_GET['issueId'] ?? ''));
    $kind = (string)($_GET['kind'] ?? 'letter');
    $issue = ctype_digit($issueId) ? (multiRec(
        "SELECT S.ID, S.ORDER_ID, TO_CHAR(S.ISSUE_DATE, 'DD-Mon-YYYY') AS DT, S.REF_NO FROM BCS_ITEM_ISSUE S WHERE S.ID = TO_NUMBER(:p_id)",
        [':p_id' => $issueId]
    )[0] ?? null) : null;
    $o = $issue ? eppAloRow((string)$issue['ORDER_ID']) : null;
    if (!$o || trim((string)$o['SITE_CODE']) !== eppTaskSite()) {
        apiResponse(false, "This issue wasn't found for the chosen company.", null, 404);
    }
    $site = trim((string)$o['SITE_CODE']);
    $cust = trim((string)$o['CUST_CODE']);
    if ($kind === 'address' && $cust !== '') {
        apiResponse(false, "Address labels are for orders without a customer.", null, 400);
    }

    $lines = multiRec(
        "SELECT D.EMP_CODE, D.ITEM_CODE, I.QUANTITY, I.LOT_NO, I.AMOUNT, I.REF_NO, D.DIVSN, D.REMARKS, T.DESCR,
                E.EMP_FNAME || ' ' || E.EMP_LNAME AS NM
           FROM BCS_ITEM_ISSUE_DET I
           JOIN BCS_ITEM_ORDER_DET D ON D.ID = I.ORDER_DET_ID
           JOIN BCS_ITEM T ON T.ITEM_CODE = D.ITEM_CODE
           LEFT JOIN BCS_EMPLOYEE E ON E.EMP_CODE = D.EMP_CODE
          WHERE I.ISSUE_ID = TO_NUMBER(:p_id)
          ORDER BY D.DIVSN, D.EMP_CODE, D.ITEM_CODE",
        [':p_id' => $issueId]
    ) ?: [];
    if (!$lines) {
        apiResponse(false, "This issue has no lines.", null, 404);
    }
    $fin = trim((string)(multiRec(
        "SELECT F.DESCR FROM BCS_SITE S JOIN BCS_FINENT F ON F.FIN_ENTITY = S.FIN_ENTITY WHERE S.SITE_CODE = :p_s",
        [':p_s' => $site]
    )[0]['DESCR'] ?? ''));
    $orderAddr = [];
    foreach (multiRec("SELECT EMP_CODE, ADDRESS FROM BCS_ITEM_ORDER_ADDR WHERE ORDER_ID = TO_NUMBER(:p_o)", [':p_o' => $issue['ORDER_ID']]) ?: [] as $r) {
        $orderAddr[trim((string)$r['EMP_CODE'])] = trim((string)$r['ADDRESS']);
    }
    $empInfo = function (string $emp) use ($orderAddr) {
        $r = multiRec(
            "SELECT E.FNAME || ' ' || E.MNAME || ' ' || E.LNAME AS NM, E.ADDRESS, E.CITY, E.PINCODE, NVL(E.CELL, E.PHONE) AS MOB,
                    S.GSTAT_DESC AS STATE
               FROM HRMSLIVE.HR_EMPLOYEE_INFO E LEFT JOIN BCS_GST_STATES S ON S.GSTAT_CODE = E.STATE
              WHERE E.EMP_CODE = :p_e",
            [':p_e' => $emp]
        )[0] ?? [];
        $r = array_map(fn($v) => trim(preg_replace('/\s+/', ' ', (string)$v)), $r);
        if (!empty($orderAddr[$emp])) {
            $r['ADDRESS'] = $orderAddr[$emp];
        }
        return $r + ['NM' => $emp, 'ADDRESS' => '', 'CITY' => '', 'PINCODE' => '', 'MOB' => '', 'STATE' => ''];
    };
    $divName = fn($d) => EPP_ALO_DIVISIONS[trim((string)$d)] ?? trim((string)$d);

    $table = function (array $rows) use ($h) {
        $out = '<table class="grid"><thead><tr><th style="width:6%">No</th><th style="width:20%">Employee Name</th>'
            . '<th style="width:28%">Item Description</th><th style="width:12%">Lot No</th>'
            . '<th style="width:9%" class="r">Quantity</th><th>Remarks</th></tr></thead><tbody>';
        $div = null;
        $qty = 0.0;
        foreach ($rows as $i => $r) {
            if ($div !== trim((string)$r['DIVSN'])) {
                $div = trim((string)$r['DIVSN']);
                $out .= '<tr><td colspan="6"><b>' . $h($div !== '' ? $div : '-') . '</b></td></tr>';
            }
            $qty += (float)$r['QUANTITY'];
            $out .= '<tr><td class="c">' . ($i + 1) . '</td><td>' . $h(ucwords(strtolower(trim(preg_replace('/\s+/', ' ', (string)$r['NM']))))) . '</td>'
                . '<td>' . $h($r['DESCR']) . '</td><td>' . $h($r['LOT_NO']) . '</td>'
                . '<td class="r">' . number_format((float)$r['QUANTITY'], 2, '.', '') . '</td><td>' . $h($r['REMARKS']) . '</td></tr>';
        }
        return $out . '<tr><td colspan="4" class="r"><b>Total</b></td><td class="r"><b>' . number_format($qty, 2, '.', '')
            . '</b></td><td></td></tr></tbody></table>';
    };
    $closing = function (float $value, string $div) use ($h, $fin) {
        $sign = EPP_ALO_SIGNATORY[$div] ?? '';
        return '<p>The above are FREE DISTRIBUTION material. Its commercial value is Rs. ' . number_format($value, 2, '.', '') . '/-.<br>'
            . 'The above consignment is sent through courier.<br>Kindly acknowledge the receipt.</p>'
            . '<p>Thanking You,<br>Yours Faithfully,<br>For ' . $h($fin) . '</p><div style="height:16mm"></div>'
            . '<p>' . ($sign !== '' ? '( ' . $h($sign) . ' )<br>' : '') . 'AUTHORISED SIGNATORY</p>';
    };

    $pages = [];
    if ($kind === 'address') {
        $byEmp = [];
        foreach ($lines as $r) {
            $byEmp[trim((string)$r['EMP_CODE'])] ??= $r;
        }
        foreach ($byEmp as $emp => $r) {
            $e = $empInfo($emp);
            $place = implode(', ', array_filter([mb_strtoupper($e['STATE']), mb_strtoupper($e['CITY'])]))
                . ($e['PINCODE'] !== '' ? ' - ' . $e['PINCODE'] : '');
            $pages[] = '<div class="small"><b>' . $h($divName($r['DIVSN'])) . '</b><br>Ref : ' . $h($r['REF_NO']) . '<br>Date : ' . $h($issue['DT']) . '</div>'
                . '<div class="label">To,<br>' . $h(mb_strtoupper($e['NM'])) . '<br>' . $nl(wordwrap(mb_strtoupper($e['ADDRESS']), 40, "\n"))
                . ($place !== '' ? ',<br>' . $h($place) : '') . ($e['MOB'] !== '' ? ',<br>CELL : ' . $h($e['MOB']) : '') . '</div>'
                . '<div class="from">FROM<br>SHREE DHOOTAPAPESHWAR LTD,<br>135, NANUBHAI DESAI ROAD,<br>KHETWADI, MUMBAI-400 004.<br>'
                . 'TEL: 022 62346300, 62346301,<br>WEB: www.sdlindia.com</div>';
        }
    } elseif ($cust !== '') {
        $addrId = trim((string)$o['CUST_DLVADDR_ID']);
        $c = multiRec(
            $addrId !== ''
                ? "SELECT C.CUST_NAME, A.ADDR1, A.ADDR2, A.ADDR3, A.CITY, A.PIN, A.TELE1, A.TELE2, A.TELE3
                     FROM BCS_CUSTOMER_ADDR A JOIN BCS_CUSTOMER C ON C.CUST_CODE = A.CUST_CODE WHERE A.ID = TO_NUMBER(:p_k)"
                : "SELECT C.CUST_NAME, A.ADDR1, A.ADDR2, A.ADDR3, A.CITY, A.PIN, A.TELE1, A.TELE2, A.TELE3
                     FROM BCS_CUSTOMER C LEFT JOIN BCS_CUSTOMER_ADDR A ON A.CUST_CODE = C.CUST_CODE AND A.BILL_ADDR_FLAG = 'Y'
                    WHERE C.CUST_CODE = :p_k",
            [':p_k' => $addrId !== '' ? $addrId : $cust]
        )[0] ?? [];
        $c = array_map(fn($v) => trim((string)$v), $c);
        $tel = implode(', ', array_filter([$c['TELE1'] ?? '', $c['TELE2'] ?? '', $c['TELE3'] ?? '']));
        $addr = '';
        foreach (['ADDR1', 'ADDR2', 'ADDR3'] as $k) {
            $addr .= ($c[$k] ?? '') !== '' ? $h($c[$k]) . '<br>' : '';
        }
        $value = array_sum(array_map(fn($r) => (float)$r['AMOUNT'], $lines));
        $last = trim((string)end($lines)['DIVSN']);
        $pages[] = '<div class="small">Ref : ' . $h($issue['REF_NO']) . '<br>Date : ' . $h($issue['DT']) . '</div>'
            . '<p>To,<br>' . $h($c['CUST_NAME'] ?? $cust) . '<br>' . $addr . $h($c['CITY'] ?? '')
            . (($c['PIN'] ?? '') !== '' ? ', ' . $h($c['PIN']) : '') . '.' . ($tel !== '' ? ' Tel : ' . $h($tel) : '') . '</p>'
            . '<p>Dear,<br><br>Enclosed please find consignment containing the following material</p>'
            . $table($lines) . $closing($value, $last);
    } else {
        $byEmp = [];
        foreach ($lines as $r) {
            $byEmp[trim((string)$r['EMP_CODE'])][] = $r;
        }
        foreach ($byEmp as $emp => $rows) {
            $e = $empInfo($emp);
            $div = trim((string)$rows[0]['DIVSN']);
            $addr = $e['ADDRESS'] . ($e['STATE'] !== '' ? ', ' . $e['STATE'] : '') . ($e['CITY'] !== '' ? ', ' . $e['CITY'] : '')
                . ($e['PINCODE'] !== '' ? ' - ' . $e['PINCODE'] : '') . ($e['MOB'] !== '' ? '. Cell-' . $e['MOB'] : '');
            $value = array_sum(array_map(fn($r) => (float)$r['AMOUNT'], $rows));
            $pages[] = '<table class="head"><tr><td style="width:30%">Ref : ' . $h($rows[0]['REF_NO']) . '<br>Date : ' . $h($issue['DT']) . '</td>'
                . '<td style="width:40%;text-align:center;font-size:14pt"><b>' . $h(mb_strtoupper($divName($div))) . '</b></td><td></td></tr></table>'
                . '<p>To,<br>' . $h($e['NM']) . '<br>' . $nl(wordwrap(ucwords(strtolower($addr)), 60, "\n")) . '</p>'
                . '<p>Dear,<br>Enclosed please find consignment containing the following material</p>'
                . $table($rows) . $closing($value, $div);
        }
    }

    $css = 'body { font-family: serif; font-size: 10pt; } .small { font-size: 10pt; margin-bottom: 8mm; }
        table.grid { width: 100%; border-collapse: collapse; font-size: 8pt; margin: 3mm 0 5mm; }
        table.grid th, table.grid td { border: 0.2mm solid #000; padding: 1.2mm; vertical-align: top; text-align: left; }
        .r { text-align: right !important; } .c { text-align: center; } table.head { width: 100%; font-size: 10pt; margin-bottom: 6mm; }
        .label { font-size: 20pt; font-weight: bold; margin-bottom: 6mm; } .from { font-size: 12pt; }';

    $tempDir = sys_get_temp_dir() . '/mpdf';
    if (!is_dir($tempDir)) {
        @mkdir($tempDir, 0775, true);
    }
    $mpdf = new Mpdf($kind === 'address'
        ? ['format' => 'A5-L', 'margin_left' => 9, 'margin_right' => 9, 'margin_top' => 6, 'margin_bottom' => 6, 'tempDir' => $tempDir]
        : ['format' => 'A4', 'margin_left' => 12, 'margin_right' => 12, 'margin_top' => 35, 'margin_bottom' => 12, 'tempDir' => $tempDir]);
    $mpdf->SetTitle("Allocation Issue {$issueId}");
    $mpdf->WriteHTML($css, \Mpdf\HTMLParserMode::HEADER_CSS);
    foreach ($pages as $i => $page) {
        if ($i > 0) {
            $mpdf->AddPage();
        }
        $mpdf->WriteHTML($page, \Mpdf\HTMLParserMode::HTML_BODY);
    }
    $pdf = $mpdf->Output('', \Mpdf\Output\Destination::STRING_RETURN);

    header_remove('Content-Type');
    header('Content-Type: application/pdf');
    header('Content-Length: ' . strlen($pdf));
    header('Content-Disposition: inline; filename="Allocation_Issue_' . $issueId . ($kind === 'address' ? '_Address' : '') . '.pdf"');
    header('X-Content-Type-Options: nosniff');
    echo $pdf;
    exit;
} catch (Throwable $e) {
    error_log("printAllocOrder: " . $e->getMessage());
    apiResponse(false, "Unable to print. Please try again.", null, 500);
}
