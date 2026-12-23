<?php
/*
 * EPP > Accounts > Voucher: helpers shared by the voucher screens (Journal Voucher first).
 *
 * The screens make the voucher and send it for authorization (the same task as the old EPP's
 * generateTask). Authorizing - and with it the posting (bcs_gentran.manual_gentran) - stays in
 * the old EPP for now: decideEppTask.php refuses these task groups (EPP_TASK_OLD_EPP_ONLY,
 * common/eppTaskFlow.php).
 *
 * Lines keep a party (sundry type + code), account, cost centre (one of the account's own,
 * BCS_ACCT_CCTR), optional analysis (BCS_ACCT_ANALYSIS) and a Dr / Cr amount. Employees are
 * shown by name only.
 */

require_once __DIR__ . "/../accounts/opBalCommon.php";
require_once __DIR__ . "/../common/eppUpload.php";

/**
 * The EPP year and site chosen: eppObContext() plus yearEnd and today (the default voucher
 * date: today, or the year's last day when today is past it, or its first day before it).
 */
function eppVchContext(): array
{
    $ctx = eppObContext();
    $end = (string)(multiRec(
        "SELECT TO_CHAR(TO_DATE, 'YYYY-MM-DD') AS T FROM BCS_ACCT_PERIOD WHERE CODE = :p_year",
        [':p_year' => $ctx['year']]
    )[0]['T'] ?? '');
    $now = date('Y-m-d');
    $ctx['yearEnd'] = $end;
    $ctx['today'] = $now < $ctx['yearStart'] ? $ctx['yearStart'] : ($end !== '' && $now > $end ? $end : $now);
    return $ctx;
}

/** What the page shows of the context. */
function eppVchContextOut(array $ctx): array
{
    return [
        'year' => $ctx['year'], 'site' => $ctx['site'], 'yearStart' => $ctx['yearStart'], 'yearEnd' => $ctx['yearEnd'],
        'today' => $ctx['today'], 'curr' => $ctx['curr'],
    ];
}

/** A required date within the EPP year: "YYYY-MM-DD", '' with a field error otherwise. */
function eppVchYearDate(array &$errors, string $field, $value, string $label, array $ctx): string
{
    $date = eppObDate($errors, $field, $value, $label);
    if ($date !== '' && !isset($errors[$field]) && ($date < $ctx['yearStart'] || ($ctx['yearEnd'] !== '' && $date > $ctx['yearEnd']))) {
        $errors[$field] = ucfirst($label) . " must be within the year {$ctx['year']} ({$ctx['yearStart']} to {$ctx['yearEnd']}).";
    }
    return $date;
}

/** A Yes / No field: 'Y' or 'N', with a field error when neither. */
function eppVchYesNo(array &$errors, string $field, $value, string $label): string
{
    $v = strtoupper(trim((string)$value));
    if (!in_array($v, ['Y', 'N'], true)) {
        $errors[$field] = "Please select {$label}.";
    }
    return $v;
}

/** An amount above zero, at most 2 decimals and $digits digits before the point. */
function eppVchAmount(array &$errors, string $field, $value, string $label, int $digits = 15): string
{
    $amt = eppObAmt($errors, $field, $value, $label, $digits);
    if (!isset($errors[$field]) && $amt === '0.00') {
        $errors[$field] = trim((string)$value) === '' ? "Please enter the {$label}." : ucfirst($label) . " must be more than zero.";
    }
    return $amt;
}

/** The analysis codes of an account (active), with $keep: [{value, label}]. */
function eppVchAnalyses(string $acct, array $keep = []): array
{
    $keep = array_values(array_filter(array_map('trim', $keep), 'strlen'));
    $b = [':p_acct' => $acct];
    foreach ($keep as $i => $k) {
        $b[":p_k{$i}"] = $k;
    }
    $listed = "A.STATUS = 'A' AND EXISTS (SELECT 1 FROM BCS_ACCT_ANALYSIS M WHERE TRIM(M.ACCT_CODE) = :p_acct AND TRIM(M.ANAL_CODE) = TRIM(A.ANAL_CODE))";
    $rows = multiRec(
        "SELECT TRIM(A.ANAL_CODE) AS V, A.DESCR AS D, A.STATUS, CASE WHEN {$listed} THEN 1 ELSE 0 END AS LISTED FROM BCS_ANALYSIS A
          WHERE ({$listed})"
            . ($keep ? " OR TRIM(A.ANAL_CODE) IN (" . implode(', ', array_filter(array_keys($b), fn($k) => $k !== ':p_acct')) . ")" : '') . "
          ORDER BY 2, 1",
        $b
    ) ?: [];
    return array_map(function ($r) {
        $active = trim((string)$r['STATUS']) === 'A';
        $d = trim((string)$r['D']);
        return ['value' => $r['V'], 'label' => ($d !== '' ? $d : $r['V']) . ($active ? '' : ' (Inactive)')]
            + ($active ? [] : ['inactive' => true]) + ((string)$r['LISTED'] === '0' ? ['kept' => true] : []); // kept: see eppTsPickable
    }, $rows);
}

