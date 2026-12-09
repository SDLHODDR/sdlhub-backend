<?php
/*
 * EPP > Admin > File Label > File-Bin Transfer (old file_label_close.php "Close File" /
 * file_label_sv.php saveBinCloseFile): puts closed associate files that are not in a bin yet
 * into a storage bin.
 *
 * - Access: users whose EPP profiles have the screen (BCS_SUBMENU.PROC file_label_close.php).
 * - Listed: the site's closed associate files (status C / O with a close date) whose current holder
 *   row (no TO_DATE) has no bin, not moved into another associate file; optionally of one
 *   department / holder.
 * - Bins: the site's open bins ("<site>/...", no close date or a later one), by bin number; the
 *   default is the first never-used one, as the old page (which offered only that bin).
 * - Saving sets BIN_NO on the holder rows (as before).
 * - Not carried over from the old page: the department list came from the site's employees (not
 *   the files), the empty department matched nothing, and a site code was assumed to be 5 letters.
 */

require_once __DIR__ . "/fileLabelCommon.php";

const EPP_FCL_PROC = 'file_label_close.php';
const EPP_FCL_MAX = 1000;

eppItemAccess($empCode, EPP_FCL_PROC, 'File-Bin Transfer', null, true);

/** Holder rows waiting for a bin (O, D, F). Bind :p_site. */
const EPP_FCL_WAITING = "FROM BCS_FILE_OWNER O
       JOIN BCS_FILE_DET D ON D.ID = O.DET_ID AND D.STATUS IN ('C', 'O') AND D.TO_DATE IS NOT NULL
       JOIN BCS_FILE_LABEL F ON F.ID = D.FILE_ID AND F.SITE_CODE = :p_site AND F.STATUS <> 'D'
      WHERE O.TO_DATE IS NULL AND O.BIN_NO IS NULL
        AND NOT EXISTS (SELECT 1 FROM BCS_FILE_TRANSFER T WHERE T.FILE_ID_FROM = D.FILE_ID AND T.FILE_SEQ_FROM = D.FILE_SEQ)";

const EPP_FCL_EMP_NAME = "(SELECT TRIM(E.EMP_FNAME || ' ' || E.EMP_LNAME) FROM BCS_EMPLOYEE E WHERE E.EMP_CODE = %s AND ROWNUM = 1)";

/** The user's sites that have files: [{value, label}]. */
function eppFclSites(string $empCode): array
{
    $withFiles = array_map('trim', array_column(multiRec("SELECT DISTINCT SITE_CODE FROM BCS_FILE_LABEL") ?: [], 'SITE_CODE'));
    return array_values(array_filter(eppFlbSites($empCode), fn($s) => in_array($s['value'], $withFiles, true)));
}

/** Departments with files waiting at the site: [{value, label, count}]. */
function eppFclDepts(string $site): array
{
    return array_map(fn($r) => [
        'value' => trim((string)$r['DEPT_CODE']),
        'label' => trim((string)($r['DEPT_DESC'] ?: $r['DEPT_CODE'])),
        'count' => (int)$r['N'],
    ], multiRec(
        "SELECT G.DEPT_CODE, G.N, (SELECT MAX(H.DEPT_DESC) FROM HRMSLIVE.HR_DEPARTMENT H WHERE H.DEPT_CODE = G.DEPT_CODE) AS DEPT_DESC
           FROM (SELECT F.DEPT_CODE, COUNT(*) AS N " . EPP_FCL_WAITING . " GROUP BY F.DEPT_CODE) G
          ORDER BY DEPT_DESC",
        [':p_site' => $site]
    ) ?: []);
}

/** Holders of files waiting at the site (and department): [{value, label, count}]. */
function eppFclEmps(string $site, string $dept): array
{
    return array_map(fn($r) => [
        'value' => trim((string)$r['EMP_CODE']),
        'label' => trim($r['EMP_CODE'] . ' - ' . (string)($r['NAME'] ?? '')),
        'count' => (int)$r['N'],
    ], multiRec(
        "SELECT G.EMP_CODE, G.N, " . sprintf(EPP_FCL_EMP_NAME, 'G.EMP_CODE') . " AS NAME
           FROM (SELECT O.EMP_CODE, COUNT(*) AS N " . EPP_FCL_WAITING . "
                    AND (:p_dept IS NULL OR F.DEPT_CODE = :p_dept)
                  GROUP BY O.EMP_CODE) G
          ORDER BY G.EMP_CODE",
        [':p_site' => $site, ':p_dept' => $dept === '' ? null : $dept]
    ) ?: []);
}

