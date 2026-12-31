<?php
/*
 * EPP > Admin > Transaction > Insurance Docs and Insurance (old insurance_docs.php /
 * insurance_docs_sv.php, insurance.php / insurance_sv.php).
 *
 * Insurance Docs (BCS_INSURANCE, master BCS_INS_DOCUMENTS_MST): for the current accounting
 * year, tick the documents of the year's policy, each with a common file (sent to everyone)
 * and/or an individual-file flag. A document is added once a year; List shows every year's.
 *
 * Insurance (BCS_INSURANCE_EMP: the year's insured employees and amounts):
 *   - Get Data: a pay site's insured active employees in a payroll group range, with their
 *     letter PDF and whether they were mailed (BCS_INSURANCE_LOG);
 *   - Generate PDF: one cover letter per employee (as the old TCPDF letter, made with mPDF), on
 *     the company's letterhead (by the site's FIN_ENTITY), file <emp>_letter_<yyyy>.pdf;
 *   - Send Mail: queues, in BCS_MAILBOX_EPP, a mail with the letter, the health card and the
 *     year's common documents to every employee of the list not mailed yet, and logs it.
 *
 * Changes to the old pages:
 *   - the year is the current accounting year (old: fixed 26-27), and the letter's reference,
 *     dates, policy period and insurer are entered on the page (old: written in the code each
 *     year); they are kept for the year in letter.json;
 *   - mail attachments are the year's common documents of Insurance Docs (old: fixed file
 *     names); a document whose name starts with a company code (SDL / SHL / OPL) goes only to
 *     that company's employees;
 *   - Send Mail skips employees already mailed for the year (the old one mailed the whole list
 *     again), and queues only when EPP_INSURANCE_MAIL=1 in .env: the mail sender (old
 *     mailbox_scheduler.php) reads attachments from the old EPP folder and can't see the files
 *     made here yet.
 * New files are kept under uploads/epp/insurance/<year>; old ones (assets/insurance_doc/...)
 * open when EPP_OLD_ROOT points to the old EPP folder.
 */

require_once __DIR__ . "/../item/itemCommon.php";
require_once __DIR__ . "/../common/eppUpload.php";

const EPP_INSD_PROC = 'insurance_docs.php';
const EPP_INSD_SCREEN = 'Insurance Docs';
const EPP_INS_PROC = 'insurance.php';
const EPP_INS_SCREEN = 'Insurance';
const EPP_INS_DIR = 'uploads/epp/insurance';
const EPP_INS_OLD_DIR = 'assets/insurance_doc';

/*
 * The letter's company by FIN_ENTITY (as the old letter's site blocks). Images are looked up in
 * the year's folder (new, then old EPP): letterhead, footer, signature.
 */
const EPP_INS_COMPANIES = [
    'SDL' => [
        'name' => 'SHREE DHOOTAPAPESHWAR LTD.', 'signatory' => 'Avinash G. Thakur', 'designation' => 'Sr. Manager – Administration',
        'header' => 'sdl.jpg', 'footer' => '', 'sign' => 'avinash_thakur_sign.png',
    ],
    'OPL' => [
        'name' => 'OM PHARMACEUTICALS LIMITED', 'signatory' => 'P. S. Narayanan', 'designation' => 'Sr. Manager - Finance',
        'header' => 'opl1.jpg', 'footer' => 'opl2.jpg', 'sign' => 'ps_narayanan_sign.png',
    ],
    'SHL' => [
        'name' => 'SOLUMIKS HERBACEUTICAL LIMITED.', 'signatory' => 'Hanumant Mandale', 'designation' => 'Head - Finance & Accounts',
        'header' => 'shl1.jpg', 'footer' => 'shl2.jpg', 'sign' => 'hanumant_mandale_sign.png',
    ],
];
const EPP_INS_LETTER_FIELDS = ['refSDL', 'refOPL', 'refSHL', 'letterDate', 'policyFrom', 'policyTo', 'circularDate', 'emailDate', 'insurer'];

function eppInsStr($v): string
{
    return trim(html_entity_decode((string)$v, ENT_QUOTES, 'UTF-8'));
}