/** What the line form offers once an account is picked: {cctrs, analyses}. */
function eppVchAcctOptions(string $acct): array
{
    return ['cctrs' => eppObAcctCctrs($acct), 'analyses' => eppVchAnalyses($acct)];
}

/**
 * A checked voucher line: {type, code, acct, cctr, anal, drcr, amount, remarks}; field errors
 * in $errors. $old: the line as saved (its party, account, cost centre and analysis stay
 * allowed when unchanged, even when no longer active).
 */
function eppVchLine(array &$errors, array $in, array $ctx, ?array $old = null): array
{
    $type = strtoupper(trim((string)($in['type'] ?? '')));
    $code = eppItemText($in['code'] ?? '');
    $sameParty = $old && $old['type'] === $type && $old['code'] === $code;
    if (!eppTsIn($type, eppObSundryTypes()) && !($sameParty && $type !== '')) {
        $errors['type'] = "Please select the sundry type.";
    } elseif ($code === '') {
        $errors['code'] = "Please select the sundry name.";
    } elseif (!$sameParty && !eppTsIn($code, eppObParties($ctx['site'], $type))) {
        $errors['code'] = "Please select a party of this sundry type at {$ctx['site']}.";
    }

    [$acct, $cctr] = eppObAcctCctr($errors, $in, 'mapped', true, $old ? [$old['acct'], $old['cctr']] : ['', '']);
    $anal = eppItemText($in['anal'] ?? '');
    if ($anal !== '' && !isset($errors['acct'])) {
        $keep = $old && $old['acct'] === $acct ? [$old['anal']] : [];
        if (!eppTsPickable($anal, eppVchAnalyses($acct, [$anal]), $keep)) {
            $errors['anal'] = "Please select an analysis of this account.";
        }
    }
    $drcr = strtoupper(trim((string)($in['drcr'] ?? '')));
    if (!in_array($drcr, ['D', 'C'], true)) {
        $errors['drcr'] = "Please select Debit or Credit.";
    }
    $amount = eppVchAmount($errors, 'amount', $in['amount'] ?? '', 'amount');
    $remarks = eppTsText($errors, 'remarks', $in['remarks'] ?? '', 'remarks', 60, false);

    return compact('type', 'code', 'acct', 'cctr', 'anal', 'drcr', 'amount', 'remarks');
}

/**
 * SQL for the name of a line's party (alias $a: SUNDRY_TYPE, SUNDRY_CODE columns), as shown:
 * "CODE - NAME", employees by name only. Joins are given by eppVchPartyJoins().
 */
function eppVchPartySql(string $a): string
{
    return "CASE {$a}.SUNDRY_TYPE
              WHEN 'E' THEN NVL(TRIM(PE.EMP_FNAME || ' ' || PE.EMP_LNAME), 'Employee')
              WHEN 'O' THEN TRIM({$a}.SUNDRY_CODE)
              ELSE TRIM({$a}.SUNDRY_CODE) || NVL2(COALESCE(PB.BANK_NAME, PC.CUST_NAME, PP.SP_NAME, PS.SUPP_NAME, PT.TRAN_NAME, PX.TAUTH_NAME),
                   ' - ' || TRIM(COALESCE(PB.BANK_NAME, PC.CUST_NAME, PP.SP_NAME, PS.SUPP_NAME, PT.TRAN_NAME, PX.TAUTH_NAME)), '')
            END";
}

