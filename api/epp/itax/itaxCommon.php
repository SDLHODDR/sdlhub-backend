<?php
/*
 * EPP > Admin > Transaction > Income Tax Other Heads and Income Tax Verify
 * (old itax_heads_edit.php / itax_heads_sv.php, it_verify.php / it_verify_sv.php).
 *
 * Other Heads (BCS_ITAX_HEADS with a TYPE): the extra allowance / deduction heads employees can
 * declare on the e-portal IT return. Add one (type, description) and see the list.
 *
 * Verify (BCS_ITAX_EMP_REGIME of a financial year): the employees of the user's pay sites who
 * chose a tax regime for the year (active, or relieved in the year), with the regime, gross
 * salary (BCS_ALLW_DEDN_ITAX, positive amounts), the e-portal IT summary, the attached proofs
 * (deductions, landlord PAN, rent agreement), and the remarks. Send Remarks saves the remarks
 * (ACTIONED_BY = the user); Verify sets STATUS 'A', after which both are closed.
 *
 * Changes to the old pages: the year is chosen (default: the current accounting year) instead
 * of fixed 24-25; a head can't be added twice; every exemption row's proofs are listed (the old
 * page showed only the last row's).
 */

require_once __DIR__ . "/../item/itemCommon.php";

const EPP_ITH_PROC = 'itax_heads_edit.php';
const EPP_ITH_SCREEN = 'Income Tax Other Heads';
const EPP_ITV_PROC = 'it_verify.php';
const EPP_ITV_SCREEN = 'Income Tax Verify';
const EPP_ITH_TYPES = ['A' => 'Allowances', 'D' => 'Deductions'];
// The e-portal (old "myspace") the employees' proofs and IT summary are on, as the old page.
const EPP_ITV_DOC_URL = 'http://eportal.sdlindia.com/myspace/assets/img/incometax/';
const EPP_ITV_SUMMARY_URL = 'https://eportal.sdlindia.com/myspace/it_summary.php';

function eppItStr($v): string
{
    return trim(html_entity_decode((string)$v, ENT_QUOTES, 'UTF-8'));
}

/** Other heads: [{id, description, type, typeName}], as the old list (newest first). */
function eppIthList(): array
{
    return array_map(fn($r) => [
        'id'          => (string)$r['ITAX_ID'],
        'description' => eppItStr($r['ITAX_DESC']),
        'type'        => trim((string)$r['TYPE']),
        'typeName'    => EPP_ITH_TYPES[trim((string)$r['TYPE'])] ?? trim((string)$r['TYPE']),
    ], multiRec("SELECT ITAX_ID, ITAX_DESC, TYPE FROM BCS_ITAX_HEADS WHERE TYPE IS NOT NULL ORDER BY TYPE DESC, ITAX_ID DESC") ?: []);
}

/** The current accounting year ('26-27'), from BCS_PERIOD. */
function eppItCurrentFy(): string
{
    return trim((string)(multiRec("SELECT ACCT_PRD FROM BCS_PERIOD WHERE SYSDATE BETWEEN FR_DATE AND TO_DATE AND ROWNUM = 1")[0]['ACCT_PRD'] ?? ''));
}

/** Years with regime choices, newest first: ['26-27', ...]. */
function eppItvYears(): array
{
    return array_map(fn($r) => trim((string)$r['FY']), multiRec(
        "SELECT DISTINCT TRIM(FY) AS FY FROM BCS_ITAX_EMP_REGIME WHERE REGEXP_LIKE(TRIM(FY), '^[0-9]{2}-[0-9]{2}$') ORDER BY 1 DESC"
    ) ?: []);
}

/** '26-27' -> ['2026-04-01', '2027-03-31']. */
function eppItFyDates(string $fy): array
{
    $y = 2000 + (int)substr($fy, 0, 2);
    return [sprintf('%04d-04-01', $y), sprintf('%04d-03-31', $y + 1)];
}

/** File names of a comma list (blanks and repeats dropped). */
function eppItFiles(string $list): array
{
    return array_values(array_filter(array_map('trim', explode(',', $list)), fn($f) => $f !== ''));
}

