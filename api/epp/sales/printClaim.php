<?php
/*
 * Claims prints (old reports/pdfReport/stk_claim.php, stk_claim_summary.php, stk_destruction.php), as PDF.
 * Request:  GET ?kind=claim|summary|destruction&id=<BCS_STK_CLAIM.ID>     from the menu
 *           GET ?kind=...&task=<BCS_USER_TASKS.ID>                        from a claim task
 *           GET ?kind=claim|summary&id=...&expired=1                           from Claims - Expired
 * Response: application/pdf (inline); a JSON error otherwise.
 *
 *   claim        the company / customer head, then: Not Salable items (with a site; the expired-within-6-months ones
 *                under "Expiry +6M") with the total, scheme discount, their tax lines and the claim's net amount in words;
 *                the Expired items the same (total rounded); removed / deleted items by status; Prepared / Authorized By.
 *   summary      goods condition, party, location, the dates of the steps (HO approval, receipt, store check, sent to HO),
 *                transporter / LR / cases, the MRP value of the Not Salable items and the overall status.
 *   destruction  the Expired items with their value (rate x quantity).
 * Amounts as the old prints: an item's amount is rate x quantity.
 */

require_once __DIR__ . "/claimCommon.php";
require_once __DIR__ . "/../voucher/voucherCommon.php"; // eppVchAmountWords
require_once __DIR__ . "/../../../vendor/autoload.php";

$h = fn($v) => htmlspecialchars(trim((string)$v), ENT_QUOTES, 'UTF-8');
$tc = fn($v) => $h(ucwords(strtolower(trim((string)$v))));
$n2 = fn($v) => number_format((float)$v, 2, '.', '');

