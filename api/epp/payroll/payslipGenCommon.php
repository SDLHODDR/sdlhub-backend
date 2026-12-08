<?php
/*
 * EPP > Admin > Payroll Process > Generate Payslip (old payslip_gen.php): for a pay site, month
 * and process group range,
 *   - Generate PDF makes one payslip PDF per employee whose payroll voucher is made (old
 *     reports/pdfReport/payslip.php): a "salary slip", or a "payment advice" for the groups in
 *     system parameter PROC_GRP_EXCLD; files salaryslip_<emp>_<Mon-YYYY>.pdf /
 *     payadvice_<emp>_<Mon-YYYY>.pdf, as before;
 *   - Get Data lists the month's PDFs of the site's employees in the range, with whether each was
 *     mailed;
 *   - Send Mail queues a mail with the payslip to each employee not mailed yet (old
 *     utility.php?sendPaySlipMail), in BCS_MAILBOX_EPP.
 *
 * Changes to the old page: the PDFs are made with mPDF and kept under uploads/epp/payslips/<month>
 * on this server; the list also shows employees who have left (the old one showed only active
 * ones, though it made their payslips); the month, site and groups are checked; Send Mail queues
 * only when EPP_PAYSLIP_MAIL=1 in .env, because the mail sender (old mailbox_scheduler.php) reads
 * attachments from the old EPP folder and can't see these files yet: it would send the mail
 * without the payslip.
 *
 * Access: users with the page's screen.
 */

require_once __DIR__ . "/attdCalcCommon.php";
require_once __DIR__ . "/../../config/path.php"; // DOCUMENT_ROOT, documentRootPath()
require_once __DIR__ . "/../../../vendor/autoload.php";

use Mpdf\Mpdf;

const EPP_PSG_PROC = 'payslip_gen.php';
const EPP_PSG_DIR = 'uploads/epp/payslips';

function eppPsgAccess(string $empCode): string
{
    return eppVndAccess($empCode, EPP_PSG_PROC, 'payslip_gen', 'payslips', true);
}

/** Months of the login year, latest first: [{value, label}] (label MON-YYYY). */
function eppPsgPeriods(): array
{
    return eppAtcPeriods();
}

/** Process groups of the site's employees (active, or leaving in or after the month), as the old page. */
function eppPsgGroups(string $site, string $period): array
{
    return eppVndOpts(multiRec(
        "SELECT DISTINCT TRIM(E.PROC_GROUP) AS V, TRIM(P.PGRP_DESC) AS D
           FROM BCS_EMPLOYEE E JOIN BCS_PAYROLL_GROUPS P ON TRIM(P.PGRP_CODE) = TRIM(E.PROC_GROUP)
          WHERE TRIM(E.PAY_SITE) = :p_site
            AND (E.STATUS = 'A' OR LAST_DAY(TO_DATE(:p_prd, 'YYYYMM')) <= LAST_DAY(E.RELIEVE_DATE))
          ORDER BY 1",
        [':p_site' => $site, ':p_prd' => $period]
    ) ?: []);
}

/** Site, month and group range from a request; 400 unless valid. Returns [site, period, grpFrom, grpTo]. */
function eppPsgScope(array $in, string $empCode): array
{
    $site = mb_strtoupper(trim((string)($in['site'] ?? '')));
    $period = trim((string)($in['period'] ?? ''));
    $grpFrom = mb_strtoupper(trim((string)($in['grpFrom'] ?? '')));
    $grpTo = mb_strtoupper(trim((string)($in['grpTo'] ?? '')));
    $errors = [];
    if (!in_array($site, array_column(eppVndUserSites($empCode), 'value'), true)) {
        $errors['site'] = "Please select the site code.";
    }
    if (!in_array($period, array_column(eppPsgPeriods(), 'value'), true)) {
        $errors['period'] = "Please select the month.";
    }
    if (!$errors) {
        $groups = array_column(eppPsgGroups($site, $period), 'value');
        if (!in_array($grpFrom, $groups, true)) {
            $errors['grpFrom'] = "Please select Group From.";
        }
        if (!in_array($grpTo, $groups, true)) {
            $errors['grpTo'] = "Please select Group To.";
        } elseif (!isset($errors['grpFrom']) && strcmp($grpFrom, $grpTo) > 0) {
            $errors['grpTo'] = "Group To can't be before Group From.";
        }
    }
    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }
    return [$site, $period, $grpFrom, $grpTo];
}