/** The current accounting year ('26-27'). */
function eppInsFy(): string
{
    $fy = trim((string)(multiRec("SELECT ACCT_PRD FROM BCS_PERIOD WHERE SYSDATE BETWEEN FR_DATE AND TO_DATE AND ROWNUM = 1")[0]['ACCT_PRD'] ?? ''));
    if (!preg_match('/^\d{2}-\d{2}$/', $fy)) {
        throw new RuntimeException("No current accounting year in BCS_PERIOD.");
    }
    return $fy;
}

/** The year's folder (relative to DOCUMENT_ROOT), made when missing. */
function eppInsDir(string $fy, string $sub = ''): string
{
    $rel = EPP_INS_DIR . '/' . $fy . ($sub !== '' ? '/' . $sub : '');
    $full = documentRootPath($rel);
    if (!is_dir($full) && !mkdir($full, 0775, true) && !is_dir($full)) {
        throw new RuntimeException("Unable to create the folder " . $rel);
    }
    return $rel;
}

/** A file of the year's folder: new, else old EPP ('' when neither has it). Returns a saved-path. */
function eppInsYearFile(string $fy, string $name): string
{
    if ($name === '') {
        return '';
    }
    foreach ([EPP_INS_DIR . "/{$fy}/{$name}", EPP_INS_OLD_DIR . "/{$fy}/{$name}"] as $p) {
        $full = eppUploadFullPath($p);
        if ($full !== '' && is_file($full)) {
            return $p;
        }
    }
    return '';
}

/* ---------------- Insurance Docs ---------------- */

/** The year's document rows: [{docId, title, checked, id, path, fileName, flag}]. */
function eppInsDocRows(string $fy): array
{
    $have = [];
    foreach (multiRec("SELECT ID, DOC_CODE, DOC_PATH, FLAG FROM BCS_INSURANCE WHERE FY = :p_fy ORDER BY ID", [':p_fy' => $fy]) ?: [] as $r) {
        $have[trim((string)$r['DOC_CODE'])] ??= $r;
    }
    return array_map(function ($m) use ($have) {
        $r = $have[(string)$m['DOC_ID']] ?? null;
        $path = $r ? trim((string)$r['DOC_PATH']) : '';
        return [
            'docId'    => (string)$m['DOC_ID'],
            'title'    => eppInsStr($m['DOC_DESC']),
            'checked'  => $r !== null,
            'id'       => $r ? (string)$r['ID'] : '',
            'fileName' => $path !== '' ? eppInsFileName($path) : '',
            'flag'     => $r ? eppInsStr($r['FLAG']) : '',
        ];
    }, multiRec("SELECT DOC_ID, DOC_DESC FROM BCS_INS_DOCUMENTS_MST ORDER BY DOC_ID") ?: []);
}

/** A saved file's name as shown (new files: <name>__<random>.<ext>). */
function eppInsFileName(string $path): string
{
    $base = basename($path);
    return preg_replace('/__[0-9a-f]{12}(\.[A-Za-z0-9]+)$/', '$1', $base);
}

/** Every year's documents, newest first (List tab). */
function eppInsDocList(): array
{
    return array_map(fn($r) => [
        'id'       => (string)$r['ID'],
        'fy'       => trim((string)$r['FY']),
        'title'    => eppInsStr($r['DOC_DESC']),
        'fileName' => trim((string)$r['DOC_PATH']) !== '' ? eppInsFileName((string)$r['DOC_PATH']) : '',
        'flag'     => eppInsStr($r['FLAG']),
        'by'       => trim((string)$r['CHG_BY']) . (trim((string)$r['BY_NAME']) !== '' ? ' - ' . eppInsStr($r['BY_NAME']) : ''),
        'on'       => (string)$r['ON_'],
    ], multiRec(
        "SELECT I.ID, I.FY, I.DOC_PATH, I.FLAG, I.CHG_BY, GET_EMP_NAME(I.CHG_BY) AS BY_NAME, TO_CHAR(I.CHG_ON, 'YYYY-MM-DD') AS ON_, M.DOC_DESC
           FROM BCS_INSURANCE I JOIN BCS_INS_DOCUMENTS_MST M ON M.DOC_ID = I.DOC_CODE
          ORDER BY I.ID DESC"
    ) ?: []);
}