/** The site's open bins by number: [{value, label, used, now}] (used = ever held a file, now = files in it). */
function eppFclBins(string $site): array
{
    return array_map(function ($r) {
        $now = (int)$r['NOW_N'];
        $used = (int)$r['EVER_N'] > 0;
        return [
            'value' => (string)$r['BIN_DESC'],
            'label' => $r['BIN_DESC'] . ($used ? " ({$now} file(s))" : ' (empty)'),
            'used'  => $used,
        ];
    }, multiRec(
        "SELECT B.BIN_DESC,
                (SELECT COUNT(*) FROM BCS_FILE_OWNER O WHERE O.BIN_NO = B.BIN_DESC AND O.TO_DATE IS NULL) AS NOW_N,
                (SELECT COUNT(*) FROM BCS_FILE_OWNER O WHERE O.BIN_NO = B.BIN_DESC) AS EVER_N
           FROM (SELECT DISTINCT BIN_DESC FROM BCS_FILE_BIN
                  WHERE BIN_DESC LIKE :p_site || '/%' AND (CLOSE_DATE IS NULL OR CLOSE_DATE > SYSDATE)) B
          ORDER BY TO_NUMBER(REGEXP_SUBSTR(B.BIN_DESC, '[0-9]+$')) NULLS LAST, B.BIN_DESC",
        [':p_site' => $site]
    ) ?: []);
}

/** Files waiting for a bin: [{id (holder row), fileNo, fileName, openDate, closeDate, retDate, empCode, empName, remarks}]. */
function eppFclRows(string $site, string $dept, string $emp): array
{
    return array_map(fn($r) => [
        'id'        => (string)$r['ID'],
        'fileNo'    => $r['FILE_NO'] . '/' . $r['FILE_SEQ'],
        'fileName'  => trim((string)$r['FILE_NAME']),
        'openDate'  => (string)($r['FR'] ?? ''),
        'closeDate' => (string)($r['TOD'] ?? ''),
        'retDate'   => (string)($r['RET'] ?? ''),
        'empCode'   => trim((string)$r['EMP_CODE']),
        'empName'   => trim((string)($r['NAME'] ?? '')),
        'remarks'   => trim((string)($r['REMARKS'] ?? '')),
    ], multiRec(
        "SELECT O.ID, F.FILE_NO, D.FILE_SEQ, F.FILE_NAME, O.EMP_CODE, D.REMARKS,
                TO_CHAR(D.FROM_DATE, 'YYYY-MM-DD') AS FR, TO_CHAR(D.TO_DATE, 'YYYY-MM-DD') AS TOD,
                TO_CHAR(D.RET_DATE, 'YYYY-MM-DD') AS RET, " . sprintf(EPP_FCL_EMP_NAME, 'O.EMP_CODE') . " AS NAME
         " . EPP_FCL_WAITING . "
            AND (:p_dept IS NULL OR F.DEPT_CODE = :p_dept)
            AND (:p_emp IS NULL OR O.EMP_CODE = :p_emp)
          ORDER BY F.FILE_NO, D.FILE_SEQ",
        [':p_site' => $site, ':p_dept' => $dept === '' ? null : $dept, ':p_emp' => $emp === '' ? null : $emp]
    ) ?: []);
}

/** Everything the page shows for the picks (each kept only when still valid). */
function eppFclData(string $empCode, string $site, string $dept, string $emp): array
{
    $sites = eppFclSites($empCode);
    $site = eppFlbPick($site, $sites)
        ?: eppFlbPick((string)($_SESSION['epp_context']['site'] ?? ''), $sites)
        ?: (string)($sites[0]['value'] ?? '');
    $depts = $site !== '' ? eppFclDepts($site) : [];
    $dept = eppFlbPick($dept, $depts);
    $emps = $site !== '' ? eppFclEmps($site, $dept) : [];
    $emp = eppFlbPick($emp, $emps);
    $bins = $site !== '' ? eppFclBins($site) : [];
    $firstEmpty = array_values(array_filter($bins, fn($b) => !$b['used']))[0]['value'] ?? '';
    return [
        'sites'      => $sites,
        'site'       => $site,
        'depts'      => $depts,
        'dept'       => $dept,
        'emps'       => $emps,
        'emp'        => $emp,
        'bins'       => array_map(fn($b) => ['value' => $b['value'], 'label' => $b['label']], $bins),
        'defaultBin' => $firstEmpty,
        'rows'       => $site !== '' ? eppFclRows($site, $dept, $emp) : [],
    ];
}
