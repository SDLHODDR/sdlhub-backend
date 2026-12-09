<?php
/*
 * EPP > Admin > File Label > Discard - Empty File (old file_bin_discard.php / file_label_sv.php
 * emptyFileData, saveFileDiscard): marks a holder's associate files Empty (STATUS E), or Discards
 * them (STATUS X, with a BCS_FILE_BIN_DISCARD row of the bin they were in).
 *
 * - Access: users whose EPP profiles have the screen (BCS_SUBMENU.PROC file_bin_discard.php).
 * - The EPP site's Open / Closed associate files the owner holds now (holder row without TO_DATE):
 *     file       not in a bin
 *     bin        in a bin (ticking one ticks the whole bin on the page, as before)
 *     retention  retention date passed (in a bin or not)
 * - Not carried over from the old page: "File Owner" listed everyone who ever held a file at the
 *   site (now: who holds one now, with how many).
 */

require_once __DIR__ . "/fileLabelCommon.php";

const EPP_FDS_PROC = 'file_bin_discard.php';
const EPP_FDS_TYPES = ['file', 'bin', 'retention'];
const EPP_FDS_MAX = 1000;

eppItemAccess($empCode, EPP_FDS_PROC, 'Discard - Empty File', null, true);

/** The EPP site; stops when not chosen. */
function eppFdsSite(): string
{
    $site = (string)($_SESSION['epp_context']['site'] ?? '');
    if ($site === '') {
        apiResponse(false, "Please choose your EPP year and site first.", null, 400);
    }
    return $site;
}

/** Current holder rows of the site's Open / Closed associate files (O, D, F). Bind :p_site. */
const EPP_FDS_HELD = "FROM BCS_FILE_OWNER O
       JOIN BCS_FILE_DET D ON D.ID = O.DET_ID AND D.STATUS IN ('C', 'O')
       JOIN BCS_FILE_LABEL F ON F.ID = D.FILE_ID AND F.SITE_CODE = :p_site AND F.STATUS <> 'D'
      WHERE O.TO_DATE IS NULL";

/** Extra condition per type. */
function eppFdsTypeSql(string $type): string
{
    return [
        'file'      => " AND O.BIN_NO IS NULL",
        'bin'       => " AND O.BIN_NO IS NOT NULL",
        'retention' => " AND D.RET_DATE < TRUNC(SYSDATE)",
    ][$type] ?? " AND 1 = 0";
}

/** Holders of the site's associate files now: [{value, label, count}]. */
function eppFdsOwners(string $site): array
{
    return array_map(fn($r) => [
        'value' => trim((string)$r['EMP_CODE']),
        'label' => trim(preg_replace('/\s+/', ' ', $r['EMP_CODE'] . ' - ' . (string)($r['NAME'] ?? ''))),
        'count' => (int)$r['N'],
    ], multiRec(
        "SELECT G.EMP_CODE, G.N,
                (SELECT TRIM(E.EMP_FNAME || ' ' || E.EMP_MNAME || ' ' || E.EMP_LNAME) FROM BCS_EMPLOYEE E
                  WHERE E.EMP_CODE = G.EMP_CODE AND ROWNUM = 1) AS NAME
           FROM (SELECT O.EMP_CODE, COUNT(*) AS N " . EPP_FDS_HELD . " GROUP BY O.EMP_CODE) G
          ORDER BY G.EMP_CODE",
        [':p_site' => $site]
    ) ?: []);
}

/** The owner's associate files of a type: [{id (det), binNo, fileName, fileNo, openDate, closeDate, retDate, empName}]. */
function eppFdsRows(string $site, string $type, string $emp): array
{
    return array_map(fn($r) => [
        'id'        => (string)$r['ID'],
        'binNo'     => trim((string)($r['BIN_NO'] ?? '')),
        'fileName'  => trim((string)$r['FILE_NAME']),
        'fileNo'    => $r['FILE_NO'] . '/' . $r['FILE_SEQ'],
        'openDate'  => (string)($r['FR'] ?? ''),
        'closeDate' => (string)($r['TOD'] ?? ''),
        'retDate'   => (string)($r['RET'] ?? ''),
        'empName'   => trim((string)($r['NAME'] ?? '')),
    ], multiRec(
        "SELECT D.ID, O.BIN_NO, F.FILE_NAME, F.FILE_NO, D.FILE_SEQ,
                TO_CHAR(D.FROM_DATE, 'YYYY-MM-DD') AS FR, TO_CHAR(D.TO_DATE, 'YYYY-MM-DD') AS TOD,
                TO_CHAR(D.RET_DATE, 'YYYY-MM-DD') AS RET,
                (SELECT TRIM(E.EMP_FNAME || ' ' || E.EMP_LNAME) FROM BCS_EMPLOYEE E WHERE E.EMP_CODE = O.EMP_CODE AND ROWNUM = 1) AS NAME
         " . EPP_FDS_HELD . eppFdsTypeSql($type) . " AND O.EMP_CODE = :p_emp
          ORDER BY " . ($type === 'bin' ? "TO_NUMBER(REGEXP_SUBSTR(O.BIN_NO, '[0-9]+$')) NULLS LAST, O.BIN_NO, " : "") . "F.FILE_NO, D.FILE_SEQ",
        [':p_site' => $site, ':p_emp' => $emp]
    ) ?: []);
}

/** What the page shows for the picks. */
function eppFdsData(string $site, string $type, string $emp): array
{
    $owners = eppFdsOwners($site);
    $type = in_array($type, EPP_FDS_TYPES, true) ? $type : '';
    $emp = eppFlbPick($emp, $owners);
    return [
        'site'   => $site,
        'owners' => $owners,
        'type'   => $type,
        'emp'    => $emp,
        'rows'   => $type !== '' && $emp !== '' ? eppFdsRows($site, $type, $emp) : [],
    ];
}