/* ---------------- Insurance (letters and mail) ---------------- */

/** The user's sites: [{value, label}]. */
function eppInsSites(string $empCode): array
{
    return array_map(fn($r) => ['value' => trim($r['S']), 'label' => trim($r['S'])], multiRec(
        "SELECT DISTINCT TRIM(SITE_CODE) AS S FROM BCS_USER_SITE WHERE NVL(STATUS, 'A') = 'A' AND TRIM(USER_ID) = :p_emp ORDER BY 1",
        [':p_emp' => $empCode]
    ) ?: []);
}

/** Payroll groups of the site (active employees, or relieved after this month), as the old page. */
function eppInsGroups(string $site): array
{
    return array_map(fn($r) => ['value' => trim($r['V']), 'label' => trim($r['V']) . ' - ' . eppInsStr($r['D'])], multiRec(
        "SELECT DISTINCT E.PROC_GROUP AS V, P.PGRP_DESC AS D
           FROM BCS_EMPLOYEE E JOIN BCS_PAYROLL_GROUPS P ON P.PGRP_CODE = E.PROC_GROUP
          WHERE E.PAY_SITE = :p_site AND (E.STATUS = 'A' OR LAST_DAY(TRUNC(SYSDATE)) <= E.RELIEVE_DATE)
          ORDER BY 1",
        [':p_site' => $site]
    ) ?: []);
}

/** Checks site and group range (stops with field errors); returns the site's company code. */
function eppInsScope(array $in, string $empCode): array
{
    $site = trim((string)($in['site'] ?? ''));
    $from = trim((string)($in['groupFrom'] ?? ''));
    $to = trim((string)($in['groupTo'] ?? ''));
    $errors = [];
    if ($site === '' || !in_array($site, array_column(eppInsSites($empCode), 'value'), true)) {
        $errors['site'] = "Please select the site.";
    } else {
        $groups = array_column(eppInsGroups($site), 'value');
        if (!in_array($from, $groups, true)) {
            $errors['groupFrom'] = "Please select the group.";
        }
        if (!in_array($to, $groups, true)) {
            $errors['groupTo'] = "Please select the group.";
        } elseif (!isset($errors['groupFrom']) && strcmp($from, $to) > 0) {
            $errors['groupTo'] = "Group To must not be before Group From.";
        }
    }
    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }
    $co = trim((string)(multiRec("SELECT TRIM(FIN_ENTITY) AS F FROM BCS_SITE WHERE TRIM(SITE_CODE) = :p_s", [':p_s' => $site])[0]['F'] ?? ''));
    return [$site, $from, $to, $co];
}

/** '26-27' -> '2627' (the old letter file suffix). */
function eppInsFySuffix(string $fy): string
{
    return str_replace('-', '', $fy);
}

/** The letter's saved path ('' when not made): new folder, else the old one. */
function eppInsLetterPath(string $fy, string $emp): string
{
    $name = $emp . '_letter_' . eppInsFySuffix($fy) . '.pdf';
    foreach ([EPP_INS_DIR . "/{$fy}/letters/{$name}", EPP_INS_OLD_DIR . "/{$fy}/individual_letter/{$name}"] as $p) {
        $full = eppUploadFullPath($p);
        if ($full !== '' && is_file($full)) {
            return $p;
        }
    }
    return '';
}

