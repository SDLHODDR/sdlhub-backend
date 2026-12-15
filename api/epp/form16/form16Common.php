<?php
/*
 * EPP > Admin > Transaction > Form 16 Upload - Mail (old form16_upld.php / form16_sv.php).
 *
 * Form 16 PDFs are named from the PAN (<PAN>...pdf) and kept in one folder per financial year:
 * the year before the current accounting year (in 26-27: FY 25-26, folder fy2526).
 *   - Get Data: employees (active, of the chosen payroll groups) or suppliers (with a PAN), with
 *     their Form 16 files and the dates they were mailed;
 *   - Upload: a PDF, or a ZIP of PDFs (extracted), into the year's folder;
 *   - Send Bulk Mail: for each ticked row with files, a mail (old text) with its files, queued in
 *     BCS_MAILBOX_EPP, and logged in form16_flag.json of the folder (as before).
 *
 * Changes to the old page: the year follows the current accounting year (old: fixed fy2526);
 * a ZIP's PDFs only are extracted, by file name; the mail log is kept per year (old: one file
 * of fy2223 for every year; its entries dated in the current accounting year are shown too);
 * the unused "Mail Template" choice is dropped; Send Bulk Mail queues only when
 * EPP_FORM16_MAIL=1 in .env, as the mail sender reads attachments from the old EPP folder.
 * New files are kept under uploads/epp/form16/<folder>; the old folder
 * (reports/tcpdf/temp_file/form16/<folder>) is read too when EPP_OLD_ROOT is set.
 */

require_once __DIR__ . "/../item/itemCommon.php";
require_once __DIR__ . "/../common/eppUpload.php";

const EPP_F16_PROC = 'form16_upld.php';
const EPP_F16_SCREEN = 'Form 16 Upload - Mail';
const EPP_F16_DIR = 'uploads/epp/form16';
const EPP_F16_OLD_DIR = 'reports/tcpdf/temp_file/form16';
const EPP_F16_OLD_LOG = 'reports/tcpdf/temp_file/form16/fy2223/form16_flag.json';
const EPP_F16_CONTACT = 'varsha.chourasia@teamsdl.in'; // queries, as the old mail
const EPP_F16_UPLOAD_TYPES = ['pdf' => ['application/pdf'], 'zip' => ['application/zip', 'application/x-zip-compressed']];

function eppF16Str($v): string
{
    return trim(preg_replace('/\s+/', ' ', html_entity_decode((string)$v, ENT_QUOTES, 'UTF-8')));
}

/** The Form 16 year: ['fy' => '25-26', 'folder' => 'fy2526', 'from' => '2026-04-01' (current year's start)]. */
function eppF16Year(): array
{
    $r = multiRec("SELECT ACCT_PRD FROM BCS_PERIOD WHERE SYSDATE BETWEEN FR_DATE AND TO_DATE AND ROWNUM = 1")[0] ?? [];
    $cur = trim((string)($r['ACCT_PRD'] ?? ''));
    if (!preg_match('/^(\d{2})-(\d{2})$/', $cur, $m)) {
        throw new RuntimeException("No current accounting year in BCS_PERIOD.");
    }
    $a = sprintf('%02d', ((int)$m[1] + 99) % 100);
    return ['fy' => "{$a}-{$m[1]}", 'folder' => "fy{$a}{$m[1]}", 'from' => sprintf('20%s-04-01', $m[1])];
}

/** The year's new folder (relative), made when missing. */
function eppF16Dir(array $y): string
{
    $rel = EPP_F16_DIR . '/' . $y['folder'];
    $full = documentRootPath($rel);
    if (!is_dir($full) && !mkdir($full, 0775, true) && !is_dir($full)) {
        throw new RuntimeException("Unable to create the folder " . $rel);
    }
    return $rel;
}

/** The year's PDFs: [file name => saved path] (a new one wins over an old one of the same name). */
function eppF16Files(array $y): array
{
    $out = [];
    foreach ([EPP_F16_OLD_DIR . '/' . $y['folder'], EPP_F16_DIR . '/' . $y['folder']] as $rel) {
        $full = eppUploadFullPath($rel . '/x.pdf');
        $dir = $full !== '' ? dirname($full) : '';
        if ($dir === '' || !is_dir($dir)) {
            continue;
        }
        foreach (scandir($dir) ?: [] as $f) {
            if (strtolower(pathinfo($f, PATHINFO_EXTENSION)) === 'pdf' && is_file("{$dir}/{$f}")) {
                $out[$f] = "{$rel}/{$f}";
            }
        }
    }
    ksort($out);
    return $out;
}

/** Files of a PAN (names starting with it). */
function eppF16FilesOf(array $files, string $pan): array
{
    if ($pan === '') {
        return [];
    }
    return array_values(array_filter(array_keys($files), fn($f) => strpos($f, $pan) === 0));
}