/** "Nov-2026" for 202611. */
function eppPsgMonthName(string $period): string
{
    return date('M-Y', strtotime(substr($period, 0, 4) . '-' . substr($period, 4, 2) . '-01'));
}

/** The month's folder (relative to the document root). */
function eppPsgDir(string $period): string
{
    return EPP_PSG_DIR . '/' . $period;
}

/** Full path of a month's payslip file, or '' when the name isn't one of ours. */
function eppPsgFilePath(string $period, string $file): string
{
    if (!preg_match('/^\d{6}$/', $period) || !preg_match('/^(salaryslip|payadvice)_[A-Za-z0-9]+_[A-Za-z]{3}-\d{4}\.pdf$/', $file)) {
        return '';
    }
    return documentRootPath(eppPsgDir($period) . '/' . $file);
}

/** Process groups paid by "payment advice" (system parameter PROC_GRP_EXCLD), as the old LIKE test. */
function eppPsgIsAdvice(string $group): bool
{
    static $cache = [];
    if (!array_key_exists($group, $cache)) {
        $cache[$group] = $group !== '' && !empty(multiRec(
            "SELECT 1 AS OK FROM BCS_SYS_PARAMS WHERE KEY = 'PROC_GRP_EXCLD' AND STATUS = 'A' AND VALUE LIKE '%' || :p_grp || '%' AND ROWNUM = 1",
            [':p_grp' => $group]
        ));
    }
    return $cache[$group];
}

/** File name of an employee's payslip. */
function eppPsgFileName(string $emp, string $group, string $period): string
{
    return (eppPsgIsAdvice($group) ? 'payadvice_' : 'salaryslip_') . $emp . '_' . eppPsgMonthName($period) . '.pdf';
}