/** The site's insured employees in the range: [{code, name, group, groupName, file, sizeKb, mailed}]. */
function eppInsEmployees(string $fy, string $site, string $from, string $to): array
{
    return array_map(function ($r) use ($fy) {
        $code = trim((string)$r['EMP_CODE']);
        $path = eppInsLetterPath($fy, $code);
        return [
            'code'      => $code,
            'name'      => eppInsStr($r['NM']),
            'group'     => trim((string)$r['PROC_GROUP']),
            'groupName' => eppInsStr($r['PGRP_DESC']),
            'file'      => $path !== '' ? basename($path) : '',
            'sizeKb'    => $path !== '' ? round(filesize(eppUploadFullPath($path)) / 1024, 1) : null,
            'mailed'    => (int)$r['MAILED'] > 0,
            'email'     => trim((string)$r['EMAILID']) !== '',
            'insAmt'    => $r['INS_AMT'] !== null ? (float)$r['INS_AMT'] : null,
            'acciAmt'   => $r['ACCI_AMT'] !== null ? (float)$r['ACCI_AMT'] : null,
            'first'     => eppInsStr($r['EMP_FNAME']),
            'last'      => eppInsStr($r['EMP_LNAME']),
            'emailId'   => trim((string)$r['EMAILID']),
        ];
    }, multiRec(
        "SELECT E.EMP_CODE, E.EMP_FNAME, E.EMP_LNAME, E.EMP_FNAME || ' ' || E.EMP_LNAME AS NM, E.PROC_GROUP, P.PGRP_DESC,
                I.INS_AMT, I.ACCI_AMT, NVL(E.EMAIL_ID_OFF, E.EMAIL_ID_PER) AS EMAILID,
                (SELECT COUNT(1) FROM BCS_INSURANCE_LOG L WHERE L.EMP_CODE = E.EMP_CODE AND L.ACCT_PRD = :p_fy) AS MAILED
           FROM BCS_INSURANCE_EMP I
           JOIN BCS_EMPLOYEE E ON E.EMP_CODE = I.EMP_CODE
           LEFT JOIN BCS_PAYROLL_GROUPS P ON P.PGRP_CODE = E.PROC_GROUP
          WHERE E.STATUS = 'A' AND I.ACCT_PRD = :p_fy AND E.PAY_SITE = :p_site
            AND E.PROC_GROUP BETWEEN :p_from AND :p_to
          ORDER BY E.PROC_GROUP, NM",
        [':p_fy' => $fy, ':p_site' => $site, ':p_from' => $from, ':p_to' => $to]
    ) ?: []);
}

/** The year's letter details (letter.json), or blanks. */
function eppInsLetterGet(string $fy): array
{
    $full = documentRootPath(EPP_INS_DIR . "/{$fy}/letter.json");
    $saved = is_file($full) ? (json_decode((string)file_get_contents($full), true) ?: []) : [];
    $out = [];
    foreach (EPP_INS_LETTER_FIELDS as $f) {
        $out[$f] = is_string($saved[$f] ?? null) ? $saved[$f] : '';
    }
    return $out;
}

/** Keeps the year's letter details. */
function eppInsLetterPut(string $fy, array $letter): void
{
    $full = documentRootPath(eppInsDir($fy) . '/letter.json');
    if (file_put_contents($full, json_encode($letter, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)) === false) {
        throw new RuntimeException("Unable to save the letter details.");
    }
}

/** '2026-07-21' -> '21st July, 2026'. */
function eppInsLongDate(string $iso): string
{
    $d = DateTime::createFromFormat('!Y-m-d', $iso);
    return $d ? $d->format('jS F, Y') : '';
}

/** An image of the year's folder as an <img> tag for mPDF ('' when missing). */
function eppInsImg(string $fy, string $name, string $attrs): string
{
    $p = eppInsYearFile($fy, $name);
    return $p !== '' ? '<img src="' . htmlspecialchars(eppUploadFullPath($p), ENT_QUOTES) . '" ' . $attrs . '>' : '';
}

