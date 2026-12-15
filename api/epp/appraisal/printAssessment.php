<?php
/*
 * Assessment Form: the printable assessment of one employee (old assessment_form.php, TCPDF;
 * here mPDF as the other EPP prints).
 * Request:  GET ?emp=<employee code>   (an employee of one of the user's sites)
 * Response: application/pdf, "assessment_<name>_<year>.pdf"
 *
 * Header (company, year, employee details, increment dates), the history of increments on
 * the last five accounting year ends, the attributes grid with the punctuality figure of the
 * current accounting year, remarks and the HOD / MD signature lines.
 */

require_once __DIR__ . "/appraisalCommon.php";
require_once __DIR__ . "/../../../vendor/autoload.php";

use Mpdf\Mpdf;

eppItemAccess($empCode, EPP_APR_ASM_PROC, EPP_APR_ASM_SCREEN);
try {
    $emp = trim((string)($_GET['emp'] ?? ''));
    $sites = array_column(eppAprAsmSites($empCode), 'value');
    $e = $emp !== '' ? multiRec(
        "SELECT E.EMP_FNAME || ' ' || E.EMP_LNAME AS NAME, UTILITY_PROC.GET_DESIG_NAME(E.DESIGNATION) AS DESIG,
                TO_CHAR(E.DATE_JOIN, 'YYYY-MM-DD') AS DOJ, TO_CHAR(E.DATE_CONF, 'YYYY-MM-DD') AS DOC, E.WORK_SITE, E.HOL_TBLNO,
                (SELECT F.DESCR FROM BCS_FINENT F WHERE F.FIN_ENTITY = (SELECT S.FIN_ENTITY FROM BCS_SITE S WHERE S.SITE_CODE = E.WORK_SITE)) AS FIN_DESCR
           FROM BCS_EMPLOYEE E WHERE E.EMP_CODE = :p_emp",
        [':p_emp' => $emp]
    ) : [];
    if (empty($e) || !in_array(eppAprStr($e[0]['WORK_SITE']), $sites, true)) {
        apiResponse(false, "Employee not found in your sites.", null, 404);
    }
    $e = $e[0];
    $year = eppAprYear();

    // Employment type and tenure end (HRMS), reporting head by the organogram parent position.
    $tenure = multiRec(
        "SELECT * FROM (SELECT ETYPE_ID, TO_CHAR(EFF_TO, 'YYYY-MM-DD') AS EFF_TO FROM HRMSLIVE.HR_EMP_TENURE
                         WHERE EMP_CODE = :p_emp ORDER BY NVL(EFF_TO, DATE '3000-01-01') DESC) WHERE ROWNUM = 1",
        [':p_emp' => $emp]
    );
    $lastEnd = multiRec(
        "SELECT * FROM (SELECT TO_CHAR(EFF_TO, 'YYYY-MM-DD') AS EFF_TO FROM HRMSLIVE.HR_EMP_TENURE
                         WHERE EMP_CODE = :p_emp ORDER BY EFF_TO DESC) WHERE ROWNUM = 1",
        [':p_emp' => $emp]
    );
    $head = multiRec(
        "SELECT HO.FNAME || ' ' || HO.LNAME AS NM
           FROM (SELECT ORG_ID, ORG_LOC_ID FROM (SELECT ORG_ID, ORG_LOC_ID FROM HRMSLIVE.HR_EMP_OFFICE_DET
                   WHERE EMP_CODE = :p_emp AND SYSDATE BETWEEN EFFEC_FROM AND NVL(EFFEC_TO, DATE '3000-03-01')
                   ORDER BY EFFEC_TO DESC) WHERE ROWNUM = 1) O
           JOIN HRMSLIVE.HR_ORG_LOC_PARENT P ON P.ORG_ID = O.ORG_ID AND P.ORG_LOC_ID = O.ORG_LOC_ID
                AND SYSDATE BETWEEN P.EFFEC_FROM AND NVL(P.EFFEC_TO, DATE '3000-03-01')
           JOIN HRMSLIVE.HR_EMP_OFFICE_DET HD ON HD.ORG_ID = P.PARENT_ORGID AND HD.ORG_LOC_ID = P.PARENT_LOCID
                AND SYSDATE BETWEEN HD.EFFEC_FROM AND NVL(HD.EFFEC_TO, DATE '3000-03-01')
           JOIN HRMSLIVE.HR_EMPLOYEE_INFO HO ON HO.EMP_CODE = HD.EMP_CODE AND HO.STATUS = 'A'
          WHERE ROWNUM = 1",
        [':p_emp' => $emp]
    );
    $incr = multiRec(
        "SELECT COUNT(1) AS CNT, TO_CHAR(MAX(EFF_DATE), 'YYYY-MM-DD') AS PREV_INCR, TO_CHAR(MAX(EXP_DATE) + 1, 'YYYY-MM-DD') AS NEXT_INCR
           FROM BCS_EMPLOYEE_AD WHERE EMP_CODE = :p_emp",
        [':p_emp' => $emp]
    );
    $dates = array_column(multiRec(
        "SELECT * FROM (SELECT TO_CHAR(TO_DATE, 'YYYY-MM-DD') AS D FROM BCS_ACCT_PERIOD ORDER BY TO_DATE DESC) WHERE ROWNUM <= 5"
    ) ?: [], 'D');

    $name = eppAprName($e['NAME']);
    $doc = (string)($e['DOC'] ?? '');
    $confTitle = $doc !== '' ? 'Date Of Confirmation' : 'Due date of Probation/Confirmation';
    $prev = '';
    $next = '';
    if ((int)($incr[0]['CNT'] ?? 0) >= 1) {
        $prev = (string)$incr[0]['PREV_INCR'];
        $next = (string)$incr[0]['NEXT_INCR'];
    }
    $etype = trim((string)($tenure[0]['ETYPE_ID'] ?? ''));
    if ($etype === '6' || $etype === '5') {
        // Probationer / trainee: the tenure end is the confirmation and next increment date.
        $confTitle = $etype === '6' ? 'Date of Probation' : 'Date of Confirmation';
        $prev = '';
        $next = (string)($lastEnd[0]['EFF_TO'] ?? '');
        $doc = $next;
    }
    $history = eppAprHistory($emp, $dates);
    $att = eppAprAttendance($emp, eppAprStr($e['HOL_TBLNO']));

    $h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    $num = fn($v) => $v === null ? '' : rtrim(rtrim(number_format((float)$v, 2, '.', ''), '0'), '.');
    $cell = fn($v, $bold = false) => '<td class="r">' . ($bold ? '<b>' . $num($v) . '</b>' : $num($v)) . '</td>';

    $html = '<table class="form">'
        . '<tr><td colspan="6" class="c title">' . $h(eppAprStr($e['FIN_DESCR'])) . '</td></tr>'
        . '<tr><td colspan="6" class="c sub">ASSESSMENT FORM - FY ' . $h($year['prd']) . '</td></tr>'
        . '<tr><td colspan="3">Name of the Employee: <b>' . $h($name) . ' (' . $h($emp) . ')</b></td><td colspan="3">Date of Assesment: <b>' . date('d-M-Y') . '</b></td></tr>'
        . '<tr><td colspan="3">Designation: <b>' . $h(eppAprStr($e['DESIG'])) . '</b></td><td colspan="3">Reporting To: <b>' . $h(eppAprName($head[0]['NM'] ?? '')) . '</b></td></tr>'
        . '<tr><td colspan="3">Date of Joining: <b>' . $h(eppAprShowDate($e['DOJ'])) . '</b></td><td colspan="3">Years with Company: <b>' . $h(eppAprTenure((string)$e['DOJ'])) . '</b></td></tr>'
        . '<tr><td colspan="3">' . $h($confTitle) . ': <b>' . $h(eppAprShowDate($doc)) . '</b></td><td colspan="3">Work Site: <b>' . $h(eppAprStr($e['WORK_SITE'])) . '</b></td></tr>'
        . '<tr><td colspan="3">Last Date of increment: <b>' . $h(eppAprShowDate($prev)) . '</b></td><td colspan="3">Next Increment due: <b>' . $h(eppAprShowDate($next)) . '</b></td></tr>'
        . '<tr><td colspan="6">&nbsp;</td></tr>'
        . '<tr><td rowspan="2" class="c" style="width:30%"><b>Heads</b></td><td colspan="5" class="c"><b>History of Increments</b></td></tr><tr>';
    foreach ($history['columns'] as $i => $c) {
        $html .= '<td class="c">' . ($i === 0 ? 'Present<br>Emolument<br>Rs.' : 'Year P.M.<br>Rs.<br>' . $h(substr($c, 10))) . '</td>';
    }
    $html .= '</tr>';
    foreach ($history['heads'] as $hd) {
        $html .= '<tr><td>' . $h($hd['name']) . '</td>' . implode('', array_map(fn($v) => $cell($v), $hd['amounts'])) . '</tr>';
    }
    $html .= '<tr><td><b>Total</b></td>' . implode('', array_map(fn($v) => $cell($v, true), $history['total'])) . '</tr>';
    $html .= '<tr><td>Indirect Cost Value (%)</td>' . implode('', array_map(
        fn($v) => '<td class="r">' . ($v ? $num($v['amount']) . ($v['pct'] !== null ? ' (' . $num($v['pct']) . '%)' : '') : '') . '</td>',
        $history['indirect']
    )) . '</tr>';
    $html .= '<tr><td><b>Total CTC</b></td>' . implode('', array_map(fn($v) => $cell($v, true), $history['ctc'])) . '</tr>';
    $html .= '<tr><td><b>Increment</b></td>' . implode('', array_map(fn($v) => $cell($v), $history['increment'])) . '</tr>';
    $html .= '<tr><td colspan="6">&nbsp;</td></tr>'
        . '<tr><td><b>Attributes</b></td><td class="c"><b>Poor</b></td><td class="c"><b>Average</b></td><td class="c"><b>Good</b></td><td class="c"><b>Excellent</b></td><td class="c"><b>Remark</b></td></tr>'
        . '<tr><td>Punctuality : <b>' . ($att['punctuality'] !== null ? $num($att['punctuality']) . ' %' : '-') . '</b></td><td></td><td></td><td></td><td></td><td></td></tr>'
        . '<tr><td>Attendance</td><td></td><td></td><td></td><td></td><td></td></tr>';
    foreach (EPP_APR_ATTRIBUTES as $a) {
        $html .= '<tr><td>' . $h($a) . '</td><td></td><td></td><td></td><td></td><td></td></tr>';
    }
    $html .= '<tr><td colspan="6" class="nb"><b>Remarks: </b></td></tr><tr><td colspan="6" style="height:22mm">&nbsp;</td></tr>'
        . '</table>'
        . '<table class="sign"><tr><td style="width:50%"><b>H.O.D.s Signature</b></td><td style="width:50%;text-align:right"><b>M.D.s Signature</b></td></tr></table>'
        . '<p class="small">Printed On: ' . date('d-M-Y h:i:s a') . '</p>';

    $css = 'body { font-family: sans-serif; font-size: 8pt; }
        table.form { width: 100%; border-collapse: collapse; }
        table.form td { border: 0.2mm solid #000; padding: 1.3mm; vertical-align: middle; }
        table.form td.nb { border-bottom: none; }
        .title { font-size: 14pt; font-weight: bold; } .sub { font-size: 11pt; font-weight: bold; }
        .c { text-align: center; } .r { text-align: right; }
        table.sign { width: 100%; margin-top: 14mm; font-size: 9pt; } .small { font-size: 7pt; margin-top: 4mm; }';

    $tempDir = sys_get_temp_dir() . '/mpdf';
    if (!is_dir($tempDir)) {
        @mkdir($tempDir, 0775, true);
    }
    $mpdf = new Mpdf(['format' => 'A4', 'margin_left' => 10, 'margin_right' => 10, 'margin_top' => 8, 'margin_bottom' => 8, 'tempDir' => $tempDir]);
    $mpdf->SetTitle($name . '_' . $year['prd']);
    $mpdf->WriteHTML($css, \Mpdf\HTMLParserMode::HEADER_CSS);
    $mpdf->WriteHTML($html, \Mpdf\HTMLParserMode::HTML_BODY);
    $pdf = $mpdf->Output('', \Mpdf\Output\Destination::STRING_RETURN);

    $file = preg_replace('/[^A-Za-z0-9._-]/', '_', "assessment_{$name}_{$year['prd']}") . '.pdf';
    header_remove('Content-Type');
    header('Content-Type: application/pdf');
    header('Content-Length: ' . strlen($pdf));
    header("Content-Disposition: inline; filename=\"{$file}\"");
    header('X-Content-Type-Options: nosniff');
    echo $pdf;
    exit;
} catch (Throwable $e) {
    error_log("printAssessment: " . $e->getMessage());
    apiResponse(false, "Unable to print the assessment form. Please try again.", null, 500);
}