function eppVchPartyJoins(string $a): string
{
    return "LEFT JOIN BCS_BANK PB ON {$a}.SUNDRY_TYPE IN ('B', 'L') AND TRIM(PB.BANK_CODE) = TRIM({$a}.SUNDRY_CODE)
            LEFT JOIN BCS_CUSTOMER PC ON {$a}.SUNDRY_TYPE = 'C' AND TRIM(PC.CUST_CODE) = TRIM({$a}.SUNDRY_CODE)
            LEFT JOIN BCS_EMPLOYEE PE ON {$a}.SUNDRY_TYPE = 'E' AND TRIM(PE.EMP_CODE) = TRIM({$a}.SUNDRY_CODE)
            LEFT JOIN BCS_SALES_PERS PP ON {$a}.SUNDRY_TYPE = 'P' AND TRIM(PP.SALES_PERS) = TRIM({$a}.SUNDRY_CODE)
            LEFT JOIN BCS_SUPPLIER PS ON {$a}.SUNDRY_TYPE = 'S' AND TRIM(PS.SUPP_CODE) = TRIM({$a}.SUNDRY_CODE)
            LEFT JOIN BCS_TRANSPORTER PT ON {$a}.SUNDRY_TYPE = 'T' AND TRIM(PT.TRAN_CODE) = TRIM({$a}.SUNDRY_CODE)
            LEFT JOIN BCS_TAX_AUTHORITY PX ON {$a}.SUNDRY_TYPE = 'X' AND TRIM(PX.TAUTH_CODE) = TRIM({$a}.SUNDRY_CODE)";
}

/** The voucher's document (field "document"), checked: the file, or null when none was sent. */
function eppVchDocument(): ?array
{
    return eppUploadFiles('document', EPP_UPLOAD_DOCS, 1)[0] ?? null;
}

/** The status shown for a voucher (STATUS, CONFIRMED). */
function eppVchStatusText(string $status, string $confirmed): string
{
    if ($confirmed === 'Y' && $status === 'A') {
        return 'Authorized';
    }
    return [
        'N' => 'New', '' => 'New', 'T' => 'Awaiting Authorization', 'A' => 'Authorized', 'C' => 'Closed', 'R' => 'Reversed',
        'X' => 'Cancelled',
    ][$status] ?? $status;
}

/** A whole number in Indian words: 125000 -> "One Lakh Twenty Five Thousand". */
function eppVchWords(int $n): string
{
    $ones = ['', 'One', 'Two', 'Three', 'Four', 'Five', 'Six', 'Seven', 'Eight', 'Nine', 'Ten', 'Eleven', 'Twelve', 'Thirteen',
        'Fourteen', 'Fifteen', 'Sixteen', 'Seventeen', 'Eighteen', 'Nineteen'];
    $tens = ['', '', 'Twenty', 'Thirty', 'Forty', 'Fifty', 'Sixty', 'Seventy', 'Eighty', 'Ninety'];
    foreach ([10000000 => 'Crore', 100000 => 'Lakh', 1000 => 'Thousand', 100 => 'Hundred'] as $unit => $name) {
        if ($n >= $unit) {
            return trim(eppVchWords(intdiv($n, $unit)) . " {$name} " . eppVchWords($n % $unit));
        }
    }
    return $n < 20 ? $ones[$n] : trim($tens[intdiv($n, 10)] . ' ' . $ones[$n % 10]);
}

/** An amount ("1234.50") in words: "Rupees One Thousand Two Hundred Thirty Four and Fifty Paise Only". */
function eppVchAmountWords(string $amount): string
{
    [$w, $f] = array_pad(explode('.', ltrim(trim($amount), '-'), 2), 2, '');
    $rs = (int)($w ?: '0');
    $ps = (int)str_pad(substr($f, 0, 2), 2, '0');
    return 'Rupees ' . ($rs ? eppVchWords($rs) : 'Zero') . ($ps ? ' and ' . eppVchWords($ps) . ' Paise' : '') . ' Only';
}