/** One employee's letter HTML (the old letter's text). */
function eppInsLetterHtml(string $fy, string $co, array $e, array $l): string
{
    $c = EPP_INS_COMPANIES[$co];
    $h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    $period = eppInsLongDate($l['policyFrom']) . ' to ' . eppInsLongDate($l['policyTo']);
    $amt = fn($v) => $v === null ? '' : $h(rtrim(rtrim(number_format((float)$v, 2, '.', ''), '0'), '.'));
    $header = eppInsImg($fy, $c['header'], 'style="max-height:32mm;max-width:170mm"');
    if ($header === '') {
        $header = '<div style="font-size:16pt;font-weight:bold;text-align:right">' . $h($c['name']) . '</div>';
    }
    $sign = eppInsImg($fy, $c['sign'], 'style="height:13mm;width:26mm"');

    return '<style>p{text-align:justify;margin:0 0 8pt 0;line-height:1.35} body{font-family:helvetica;font-size:10pt}</style>'
        . '<div style="text-align:right">' . $header . '</div><br><br>'
        . '<table width="100%"><tr><td align="left">Ref: ' . $h($l['ref' . $co]) . '</td><td align="right">Date: ' . $h(eppInsLongDate($l['letterDate'])) . '</td></tr></table><br>'
        . '<h4 style="text-align:center">Sub: GHI &amp; GPA Insurance for the period ' . $h($period) . '</h4><br>'
        . '<p>Dear ' . $h($e['first']) . '  ' . $h($e['last']) . ',</p><br>'
        . '<p>We are pleased to inform you that the Management has decided to continue with the Group Health Insurance Policy and the Accident Policy for the period '
        . $h($period) . '.<br><br>'
        . 'Based on the database updated on eportal.sdlindia.com by respective employees in response to the Circular dated ' . $h(eppInsLongDate($l['circularDate']))
        . ' &amp; email dated ' . $h(eppInsLongDate($l['emailDate'])) . ', you are covered under the Group Health Insurance (GHI) scheme and Group Personal Accident (GPA) scheme with effect from '
        . $h(eppInsLongDate($l['policyFrom'])) . '. '
        . 'Under this Policy of Group Medical Insurance Policy, you are eligible for Hospitalization expenses upto sum insured amount of Rs.' . $amt($e['insAmt'])
        . '/- and accidental death Claim benefit upto Rs.' . $amt($e['acciAmt']) . '/- from ' . $h($l['insurer']) . '.</p><br>'
        . '<p>You are requested to go through the guidelines of Group Medical Insurance Policy, to understand the policy, procedure and contact details. Please also find your Health Insurance Card.</p><br><br><br>'
        . '<p>Thanking you,</p><p>Yours Faithfully</p><p>For <b>' . $h($c['name']) . '</b></p>'
        . '<p>' . ($sign !== '' ? $sign : '<br><br>') . '</p><p><b>' . $h($c['signatory']) . '</b></p><p>' . $h($c['designation']) . '</p>';
}

/** Checks the letter details (stops with field errors); returns them cleaned. */
function eppInsLetterCheck(array $in, string $co): array
{
    $l = [];
    $errors = [];
    foreach (EPP_INS_LETTER_FIELDS as $f) {
        $l[$f] = mb_substr(trim((string)($in[$f] ?? '')), 0, 100);
    }
    foreach (['letterDate', 'policyFrom', 'policyTo', 'circularDate', 'emailDate'] as $f) {
        $d = DateTime::createFromFormat('!Y-m-d', $l[$f]);
        if (!$d || $d->format('Y-m-d') !== $l[$f]) {
            $errors[$f] = "Please select the date.";
        }
    }
    if (!isset($errors['policyFrom']) && !isset($errors['policyTo']) && $l['policyTo'] <= $l['policyFrom']) {
        $errors['policyTo'] = "Policy To must be after Policy From.";
    }
    if ($l['insurer'] === '') {
        $errors['insurer'] = "Please enter the insurer.";
    }
    if (isset(EPP_INS_COMPANIES[$co]) && $l['ref' . $co] === '') {
        $errors['ref' . $co] = "Please enter the reference number.";
    }
    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }
    return $l;
}

/** The year's common documents for a company's employees: [saved paths]. */
function eppInsCommonFiles(string $fy, string $co): array
{
    $out = [];
    foreach (multiRec("SELECT DOC_PATH FROM BCS_INSURANCE WHERE FY = :p_fy AND DOC_PATH IS NOT NULL ORDER BY ID", [':p_fy' => $fy]) ?: [] as $r) {
        $p = trim((string)$r['DOC_PATH']);
        $prefix = strtoupper(substr(eppInsFileName($p), 0, 3));
        if (isset(EPP_INS_COMPANIES[$prefix]) && $prefix !== $co) {
            continue;
        }
        $out[] = $p;
    }
    return $out;
}