try {
    $kind = (string)($_GET['kind'] ?? 'claim');
    if (!in_array($kind, ['claim', 'summary', 'destruction'], true)) {
        apiResponse(false, "Unknown print.", null, 400);
    }
    $taskId = trim((string)($_GET['task'] ?? ''));
    $id = trim((string)($_GET['id'] ?? ''));
    if ($taskId !== '') {
        $task = eppTaskLoad($taskId, $empCode);
        if (!$task || !in_array($task['group'], eppClmGroups(), true)) {
            apiResponse(false, "This claim task wasn't found.", null, 404);
        }
        if (!eppTaskHasProfile($task['taskTypeId'], $empCode)) {
            eppItemAccess($empCode, EPP_CLM_PROC, EPP_CLM_SCREEN);
        }
        $id = $task['tranCode'];
    } else {
        eppClmMenuAccess($empCode, !empty($_GET['expired']));
    }
    $c = eppClmRow($id);
    if (!$c) {
        apiResponse(false, "Claim {$id} wasn't found.", null, 404);
    }
    $cid = eppSoT($c['CLAIM_ID']);
    $claimNo = eppSoT($c['CLAIM_NO']);
    $claimIso = (string)$c['DT'];
    $dt = fn($iso) => $iso ? date('d-M-Y', strtotime((string)$iso)) : '';

    // The company: of the first item with a site, else the login's.
    $site = eppSoT(multiRec(
        "SELECT MIN(SITE_CODE) AS S FROM BCS_STK_CLAIM_DET WHERE CLAIM_ID = :p_cid AND SITE_CODE IS NOT NULL",
        [':p_cid' => $cid]
    )[0]['S'] ?? '') ?: eppTaskSite();
    [$fe] = eppSoFin($site);
    $co = multiRec("SELECT DESCR, ADDR1, ADDR2, CITY, PIN, TELE1, TELE2, CIN_NO FROM BCS_FINENT WHERE FIN_ENTITY = :p_fe", [':p_fe' => $fe])[0] ?? [];
    $logoFile = __DIR__ . '/../payroll/payslipLogo/' . preg_replace('/[^A-Z0-9]/', '', $fe) . '.jpg';
    $logo = is_file($logoFile) ? '<img src="' . $h($logoFile) . '" style="height:16mm" />' : '';
    $phones = implode(' / ', array_filter([eppSoT($co['TELE1'] ?? ''), eppSoT($co['TELE2'] ?? '')]));
    $coHtml = '<div class="co">' . $h($co['DESCR'] ?? '') . '</div>'
        . 'Regd. ' . ($fe !== 'OPL' ? '&amp; Admn. ' : '') . 'office : ' . $tc($co['ADDR1'] ?? '') . '<br>' . $tc($co['ADDR2'] ?? '') . '<br>'
        . $tc($co['CITY'] ?? '') . ' - ' . $h($co['PIN'] ?? '') . '.' . ($phones !== '' ? '<br>Phone : ' . $h($phones) : '')
        . (eppSoT($co['CIN_NO'] ?? '') !== '' ? '<br>CIN : ' . $h($co['CIN_NO']) : '');

    $cust = eppSoT($c['CUST_CODE']);
    $cu = multiRec(
        "SELECT C.CUST_NAME, C.PAN_NO, A.ADDR1, A.ADDR2, A.ADDR3, A.CITY, A.PIN, A.TELE1, A.TELE2, A.TELE3
           FROM BCS_CUSTOMER C
           LEFT JOIN (SELECT * FROM BCS_CUSTOMER_ADDR WHERE CUST_CODE = :p_c AND ROWNUM = 1) A ON A.CUST_CODE = C.CUST_CODE
          WHERE C.CUST_CODE = :p_c",
        [':p_c' => $cust]
    )[0] ?? [];
    $t = fn($k) => eppSoT($cu[$k] ?? '');

    $css = 'body { font-family: sans-serif; font-size: 8pt; } .co { font-size: 12pt; font-weight: bold; }
        table.head { width: 100%; border-collapse: collapse; border-bottom: 0.2mm solid #000; } table.head td { vertical-align: top; padding: 1mm; }
        .title { text-align: center; font-size: 11pt; font-weight: bold; padding: 2mm 0; border-bottom: 0.2mm solid #000; }
        table.grid { width: 100%; border-collapse: collapse; font-size: 8pt; margin-top: 3mm; }
        table.grid th, table.grid td { border: 0.2mm solid #000; padding: 1.2mm; vertical-align: top; } table.grid th { background: #d5d3d3; }
        .r { text-align: right; } .c { text-align: center; } .sm { font-size: 7pt; } td.grp { font-weight: bold; }
        table.sum { width: 60%; margin-left: 40%; border-collapse: collapse; } table.sum td { padding: 0.8mm 1.2mm; }
        .words { border-bottom: 0.2mm solid #000; padding: 1.5mm 0; } table.kv { width: 100%; font-size: 10pt; margin-top: 4mm; }
        table.kv td { padding: 1.6mm 1mm; } table.sign { width: 100%; border-collapse: collapse; font-size: 9pt; }';
    $title = ['claim' => 'Claim Details No', 'summary' => 'Claim Summary No', 'destruction' => 'Destruction - Claim No'][$kind];
    $titleHtml = '<div class="title">' . $h($title) . ' : ' . $h($claimNo) . ' &nbsp;&nbsp; Dated : ' . $h($dt($claimIso)) . '</div>';

    if ($kind === 'summary') {
        $head = '<table class="head"><tr><td style="width:30%;text-align:right">' . $logo . '</td><td style="width:45%;text-align:center">'
            . $coHtml . '</td><td style="width:25%"></td></tr></table>' . $titleHtml;
    } else {
        $g = multiRec(
            "SELECT * FROM (SELECT G.GSTAT_CODE, G.GSTAT_DESC FROM BCS_SITE_CUSTOMER C JOIN BCS_GST_STATES G ON G.GSTAT_CODE = C.GST_STATE_CODE
                             WHERE C.SITE_CODE = :p_site AND C.CUST_CODE = :p_c)
              WHERE ROWNUM = 1",
            [':p_site' => $site, ':p_c' => $cust]
        )[0] ?? [];
        $tel = implode(', ', array_filter([$t('TELE1'), $t('TELE2'), $t('TELE3')]));
        $custHtml = '<b>' . $h($t('CUST_NAME')) . '</b><br>' . $h(trim($t('ADDR1') . ' ' . $t('ADDR2') . ' ' . $t('ADDR3'))) . '<br>'
            . $h(trim(implode(', ', array_filter([$t('CITY'), $t('PIN')])) . ($tel !== '' ? ". Tel : {$tel}" : ''))) . '<br>'
            . 'STATE : ' . $h($g['GSTAT_DESC'] ?? '') . ' &nbsp; STATE CODE : ' . $h($g['GSTAT_CODE'] ?? '') . '<br>'
            . 'PAN No. : ' . $h($t('PAN_NO'));
        $head = '<table class="head"><tr><td style="width:15%;text-align:center">' . $logo . '</td><td style="width:45%">' . $coHtml
            . '</td><td style="width:40%">' . $custHtml . '</td></tr></table>' . $titleHtml;
        if ($kind === 'claim') {
            $head .= '<div style="padding:1.5mm 0;border-bottom:0.2mm solid #000">Remarks : ' . $h($c['REMARK']) . '</div>';
        }
    }

    // Items of some statuses: [{descr, lot, mfg, exp, mrp, rate, qty, disc, amt, status, fine}], fine: not expired by the claim month.
    $items = function (array $statuses, bool $withSite = false) use ($cid, $claimIso) {
        $names = [];
        $b = [':p_cid' => $cid];
        foreach ($statuses as $i => $s) {
            $names[] = ":p_s{$i}";
            $b[":p_s{$i}"] = $s;
        }
        $rows = multiRec(
            "SELECT I.DESCR, D.LOT_NO, TO_CHAR(D.MFG_DATE, 'YYYY-MM') AS MFG, TO_CHAR(D.EXP_DATE, 'YYYY-MM') AS EXP,
                    " . eppClmNum('NVL(D.RATE, 0)') . " AS MRP, " . eppClmNum('NVL(D.RATE_STDUOM, 0)') . " AS RT,
                    " . eppClmNum('NVL(D.QUANTITY, 0)') . " AS QTY, " . eppClmNum('NVL(D.SCHEME_DISC, 0)') . " AS SD, NVL(TRIM(D.STATUS), 'N') AS ST
               FROM BCS_STK_CLAIM_DET D LEFT JOIN BCS_ITEM I ON I.ITEM_CODE = D.ITEM_CODE
              WHERE D.CLAIM_ID = :p_cid AND NVL(TRIM(D.STATUS), 'N') IN (" . implode(', ', $names) . ")" . ($withSite ? " AND D.SITE_CODE IS NOT NULL" : "") . "
              ORDER BY D.STATUS, D.INVOICE_NO, D.ID",
            $b
        ) ?: [];
        $claimMonth = substr($claimIso, 0, 7);
        return array_map(function ($r) use ($claimMonth) {
            $exp = eppSoT($r['EXP']);
            $qty = (float)eppPoNumText($r['QTY']);
            $rate = (float)eppPoNumText($r['RT']);
            $m = fn($ym) => $ym === '' ? '' : date('M-Y', strtotime($ym . '-01'));
            return [
                'descr' => eppSoT($r['DESCR']), 'lot' => eppSoT($r['LOT_NO']), 'mfg' => $m(eppSoT($r['MFG'])), 'exp' => $m($exp),
                'mrp' => (float)eppPoNumText($r['MRP']), 'rate' => $rate, 'qty' => $qty, 'disc' => (float)eppPoNumText($r['SD']),
                'amt' => round($qty * $rate, 2), 'status' => eppSoT($r['ST']),
                'fine' => $exp !== '' && eppClmMonthsBetween($claimMonth, $exp) > 0,
            ];
        }, $rows);
    };

    // The tax lines of the items of a status (BCS_STK_CLAIM_TAX), as the old print.
    $taxLines = function (string $status) use ($c, $cid, $claimIso) {
        return multiRec(
            "SELECT * FROM (
                SELECT DECODE(R.TAX_TYPE, 'P', B.DESCR || ' @ ' || A.TAX_PERC || '% on ' || TRIM(TO_CHAR(SUM(A.TAXABLE_AMT), '99999990.00')),
                              'F', B.DESCR, 'Q', B.DESCR || ' @ Rs ' || ABS(A.TAX_PERC) || ' P/UNIT') AS DESCR,
                       A.TAX_SEQ, " . eppClmNum('SUM(A.TAX_AMT)') . " AS AMT, SUM(A.TAX_AMT) AS AMT_N
                  FROM BCS_STK_CLAIM_TAX A
                  JOIN BCS_TAX_CODES B ON B.TAX_CODE = A.TAX_CODE
                  JOIN BCS_TAX_SET S ON S.TAX_CODE = A.TAX_CODE
                  JOIN BCS_TAX_SET_RATE R ON R.TAX_SET = S.TAX_SET
                 WHERE A.TRAN_ID = :p_id AND A.TAX_FORM = 'Y'
                   AND TO_DATE(:p_dt, 'YYYY-MM-DD') BETWEEN R.EFF_FROM AND NVL(R.EFF_TO, DATE '3000-03-31')
                   AND A.TAX_ON IN (SELECT TO_CHAR(ID) FROM BCS_STK_CLAIM_DET WHERE CLAIM_ID = :p_cid AND STATUS = :p_st AND SITE_CODE IS NOT NULL)
                 GROUP BY B.DESCR, A.TAX_CODE, A.TAX_SEQ, A.TAX_PERC, R.TAX_TYPE
             ) WHERE AMT_N <> 0 ORDER BY TO_NUMBER(TAX_SEQ)",
            [':p_id' => (string)$c['ID'], ':p_dt' => $claimIso, ':p_cid' => $cid, ':p_st' => $status]
        ) ?: [];
    };

    $gridHead = '<tr><th style="width:5%">Sr No</th><th style="width:28%">Description &amp; Specification of Goods</th><th style="width:11%">Batch No</th>'
        . '<th style="width:9%">Mfg. Date</th><th style="width:9%">Exp. Date</th><th style="width:8%">MRP</th><th style="width:8%">TP W/O GST</th>'
        . '<th style="width:7%">Quantity</th><th style="width:7%">Scheme (Rs.)</th><th style="width:8%">Amount (Rs.)</th></tr>';
    $plainHead = '<tr><th style="width:5%">Sr No</th><th style="width:31%">Description &amp; Specification of Goods</th><th style="width:12%">Batch No</th>'
        . '<th style="width:10%">Mfg. Date</th><th style="width:10%">Exp. Date</th><th style="width:8%">Quantity</th><th style="width:8%">MRP</th>'
        . '<th style="width:8%">TP W/O GST</th><th style="width:8%">Amount (Rs.)</th></tr>';
    $row10 = fn($i, $r) => '<tr><td class="c">' . $i . '</td><td class="sm">' . $h($r['descr']) . '</td><td>' . $h($r['lot']) . '</td>'
        . '<td class="c">' . $h($r['mfg']) . '</td><td class="c">' . $h($r['exp']) . '</td><td class="r">' . $n2($r['mrp']) . '</td>'
        . '<td class="r">' . $n2($r['rate']) . '</td><td class="r">' . number_format($r['qty'], 0, '.', '') . '</td>'
        . '<td class="r">' . $n2($r['disc']) . '</td><td class="r">' . $n2($r['amt']) . '</td></tr>';
    $row9 = fn($i, $r) => '<tr><td class="c">' . $i . '</td><td class="sm">' . $h($r['descr']) . '</td><td>' . $h($r['lot']) . '</td>'
        . '<td class="c">' . $h($r['mfg']) . '</td><td class="c">' . $h($r['exp']) . '</td><td class="r">' . number_format($r['qty'], 0, '.', '') . '</td>'
        . '<td class="r">' . $n2($r['mrp']) . '</td><td class="r">' . $n2($r['rate']) . '</td><td class="r">' . $n2($r['amt']) . '</td></tr>';

    // A priced section (Not Salable / Expired): items, then total, scheme discount, tax lines, net and its words.
    $priced = function (array $rows, string $status, ?float $net, bool $nearHeads) use ($gridHead, $row10, $taxLines, $n2, $h) {
        $body = '';
        $near = false;
        $sum = 0.0;
        $disc = 0.0;
        foreach (array_values($rows) as $i => $r) {
            if ($nearHeads && !$r['fine'] && !$near) {
                $body .= '<tr><td colspan="10" class="grp">Expiry +6M</td></tr>';
                $near = true;
            }
            $body .= $row10($i + 1, $r);
            $sum += $r['amt'];
            $disc += $r['disc'];
        }
        $lines = '<tr><td class="r" style="width:75%">Total Amount :</td><td class="r">' . $n2($sum) . '</td></tr>';
        $total = $sum;
        if (round($disc, 2) != 0) {
            $lines .= '<tr><td class="r">Scheme Discount :</td><td class="r">' . $n2(-$disc) . '</td></tr>';
            $total -= $disc;
        }
        foreach ($taxLines($status) as $tx) {
            $lines .= '<tr><td class="r">' . $h($tx['DESCR']) . '</td><td class="r">' . $n2(eppPoNumText($tx['AMT'])) . '</td></tr>';
            $total += (float)eppPoNumText($tx['AMT']);
        }
        $final = $net ?? round($total);
        $lines .= '<tr><td class="r"><b>Total Amount :</b></td><td class="r"><b>' . $n2($final) . '</b></td></tr>';
        return '<table class="grid"><thead>' . $gridHead . '</thead><tbody>' . $body . '</tbody></table>'
            . '<table class="sum">' . $lines . '</table><div class="words">' . $h(eppVchAmountWords($n2($final))) . '</div>';
    };

    if ($kind === 'claim') {
        $html = $head;
        $ns = $items(['N'], true);
        usort($ns, fn($a, $b) => (int)$b['fine'] <=> (int)$a['fine']); // the fine ones first, then Expiry +6M (stable)
        $html .= $priced($ns, 'N', (float)eppPoNumText($c['NET']), true);
        $xs = $items(['X']);
        if ($xs) {
            $html .= '<div style="margin-top:4mm;font-weight:bold">Expired</div>' . $priced($xs, 'X', null, false);
        }
        $ds = $items(['D', 'S']);
        if ($ds) {
            $labels = ['D' => 'Not Found', 'S' => 'Sale Return Purchase'];
            $body = '';
            $grp = null;
            $amt = 0.0;
            foreach ($ds as $i => $r) {
                if ($grp !== $r['status']) {
                    if ($grp !== null) {
                        $body .= '<tr><td colspan="8" class="r"><b>Total</b></td><td class="r"><b>' . $n2($amt) . '</b></td></tr>';
                    }
                    $body .= '<tr><td colspan="9" class="grp">' . $h($labels[$r['status']] ?? $r['status']) . '</td></tr>';
                    $grp = $r['status'];
                    $amt = 0.0;
                }
                $body .= $row9($i + 1, $r);
                $amt += $r['amt'];
            }
            $body .= '<tr><td colspan="8" class="r"><b>Total</b></td><td class="r"><b>' . $n2($amt) . '</b></td></tr>';
            $html .= '<table class="grid" style="margin-top:6mm"><thead>' . $plainHead . '</thead><tbody>' . $body . '</tbody></table>';
        }
        $html .= '<table class="sign" style="margin-top:18mm"><tr><td class="c" style="width:50%"><b>Prepared By</b></td>'
            . '<td class="c" style="width:50%"><b>Authorized By</b></td></tr></table>';
    } elseif ($kind === 'destruction') {
        $body = '';
        $amt = 0.0;
        foreach ($items(['X']) as $i => $r) {
            $body .= $row9($i + 1, $r);
            $amt += $r['amt'];
        }
        if ($body === '') {
            $body = '<tr><td colspan="9" class="c">No expired items.</td></tr>';
        }
        $body .= '<tr><td colspan="8" class="r"><b>Total</b></td><td class="r"><b>' . $n2($amt) . '</b></td></tr>';
        $html = $head . '<table class="grid"><thead>' . $plainHead . '</thead><tbody>' . $body . '</tbody></table>';
    } else {
        // The steps' dates from the task log (as the old summary).
        $logDate = function (string $group, string $status, string $agg) use ($c) {
            $m = eppTaskMaster($group);
            if (!$m) {
                return '';
            }
            return eppSoT(multiRec(
                "SELECT TO_CHAR({$agg}(CHG_ON), 'DD-Mon-YYYY') AS DT FROM BCS_USER_TASKS_LOG
                  WHERE TASK_ID = :p_tid AND STATUS = :p_st AND TRAN_CODE = :p_id",
                [':p_tid' => $m['ID'], ':p_st' => $status, ':p_id' => (string)$c['ID']]
            )[0]['DT'] ?? '');
        };
        $sentHo = $logDate(EPP_CLM_TASKS['Y'], 'O', 'MAX');
        $mrp = (float)eppPoNumText(multiRec(
            "SELECT " . eppClmNum('NVL(SUM(QUANTITY * RATE), 0)') . " AS T FROM BCS_STK_CLAIM_DET WHERE CLAIM_ID = :p_cid AND STATUS = 'N'",
            [':p_cid' => $cid]
        )[0]['T'] ?? '0');
        $hoName = eppSoT(multiRec("SELECT GET_EMP_NAME(:p_e) AS N FROM DUAL", [':p_e' => eppSoT($c['EMP_CODE_HO'])])[0]['N'] ?? '');
        $overall = ['N' => 'In-Process', 'T' => 'In-Process', 'P' => 'In-Process', 'Y' => 'In-Process', 'C' => 'Done', 'X' => 'HO Rejected', 'R' => 'Rejected'];
        $type = eppSoT($c['CLAIM_TYPE']);
        $kv = [
            'Goods Condition' => EPP_CLM_TYPES[$type] ?? $type,
            'Party Name' => $t('CUST_NAME'),
            'Location' => ucwords(strtolower($t('CITY'))),
            'Document Received on' => $logDate(EPP_CLM_TASKS['N'], 'C', 'MIN'),
            'Goods Received on' => $dt($c['RCP']),
            'Transporter' => eppSoT($c['TRAN_NAME']),
            'LR No' => eppSoT($c['LR_NO']),
            'LR Date' => $dt($c['LR_DT']),
            'Cases' => eppSoT($c['NO_ART']),
            'Physical Checking Date' => $logDate(EPP_CLM_TASKS['T'], 'C', 'MAX'),
            'Sent to HO Date' => $sentHo,
            'Sent to HO Person Name' => $sentHo !== '' ? ucwords(strtolower($hoName)) : '',
            'Total MRP / Net Value' => $n2($mrp),
            'Status-overall' => $overall[eppSoT($c['ST'])] ?? eppSoT($c['ST']),
        ];
        $rowsHtml = '';
        foreach ($kv as $k => $v) {
            $rowsHtml .= '<tr><td style="width:30%">' . $h($k) . '</td><td style="width:5%">:</td><td style="width:65%">' . $h($v) . '</td></tr>';
        }
        $html = $head . '<table class="kv">' . $rowsHtml . '</table>'
            . '<table class="sign" style="margin-top:30mm"><tr>'
            . '<td class="c" style="width:33%;border-top:0.2mm solid #000;border-right:0.2mm solid #000;padding-top:22mm">Prepared By</td>'
            . '<td class="c" style="width:34%;border-top:0.2mm solid #000;border-right:0.2mm solid #000;padding-top:22mm">Check By</td>'
            . '<td class="c" style="width:33%;border-top:0.2mm solid #000;padding-top:22mm">Authorised By</td></tr></table>';
    }

    $tempDir = sys_get_temp_dir() . '/mpdf';
    if (!is_dir($tempDir)) {
        @mkdir($tempDir, 0775, true);
    }
    $mpdf = new \Mpdf\Mpdf(['format' => 'A4', 'margin_left' => 10, 'margin_right' => 10, 'margin_top' => 10, 'margin_bottom' => 14, 'tempDir' => $tempDir]);
    $file = $claimNo . ($kind === 'claim' ? '' : "_{$kind}");
    $mpdf->SetTitle(str_replace('/', '-', $file));
    $mpdf->SetFooter('|Printed on ' . date('d-m-Y h:i:s A') . '|Page {PAGENO} of {nbpg}');
    $mpdf->WriteHTML($css, \Mpdf\HTMLParserMode::HEADER_CSS);
    $mpdf->WriteHTML($html, \Mpdf\HTMLParserMode::HTML_BODY);
    $pdf = $mpdf->Output('', \Mpdf\Output\Destination::STRING_RETURN);
    oci_rollback($sql___func___con);

    header_remove('Content-Type');
    header('Content-Type: application/pdf');
    header('Content-Length: ' . strlen($pdf));
    header('Content-Disposition: inline; filename="' . preg_replace('/[^A-Za-z0-9._-]/', '_', $file) . '.pdf"');
    header('X-Content-Type-Options: nosniff');
    echo $pdf;
    exit;
} catch (Throwable $e) {
    error_log("printClaim: " . $e->getMessage());
    apiResponse(false, "Unable to print. Please try again.", null, 500);
}