/** Makes the payslip PDFs of the range (employees whose payroll voucher is made). Returns how many. */
function eppPsgGenerate(string $site, string $period, string $grpFrom, string $grpTo): int
{
    $h = fn($v) => htmlspecialchars(trim((string)($v ?? '')), ENT_QUOTES, 'UTF-8');
    $amt = fn($v) => number_format((float)$v, 2, '.', '');

    $siteRow = multiRec(
        "SELECT S.DESCR, S.ADD1, S.ADD2, S.CITY, S.PIN, S.TELE1, S.TELE2, TRIM(S.FIN_ENTITY) AS FIN_ENTITY, F.DESCR AS FIN_DESCR
           FROM BCS_SITE S LEFT JOIN BCS_FINENT F ON TRIM(F.FIN_ENTITY) = TRIM(S.FIN_ENTITY)
          WHERE TRIM(S.SITE_CODE) = :p_site",
        [':p_site' => $site]
    )[0] ?? [];
    $logoFile = __DIR__ . '/payslipLogo/' . preg_replace('/[^A-Z0-9]/', '', (string)($siteRow['FIN_ENTITY'] ?? '')) . '.jpg';
    $logo = is_file($logoFile) ? '<img src="' . $h($logoFile) . '" height="50" width="71" />' : '';
    $address = $h(ucwords(strtolower(trim(($siteRow['ADD1'] ?? '') . ' ' . ($siteRow['ADD2'] ?? '')))));
    $city = $h(ucwords(strtolower((string)($siteRow['CITY'] ?? ''))));
    $phone = $h($siteRow['TELE1'] ?? '') . (trim((string)($siteRow['TELE2'] ?? '')) !== '' ? ' / ' . $h($siteRow['TELE2']) : '');

    $year = (int)substr($period, 0, 4);
    $monthDays = (int)date('t', mktime(0, 0, 0, (int)substr($period, 4, 2), 1, $year));
    $leaveSkip = array_filter(array_map('trim', explode(',', (string)(multiRec(
        "SELECT VALUE FROM BCS_SYS_PARAMS WHERE KEY = 'LEAVE' AND STATUS = 'A'"
    )[0]['VALUE'] ?? ''))));

    $pays = multiRec(
        "SELECT PAY.ID, TRIM(PAY.EMP_CODE) AS EMP_CODE, PAY.PAID_DAYS, PAY.ALLOW_AMT, PAY.DEDN_AMT, TO_CHAR(PAY.PAY_DATE, 'YYYY-MM-DD') AS PAY_ISO,
                TO_CHAR(TO_DATE(PAY.PRD_CODE, 'YYYYMM'), 'Mon-YYYY') AS PAYMON,
                INITCAP(UTILITY_PROC.GET_SUNDRY_NAME('E', PAY.EMP_CODE)) AS EMP_NAME,
                INITCAP(UTILITY_PROC.GET_DESIG_NAME(PAY.DESIGNATION)) AS DESIG_NAME,
                INITCAP(UTILITY_PROC.GET_DEPT_NAME(PAY.DEPT_CODE)) AS DEPT_NAME, TRIM(V.PROC_GROUP) AS PROC_GROUP,
                EMP.PF_NO, TO_CHAR(EMP.DATE_JOIN, 'DD-Mon-YYYY') AS DATE_JOIN, EMP.IT_NO, EMP.ESIC_NO, EMP.UAN_NO, EMP.MEMBER_ID,
                A.HOLI_DAYS, A.WOFF_DAYS, A.PAID_DAYS AS ATTD_PAID
           FROM BCS_PAYROLL PAY
           JOIN BCS_PAYROLL_VOUCHER V ON TO_CHAR(PAY.ID) = V.REF_NO
           JOIN BCS_EMPLOYEE EMP ON EMP.EMP_CODE = PAY.EMP_CODE
           LEFT JOIN BCS_ATTENDANCE_MON A ON A.EMP_CODE = PAY.EMP_CODE AND TRIM(A.PRD_CODE) = :p_prd
          WHERE TRIM(EMP.PROC_GROUP) BETWEEN :p_gfr AND :p_gto
            AND TRIM(PAY.SITE_CODE_PAY) = :p_site AND TRIM(PAY.PRD_CODE) = :p_prd
            AND PAY.ID IN (SELECT PROL_ID FROM BCS_PAYROLL_DET WHERE TRIM(PRD_CODE) = :p_prd)
          ORDER BY EMP.EMP_CODE",
        [':p_site' => $site, ':p_prd' => $period, ':p_gfr' => $grpFrom, ':p_gto' => $grpTo]
    ) ?: [];
    if (!$pays) {
        return 0;
    }

    $dir = documentRootPath(eppPsgDir($period));
    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
        throw new RuntimeException("Unable to create {$dir}.");
    }
    $tempDir = sys_get_temp_dir() . '/mpdf';
    if (!is_dir($tempDir)) {
        @mkdir($tempDir, 0775, true);
    }

    $lines = function (array $rows, string $label) use ($h, $amt) {
        $out = '';
        foreach ($rows as $name => $value) {
            $out .= '<tr><td width="55%">' . $h($name) . '</td><td width="5%" align="right">:</td>'
                . '<td width="40%" align="right">' . $amt($value) . '&nbsp;&nbsp;</td></tr>';
        }
        for ($r = count($rows); $r < 9; $r++) {
            $out .= '<tr><td colspan="3">&nbsp;</td></tr>';
        }
        return $out;
    };

    $made = 0;
    $seen = [];
    foreach ($pays as $p) {
        $emp = (string)$p['EMP_CODE'];
        if (isset($seen[$emp])) {
            continue; // one payslip per employee, as the old file name
        }
        $seen[$emp] = true;
        $group = (string)$p['PROC_GROUP'];
        $advice = eppPsgIsAdvice($group);

        // Earnings and deductions of the payroll, in their order.
        $earn = [];
        $dedn = [];
        foreach (multiRec(
            "SELECT D.PAYABLE, A.SH_DESCR, D.AMOUNT FROM BCS_PAYROLL_DET D JOIN BCS_ALLW_DEDN A ON A.AD_CODE = D.AD_CODE
              WHERE D.PROL_ID = :p_id AND D.AMOUNT > 0 AND D.POST_YN = 'Y' AND D.PAYABLE IN ('A', 'D')
              ORDER BY D.SEQ_NO",
            [':p_id' => $p['ID']]
        ) ?: [] as $d) {
            if ($d['PAYABLE'] === 'A') {
                $earn[trim((string)$d['SH_DESCR'])] = $d['AMOUNT'];
            } else {
                $dedn[trim((string)$d['SH_DESCR'])] = $d['AMOUNT'];
            }
        }
        $arr = multiRec(
            "SELECT SUM(DIFF_ALLOWAMT) AS ARR_ALL, SUM(DIFF_DEDNAMT) AS ARR_DED FROM BCS_PAYROLL_ARREARS
              WHERE EMP_CODE = :p_emp AND TRIM(PRD_CODE_ACC) = :p_prd",
            [':p_emp' => $emp, ':p_prd' => $period]
        )[0] ?? [];
        $allow = (float)$p['ALLOW_AMT'];
        $deduct = (float)$p['DEDN_AMT'];
        if (abs((float)($arr['ARR_ALL'] ?? 0)) > 0) {
            $earn['Arrears'] = $arr['ARR_ALL'];
            $allow += (float)$arr['ARR_ALL'];
        }
        if (abs((float)($arr['ARR_DED'] ?? 0)) > 0) {
            $dedn['Arrears'] = $arr['ARR_DED'];
            $deduct += (float)$arr['ARR_DED'];
        }
        $allow = round($allow);
        $deduct = round($deduct);
        $net = $allow - $deduct;

        // Leaves (salary slip only).
        $leaveRows = '';
        if (!$advice) {
            foreach (multiRec(
                "SELECT TRIM(LVE_CODE) AS LVE_CODE, AVAIL_DAYS, TO_CHAR(EFF_DATE, 'YYYY-MM-DD') AS EFF_ISO FROM BCS_LEAVE_BALANCE
                  WHERE EMP_CODE = :p_emp AND LVE_CODE NOT IN ('OL') AND TO_DATE(:p_pay, 'YYYY-MM-DD') BETWEEN EFF_DATE AND UPTO_DATE",
                [':p_emp' => $emp, ':p_pay' => $p['PAY_ISO']]
            ) ?: [] as $lv) {
                if (in_array($lv['LVE_CODE'], $leaveSkip, true)) {
                    continue;
                }
                $taken = multiRec(
                    "SELECT NVL(AMOUNT, 0) AS N FROM BCS_PAYROLL_DET WHERE AD_CODE = :p_lv AND PROL_ID = :p_id",
                    [':p_lv' => $lv['LVE_CODE'], ':p_id' => $p['ID']]
                )[0]['N'] ?? '';
                $used = multiRec(
                    "SELECT SUM(NO_DAYS) AS N FROM BCS_EMP_LEAVES
                      WHERE EMP_CODE = :p_emp AND LVE_CODE = :p_lv
                        AND LVE_DATE_FR BETWEEN TO_DATE(:p_eff, 'YYYY-MM-DD') AND LAST_DAY(TO_DATE(:p_prd, 'YYYYMM'))",
                    [':p_emp' => $emp, ':p_lv' => $lv['LVE_CODE'], ':p_eff' => $lv['EFF_ISO'], ':p_prd' => $period]
                )[0]['N'] ?? 0;
                $leaveRows .= '<tr><td width="36%" align="center">' . $h($lv['LVE_CODE']) . '</td>'
                    . '<td width="32%" align="center">' . $h($taken) . '</td>'
                    . '<td width="32%" align="center">' . $h((float)$lv['AVAIL_DAYS'] - (float)$used) . '</td></tr>';
            }
            if ($leaveRows !== '') {
                $leaveRows = '<tr><td align="center">Leave</td><td align="center">Enjoyed</td><td align="center">Balance</td></tr>' . $leaveRows;
            }
        }
        $lwp = $monthDays - (float)($p['ATTD_PAID'] ?? 0);

        $html = '<table width="100%" class="box" cellspacing="0" cellpadding="3"><tr>
            <td width="50%" class="br"><table width="100%"><tr>
                <td width="20%" align="center">' . $logo . '</td>
                <td width="80%" align="center"><b style="font-size:9pt;">' . $h($siteRow['FIN_DESCR'] ?? '') . '</b><br />
                    <span style="font-size:7pt;">' . $address . '<br />' . $city . ' - ' . $h($siteRow['PIN'] ?? '') . '.<br />Phone : ' . $phone . '</span></td>
            </tr></table></td>
            <td width="50%"><table width="100%">
                <tr><td align="center" style="font-size:10pt;"><b>' . ($advice ? 'PAYMENT ADVICE' : 'SALARY SLIP') . '</b></td></tr>
                <tr><td class="bt"><table width="100%"><tr>
                    <td width="70%">Name : <b>' . $h($p['EMP_NAME']) . ' (' . $h($emp) . ')</b></td>
                    <td width="30%" align="right">Month : <b>' . $h($p['PAYMON']) . '</b></td>
                </tr></table></td></tr>
            </table></td>
        </tr></table>';

        $info = $advice
            ? '<tr><td width="15%">Department</td><td width="35%">: ' . $h($p['DEPT_NAME']) . '</td>
                   <td width="15%">PAN No</td><td width="35%">: ' . $h($p['IT_NO']) . '</td></tr>'
            : '<tr><td width="15%">Department</td><td colspan="3">: ' . $h($p['DEPT_NAME']) . '</td></tr>
               <tr><td>Designation</td><td colspan="3">: ' . $h($p['DESIG_NAME']) . '</td></tr>
               <tr><td>Joining Date</td><td width="35%">: ' . $h($p['DATE_JOIN']) . '</td><td width="15%">PAN No</td><td width="35%">: ' . $h($p['IT_NO']) . '</td></tr>
               <tr><td>PF No</td><td>: ' . $h($p['PF_NO']) . '</td><td>Member Id</td><td>: ' . $h($p['MEMBER_ID']) . '</td></tr>
               <tr><td>ESIC No</td><td>: ' . $h($p['ESIC_NO']) . '</td><td>UAN No</td><td>: ' . $h($p['UAN_NO']) . '</td></tr>';

        $html .= '<table width="100%" class="box" cellspacing="0" cellpadding="0">
            <tr><td width="70%" class="bt"><table width="100%" cellpadding="2">' . $info . '</table></td>
                <td width="30%" class="bt"><table width="100%" cellpadding="2">' . $leaveRows . '</table></td></tr>';
        if (!$advice) {
            $html .= '<tr><td colspan="2" class="bt"><table width="100%" cellpadding="2"><tr>
                <td width="20%">Actual Days : ' . $monthDays . '</td>
                <td width="20%">Paid Days : ' . $h($p['PAID_DAYS']) . '</td>
                <td width="20%">W. Off Days : ' . $h($p['WOFF_DAYS']) . '</td>
                <td width="20%">Holidays : ' . number_format((float)$p['HOLI_DAYS'], 0) . '</td>
                <td width="20%">LWP : ' . $h($lwp ?: 0) . '</td>
            </tr></table></td></tr>';
        }
        $html .= '<tr>
                <td width="50%" class="bt br head"><table width="100%" cellpadding="2"><tr><td width="70%">' . ($advice ? 'Payment' : 'Earnings') . '</td><td width="30%" align="center">Amount</td></tr></table></td>
                <td width="50%" class="bt head"><table width="100%" cellpadding="2"><tr><td width="70%">Deduction</td><td width="30%" align="center">Amount</td></tr></table></td>
            </tr>
            <tr>
                <td class="bt br"><table width="100%" cellpadding="2">' . $lines($earn, '') . '
                    <tr><td class="bt" align="right">' . ($advice ? 'Total' : 'Total Earnings') . '</td><td class="bt" align="right">:</td><td class="bt" align="right"><b>' . $amt($allow) . '</b>&nbsp;&nbsp;</td></tr></table></td>
                <td class="bt"><table width="100%" cellpadding="2">' . $lines($dedn, '') . '
                    <tr><td class="bt" align="right">' . ($advice ? 'Total' : 'Total Deductions') . '</td><td class="bt" align="right">:</td><td class="bt" align="right"><b>' . $amt($deduct) . '</b>&nbsp;&nbsp;</td></tr></table></td>
            </tr>
            <tr>
                <td class="bt"></td>
                <td class="bt"><table width="100%" cellpadding="2"><tr><td width="70%" align="right">Net Amount</td><td width="5%" align="right">:</td><td width="25%" align="right"><b>' . $amt($net) . '</b>&nbsp;&nbsp;</td></tr></table></td>
            </tr>
        </table>';
        $html .= $advice
            ? '<p style="margin-top:40mm;font-size:9pt;">This is computer generated advice do not require signature.</p>'
            : '<table width="95%" style="margin-top:18mm;font-size:9pt;"><tr><td width="80%"></td><td width="20%" align="center" class="bt">Signature</td></tr></table>';

        $css = 'body { font-family: helvetica; font-size: 8pt; }
            table { border-collapse: collapse; font-size: 8pt; }
            .box { border: 1px solid #000; }
            .bt { border-top: 1px solid #000; }
            .br { border-right: 1px solid #000; }
            .head { background-color: #D5D3D3; }
            td { vertical-align: top; }';

        $mpdf = new Mpdf([
            'format' => 'A5-L',
            'margin_left' => 9, 'margin_right' => 9, 'margin_top' => 10, 'margin_bottom' => 5,
            'tempDir' => $tempDir,
        ]);
        $mpdf->SetTitle(($advice ? 'Payment Advice ' : 'Salary Slip ') . $emp . ' ' . $p['PAYMON']);
        $mpdf->WriteHTML($css, \Mpdf\HTMLParserMode::HEADER_CSS);
        $mpdf->WriteHTML($html, \Mpdf\HTMLParserMode::HTML_BODY);
        $mpdf->Output($dir . '/' . eppPsgFileName($emp, $group, $period), \Mpdf\Output\Destination::FILE);
        $made++;
    }
    return $made;
}

/**
 * The month's payslip files of the site's employees in the range:
 * [{code, name, group, groupLabel, file, size (KB), mailed}], by group then code.
 */
function eppPsgFiles(string $site, string $period, string $grpFrom, string $grpTo): array
{
    $dir = documentRootPath(eppPsgDir($period));
    if (!is_dir($dir)) {
        return [];
    }
    $files = [];
    foreach (scandir($dir) ?: [] as $f) {
        if (preg_match('/^(?:salaryslip|payadvice)_([A-Za-z0-9]+)_[A-Za-z]{3}-\d{4}\.pdf$/', $f, $m)) {
            $files[strtoupper($m[1])] = $f;
        }
    }
    if (!$files) {
        return [];
    }

    $mailed = [];
    foreach (multiRec(
        "SELECT ATTACHMENT FROM BCS_MAILBOX_EPP_ATTACHMENT WHERE ATTACHMENT LIKE :p_like",
        [':p_like' => '%_' . eppPsgMonthName($period) . '.pdf']
    ) ?: [] as $a) {
        $mailed[basename(str_replace('\\', '/', (string)$a['ATTACHMENT']))] = true;
    }

    $rows = [];
    foreach (multiRec(
        "SELECT TRIM(E.EMP_CODE) AS EMP_CODE, TRIM(E.EMP_FNAME) || ' ' || TRIM(E.EMP_LNAME) AS NAME,
                TRIM(E.PROC_GROUP) AS PROC_GROUP, TRIM(G.PGRP_DESC) AS PGRP_DESC
           FROM BCS_EMPLOYEE E LEFT JOIN BCS_PAYROLL_GROUPS G ON TRIM(G.PGRP_CODE) = TRIM(E.PROC_GROUP)
          WHERE TRIM(E.PAY_SITE) = :p_site AND TRIM(E.PROC_GROUP) BETWEEN :p_gfr AND :p_gto
          ORDER BY E.PROC_GROUP, E.EMP_CODE",
        [':p_site' => $site, ':p_gfr' => $grpFrom, ':p_gto' => $grpTo]
    ) ?: [] as $e) {
        $code = strtoupper((string)$e['EMP_CODE']);
        if (!isset($files[$code])) {
            continue;
        }
        $file = $files[$code];
        $rows[] = [
            'code'       => (string)$e['EMP_CODE'],
            'name'       => trim((string)$e['NAME']),
            'group'      => (string)$e['PROC_GROUP'],
            'groupLabel' => trim($e['PROC_GROUP'] . ' - ' . ($e['PGRP_DESC'] ?? ''), ' -'),
            'file'       => $file,
            'size'       => number_format(filesize($dir . '/' . $file) / 1024, 1, '.', ''),
            'mailed'     => isset($mailed[$file]),
        ];
    }
    return $rows;
}