/** The site's print head: [company name, address lines HTML, logo HTML]. */
function eppVchPrintHead(string $site): array
{
    $h = fn($v) => htmlspecialchars(trim((string)$v), ENT_QUOTES, 'UTF-8');
    $t = fn($v) => $h(ucwords(strtolower(trim((string)$v))));
    $s = multiRec("SELECT * FROM BCS_SITE WHERE SITE_CODE = :p_s", [':p_s' => $site])[0] ?? [];
    $fe = trim((string)($s['FIN_ENTITY'] ?? ''));
    $comp = trim((string)(multiRec("SELECT DESCR FROM BCS_FINENT WHERE TRIM(FIN_ENTITY) = :p_f", [':p_f' => $fe])[0]['DESCR'] ?? ''));
    $phones = implode(' / ', array_filter([trim((string)($s['TELE1'] ?? '')), trim((string)($s['TELE2'] ?? ''))], 'strlen'));
    $addr = $t(($s['ADD1'] ?? '') . ' ' . ($s['ADD2'] ?? '')) . '<br>' . $t($s['CITY'] ?? '') . ' - ' . $h($s['PIN'] ?? '') . '.'
        . ($phones !== '' ? '<br>Phone : ' . $h($phones) : '');
    $logoFile = __DIR__ . '/../payroll/payslipLogo/' . preg_replace('/[^A-Z0-9]/', '', $fe) . '.jpg';
    $logo = is_file($logoFile) ? '<img src="' . $h($logoFile) . '" style="height:13mm" />' : '';
    return [$comp, $addr, $logo];
}