/** Mail log {PAN: [{id, date, value}]}: the year's, and the old file's entries dated this accounting year. */
function eppF16Log(array $y): array
{
    $log = [];
    $old = eppUploadFullPath(EPP_F16_OLD_LOG);
    if ($old !== '' && is_file($old)) {
        foreach (json_decode((string)file_get_contents($old), true) ?: [] as $pan => $list) {
            foreach ((array)$list as $e) {
                if (is_array($e) && substr((string)($e['date'] ?? ''), 0, 10) >= $y['from']) {
                    $log[$pan][] = $e;
                }
            }
        }
    }
    $new = documentRootPath(EPP_F16_DIR . '/' . $y['folder'] . '/form16_flag.json');
    if (is_file($new)) {
        foreach (json_decode((string)file_get_contents($new), true) ?: [] as $pan => $list) {
            foreach ((array)$list as $e) {
                $log[$pan][] = $e;
            }
        }
    }
    return $log;
}

/** All active employees' payroll groups: [{value, label}]. */
function eppF16Groups(): array
{
    return array_map(fn($r) => ['value' => trim($r['V']), 'label' => trim($r['V']) . ' - ' . eppF16Str($r['D'])], multiRec(
        "SELECT DISTINCT E.PROC_GROUP AS V, P.PGRP_DESC AS D
           FROM BCS_EMPLOYEE E JOIN BCS_PAYROLL_GROUPS P ON P.PGRP_CODE = E.PROC_GROUP
          WHERE E.STATUS = 'A' ORDER BY 1"
    ) ?: []);
}

/** The people: employees of the groups (type 1) or suppliers with a PAN (type 2): [{code, name, pan, site, email}]. */
function eppF16People(string $type, array $groups): array
{
    if ($type === '1') {
        $binds = [];
        foreach (array_values($groups) as $i => $g) {
            $binds[":p_g{$i}"] = $g;
        }
        $rows = multiRec(
            "SELECT TRIM(EMP_CODE) AS CODE, EMP_FNAME || ' ' || EMP_MNAME || ' ' || EMP_LNAME AS NAME, TRIM(IT_NO) AS PAN,
                    TRIM(PAY_SITE) AS SITE, TRIM(EMAIL_ID_OFF) AS EMAIL
               FROM BCS_EMPLOYEE
              WHERE STATUS = 'A' AND PROC_GROUP IN (" . implode(', ', array_keys($binds)) . ")
              ORDER BY PAY_SITE, PROC_GROUP, EMP_CODE",
            $binds
        ) ?: [];
    } else {
        $rows = multiRec(
            "SELECT DISTINCT TRIM(S.SUPP_CODE) AS CODE, SUPP.SUPP_NAME AS NAME, TRIM(SUPP.PAN_NO) AS PAN, TRIM(S.SITE_CODE) AS SITE,
                    TRIM(SUPP.EMAIL_ADDR) AS EMAIL
               FROM BCS_SITE_SUPPLIER S JOIN BCS_SUPPLIER SUPP ON SUPP.SUPP_CODE = S.SUPP_CODE
              WHERE SUPP.PAN_NO IS NOT NULL
              ORDER BY 1, 4"
        ) ?: [];
    }
    return array_map(fn($r) => [
        'code' => (string)$r['CODE'], 'name' => eppF16Str($r['NAME']), 'pan' => strtoupper((string)$r['PAN']),
        'site' => (string)$r['SITE'], 'email' => (string)($r['EMAIL'] ?? ''),
    ], $rows);
}

/** The list rows: people with their files and mail dates (the e-mail itself isn't sent to the page). */
function eppF16Rows(array $y, string $type, array $groups): array
{
    $files = eppF16Files($y);
    $log = eppF16Log($y);
    return array_map(fn($p) => [
        'key'    => $p['code'] . '|' . $p['site'],
        'code'   => $p['code'],
        'name'   => $p['name'],
        'site'   => $p['site'],
        'files'  => eppF16FilesOf($files, $p['pan']),
        'mailed' => array_values(array_map(fn($e) => (string)($e['date'] ?? ''), $p['pan'] !== '' ? ($log[$p['pan']] ?? []) : [])),
        'email'  => $p['email'] !== '',
    ], eppF16People($type, $groups));
}

/** Checks the type and groups (stops with field errors). */
function eppF16Scope(array $in): array
{
    $type = trim((string)($in['type'] ?? ''));
    $groups = $in['groups'] ?? [];
    if (is_string($groups)) {
        $groups = $groups === '' ? [] : explode(',', $groups);
    }
    $groups = array_values(array_unique(array_filter(array_map('trim', (array)$groups), fn($g) => $g !== '')));
    $errors = [];
    if (!in_array($type, ['1', '2'], true)) {
        $errors['type'] = "Please select the user type.";
    } elseif ($type === '1') {
        $valid = array_column(eppF16Groups(), 'value');
        if (!$groups) {
            $errors['groups'] = "Please select the process groups.";
        } elseif (array_diff($groups, $valid)) {
            $errors['groups'] = "Please select valid process groups.";
        }
    }
    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }
    return [$type, $type === '1' ? $groups : []];
}