/** The year's employees to verify (see the header). */
function eppItvRows(string $fy, string $empCode, string $onlyEmp = ''): array
{
    [$from, $to] = eppItFyDates($fy);
    // The year's employees of the user's pay sites (one, with $onlyEmp).
    $list = "SELECT E.ID, E.EMP_CODE FROM BCS_EMPLOYEE E
              WHERE E.ID IN (SELECT EMP_ID FROM BCS_ITAX_EMP_REGIME WHERE TRIM(FY) = :p_fy)
                AND (E.STATUS = 'A' OR E.RELIEVE_DATE BETWEEN TO_DATE(:p_from, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD'))
                AND TRIM(E.PAY_SITE) IN (SELECT TRIM(SITE_CODE) FROM BCS_USER_SITE WHERE TRIM(USER_ID) = :p_user)"
        . ($onlyEmp !== '' ? " AND TRIM(E.EMP_CODE) = :p_only" : '');
    $b = [':p_fy' => $fy, ':p_user' => $empCode, ':p_from' => $from, ':p_to' => $to] + ($onlyEmp !== '' ? [':p_only' => $onlyEmp] : []);
    $emps = multiRec(
        "SELECT E.ID, TRIM(E.EMP_CODE) AS EMP_CODE, TRIM(E.EMP_FNAME) AS FN, TRIM(E.EMP_LNAME) AS LN, TRIM(E.PAY_SITE) AS SITE,
                R.REGIME, R.STATUS, R.REMARKS
           FROM BCS_EMPLOYEE E
           JOIN (SELECT EMP_ID, MAX(REGIME) AS REGIME, MAX(STATUS) AS STATUS, MAX(REMARKS) AS REMARKS
                   FROM BCS_ITAX_EMP_REGIME WHERE TRIM(FY) = :p_fy GROUP BY EMP_ID) R ON R.EMP_ID = E.ID
          WHERE E.ID IN (SELECT ID FROM ({$list}))
          ORDER BY E.PAY_SITE, E.PROC_GROUP, E.DEPT_CODE, E.EMP_CODE",
        $b
    ) ?: [];
    if (!$emps) {
        return [];
    }
    $gross = [];
    foreach (multiRec(
        "SELECT TRIM(EMP_CODE) AS C, SUM(AMOUNT) AS A FROM BCS_ALLW_DEDN_ITAX
          WHERE FIN_YEAR = :p_fy AND AMOUNT > 0 AND EMP_CODE IN (SELECT EMP_CODE FROM ({$list}))
          GROUP BY TRIM(EMP_CODE)",
        $b
    ) ?: [] as $r) {
        $gross[$r['C']] = (float)$r['A'];
    }
    $files = [];
    foreach (multiRec(
        "SELECT EMP_ID, ATTACHMENTS AS F FROM BCS_ITAX_DEDUCTIONS
          WHERE TRIM(FY) = :p_fy AND ATTACHMENTS IS NOT NULL AND EMP_ID IN (SELECT ID FROM ({$list}))",
        $b
    ) ?: [] as $r) {
        foreach (eppItFiles((string)$r['F']) as $f) {
            $files[(string)$r['EMP_ID']][] = $f;
        }
    }
    foreach (multiRec(
        "SELECT EMP_ID, LANDLORD_PAN_ATTACH AS P, AGREEMENT_ATTACH AS G FROM BCS_ITAX_EXEMPTION
          WHERE TRIM(FY) = :p_fy AND EMP_ID IN (SELECT ID FROM ({$list})) ORDER BY ID",
        $b
    ) ?: [] as $r) {
        foreach (array_merge(eppItFiles((string)$r['P']), eppItFiles((string)$r['G'])) as $f) {
            $files[(string)$r['EMP_ID']][] = $f;
        }
    }

    return array_map(function ($e) use ($gross, $files) {
        $name = trim($e['FN'] . ' ' . $e['LN']);
        $code = $e['EMP_CODE'];
        return [
            'code'       => $code,
            'name'       => eppItStr($name),
            'site'       => $e['SITE'],
            'regime'     => ['O' => 'Old', 'N' => 'New'][trim((string)$e['REGIME'])] ?? 'NA',
            'gross'      => isset($gross[$code]) ? $gross[$code] : null,
            'summaryUrl' => EPP_ITV_SUMMARY_URL . '?' . http_build_query([
                'epp' => 'true', 'epp_empcode' => $code, 'epp_empid' => (string)$e['ID'], 'epp_empname' => $name,
                'directurl2' => 1, 'pdfsummary' => 'true',
            ]),
            'files'      => array_map(fn($f) => ['name' => $f, 'url' => EPP_ITV_DOC_URL . rawurlencode($f)], array_values(array_unique($files[(string)$e['ID']] ?? []))),
            'remarks'    => eppItStr($e['REMARKS'] ?? ''),
            'verified'   => trim((string)$e['STATUS']) === 'A',
        ];
    }, $emps);
}