/** A voucher print (A5 landscape) as a PDF string. */
function eppVchPdf(string $html, string $foot, string $title): string
{
    require_once __DIR__ . "/../../../vendor/autoload.php";
    $css = 'body { font-family: sans-serif; font-size: 8pt; } table.w { width: 100%; border-collapse: collapse; font-size: 8pt; }
        td { vertical-align: top; } .co { font-size: 11pt; font-weight: bold; } .title { font-size: 11pt; font-weight: bold; text-align: center; }
        .c { text-align: center; } .r { text-align: right; } .box { border: 0.2mm solid #000; }
        table.grid { width: 100%; border-collapse: collapse; font-size: 8pt; } table.grid th, table.grid td { border: 0.2mm solid #000; padding: 1mm; }
        table.grid th { background: #e4e4e4; text-align: left; } table.grid th.r { text-align: right; } table.grid th.c { text-align: center; }
        .foot td { border: 0.2mm solid #000; height: 12mm; vertical-align: bottom; }';
    $tempDir = sys_get_temp_dir() . '/mpdf';
    if (!is_dir($tempDir)) {
        @mkdir($tempDir, 0775, true);
    }
    $mpdf = new \Mpdf\Mpdf(['format' => 'A5-L', 'margin_left' => 8, 'margin_right' => 8, 'margin_top' => 8, 'margin_bottom' => 26,
        'margin_footer' => 5, 'tempDir' => $tempDir]);
    $mpdf->SetTitle($title);
    $mpdf->WriteHTML($css, \Mpdf\HTMLParserMode::HEADER_CSS);
    $mpdf->SetHTMLFooter($foot . '<div class="r" style="font-size:7pt">Page {PAGENO} / {nbpg}</div>');
    $mpdf->WriteHTML($html, \Mpdf\HTMLParserMode::HTML_BODY);
    return $mpdf->Output('', \Mpdf\Output\Destination::STRING_RETURN);
}

/** Sends a PDF inline and stops. */
function eppVchSendPdf(string $pdf, string $file): void
{
    header_remove('Content-Type');
    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="' . preg_replace('/[^A-Za-z0-9._-]/', '_', $file) . '"');
    header('Content-Length: ' . strlen($pdf));
    echo $pdf;
    exit;
}

/** Runs a PL/SQL block in the open transaction; returns the binds (out ones filled). */
function eppVchPlsql(string $sql, array $binds, array $out = []): array
{
    global $sql___func___con;
    $stmt = oci_parse($sql___func___con, $sql);
    if (!$stmt) {
        throw new RuntimeException(oci_error($sql___func___con)['message'] ?? 'Unable to prepare the call.');
    }
    foreach ($out as $name) {
        $binds[$name] = '';
    }
    foreach (array_keys($binds) as $name) {
        oci_bind_by_name($stmt, $name, $binds[$name], in_array($name, $out, true) ? 60 : -1);
    }
    if (!@oci_execute($stmt, OCI_NO_AUTO_COMMIT)) {
        $error = oci_error($stmt) ?: [];
        oci_free_statement($stmt);
        throw new RuntimeException($error['message'] ?? 'Unable to run the call.', (int)($error['code'] ?? 0));
    }
    oci_free_statement($stmt);
    return $binds;
}

/**
 * The print of an authorized voucher from its posted lines (BCS_GL_TRACE of $tranId), A5
 * landscape: head, $title, voucher no / date, $info (extra rows: label => value), the lines with
 * totals, amount in words and remarks. Sends the PDF (stops); 404 when nothing is posted.
 */
function eppVchGlPrint(array $ctx, string $title, string $tranId, string $date, array $info, string $remarks, string $file): void
{
    $lines = multiRec(
        "SELECT TRIM(G.ACCT_CODE) AS ACCT, A.DESCR, TRIM(G.CCTR_CODE) AS CCTR,
                " . eppObAmtSql('G.DR_AMT') . " AS DR, " . eppObAmtSql('G.CR_AMT') . " AS CR
           FROM BCS_GL_TRACE G LEFT JOIN BCS_ACCOUNTS A ON A.ACCT_CODE = G.ACCT_CODE
          WHERE G.REF_ID = :p_id
          ORDER BY G.ID",
        [':p_id' => $tranId]
    ) ?: [];
    if (!$lines) {
        apiResponse(false, "Voucher {$tranId} has no posted lines to print.", null, 404);
    }
    $h = fn($v) => htmlspecialchars(trim((string)$v), ENT_QUOTES, 'UTF-8');
    $money = fn($v) => number_format((float)$v, 2);
    [$comp, $addr, $logo] = eppVchPrintHead($ctx['site']);
    $dr = '0.000';
    $cr = '0.000';
    $rows = '';
    foreach ($lines as $i => $l) {
        $dr = eppObSub($dr, '-' . $l['DR']);
        $cr = eppObSub($cr, '-' . $l['CR']);
        $rows .= '<tr><td class="c">' . ($i + 1) . '</td><td>' . $h($l['ACCT']) . '</td><td>' . $h($l['DESCR']) . '</td><td>' . $h($l['CCTR']) . '</td>'
            . '<td class="r">' . $money($l['DR']) . '</td><td class="r">' . $money($l['CR']) . '</td></tr>';
    }
    $extra = '';
    foreach ($info as $label => $value) {
        $extra .= '<tr><td colspan="2" style="padding-top:1mm">' . $h($label) . ' : <b>' . $h($value) . '</b></td></tr>';
    }
    $html = '<table class="w box"><tr><td style="width:12%">' . $logo . '</td><td class="c" style="width:43%"><div class="co">' . $h($comp) . '</div>' . $addr . '</td>'
        . '<td style="width:45%;border-left:0.2mm solid #000"><table class="w"><tr><td class="title c">' . $h($title) . '</td></tr></table>'
        . '<table class="w" style="border-top:0.2mm solid #000;margin-top:2mm"><tr><td style="padding-top:2mm">Voucher No : <b>' . $h($tranId) . '</b></td>'
        . '<td class="r" style="padding-top:2mm">Date : <b>' . $h(date('d-m-Y', strtotime($date))) . '</b></td></tr>' . $extra . '</table></td></tr></table>'
        . '<table class="grid" style="margin-top:2mm"><thead><tr><th class="c" style="width:5%">Sr No</th><th style="width:11%">Acct Code</th>'
        . '<th style="width:40%">Description</th><th style="width:14%">Cost Center</th><th class="r" style="width:15%">Debit Amt (Rs.)</th>'
        . '<th class="r">Credit Amt (Rs.)</th></tr></thead><tbody>' . $rows
        . '<tr><td colspan="4" class="r"><b>Total Amount</b></td><td class="r"><b>' . $money($dr) . '</b></td><td class="r"><b>' . $money($cr) . '</b></td></tr>'
        . '<tr><td colspan="6">Amount in Words : ' . $h(eppVchAmountWords($dr)) . '</td></tr>'
        . (trim($remarks) !== '' ? '<tr><td colspan="6">Remarks : ' . $h($remarks) . '</td></tr>' : '')
        . '</tbody></table>';
    $foot = '<table class="w foot"><tr><td style="width:50%">&nbsp;Authorised By</td><td>&nbsp;Received By</td></tr></table>';
    eppVchSendPdf(eppVchPdf($html, $foot, "{$title} {$tranId}"), "{$file}.pdf");
}
