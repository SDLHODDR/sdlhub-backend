<?php
/*
 * EPP > Admin > File Label > File-Associate Transfer (old file_transfer.php / file_label_sv.php
 * saveFileTrans): puts closed associate files into another associate file (the one they are now
 * kept in). Each one moved gets a BCS_FILE_TRANSFER row (FILE_ID_FROM / FILE_SEQ_FROM ->
 * FILE_ID_TO / FILE_SEQ_TO) and is no longer offered; File Label shows it as "Transferred To".
 *
 * - Access: users whose EPP profiles have the screen (BCS_SUBMENU.PROC file_transfer.php).
 * - Only associate files the user holds now (BCS_FILE_OWNER row without TO_DATE).
 * - Move into: an authorized associate file (Open / Closed) of the chosen file.
 * - Can be moved: closed associate files of the site (status C / O with a close date) the user
 *   holds, not moved before, other than the one moved into.
 * - Not carried over from the old page: it took the user's latest holder row even after the file
 *   was passed on to someone else, and offered new / pending associate files to move into.
 */

require_once __DIR__ . "/fileLabelCommon.php";

const EPP_FTR_PROC = 'file_transfer.php';

eppItemAccess($empCode, EPP_FTR_PROC, 'File-Associate Transfer', null, true);

/** Held now by the user (alias O on BCS_FILE_OWNER, D on BCS_FILE_DET). Bind :p_emp. */
const EPP_FTR_HELD = "EXISTS (SELECT 1 FROM BCS_FILE_OWNER O
                              WHERE O.DET_ID = D.ID AND O.EMP_CODE = :p_emp AND O.TO_DATE IS NULL)";

/** The user's sites that have associate files they hold: [{value, label}]. */
function eppFtrSites(string $empCode): array
{
    $held = array_column(multiRec(
        "SELECT DISTINCT F.SITE_CODE FROM BCS_FILE_LABEL F JOIN BCS_FILE_DET D ON D.FILE_ID = F.ID
          WHERE " . EPP_FTR_HELD,
        [':p_emp' => $empCode]
    ) ?: [], 'SITE_CODE');
    $held = array_map('trim', $held);
    return array_values(array_filter(eppFlbSites($empCode), fn($s) => in_array($s['value'], $held, true)));
}

/** Files of the site with an authorized associate file the user holds: [{value, label}]. */
function eppFtrFiles(string $empCode, string $site): array
{
    return array_map(fn($r) => [
        'value' => (string)$r['ID'],
        'label' => 'File No ' . $r['FILE_NO'] . ' - ' . trim((string)$r['FILE_NAME']),
    ], multiRec(
        "SELECT F.ID, F.FILE_NO, F.FILE_NAME FROM BCS_FILE_LABEL F
          WHERE F.SITE_CODE = :p_site AND F.STATUS <> 'D'
            AND EXISTS (SELECT 1 FROM BCS_FILE_DET D WHERE D.FILE_ID = F.ID AND D.STATUS IN ('O', 'C') AND " . EPP_FTR_HELD . ")
          ORDER BY F.FILE_NO",
        [':p_site' => $site, ':p_emp' => $empCode]
    ) ?: []);
}

/** Associate files of a file to move into: [{value, label}] (value = BCS_FILE_DET.ID). */
function eppFtrTargets(string $empCode, string $fileId): array
{
    if (!ctype_digit($fileId)) {
        return [];
    }
    return array_map(fn($r) => [
        'value' => (string)$r['ID'],
        'label' => $r['FILE_NO'] . '/' . $r['FILE_SEQ'] . ($r['STATUS'] === 'C' ? ' (closed)' : ''),
    ], multiRec(
        "SELECT D.ID, F.FILE_NO, D.FILE_SEQ, D.STATUS FROM BCS_FILE_DET D JOIN BCS_FILE_LABEL F ON F.ID = D.FILE_ID
          WHERE D.FILE_ID = TO_NUMBER(:p_fid) AND D.STATUS IN ('O', 'C') AND " . EPP_FTR_HELD . "
          ORDER BY D.FILE_SEQ",
        [':p_fid' => $fileId, ':p_emp' => $empCode]
    ) ?: []);
}

/** Closed associate files of the site that can be moved into $targetId: rows for the table. */
function eppFtrRows(string $empCode, string $site, string $targetId): array
{
    return array_map(fn($r) => [
        'id'        => (string)$r['ID'],
        'fileName'  => trim((string)$r['FILE_NAME']),
        'fileNo'    => $r['FILE_NO'] . '/' . $r['FILE_SEQ'],
        'openDate'  => (string)($r['FR'] ?? ''),
        'closeDate' => (string)($r['TOD'] ?? ''),
        'retDate'   => (string)($r['RET'] ?? ''),
        'binNo'     => trim((string)($r['BIN_NO'] ?? '')),
        'empCode'   => trim((string)$r['EMP_CODE']),
        'empName'   => trim((string)($r['EMP_NAME'] ?? '')),
    ], multiRec(
        "SELECT D.ID, F.FILE_NAME, F.FILE_NO, D.FILE_SEQ, TO_CHAR(D.FROM_DATE, 'YYYY-MM-DD') AS FR,
                TO_CHAR(D.TO_DATE, 'YYYY-MM-DD') AS TOD, TO_CHAR(D.RET_DATE, 'YYYY-MM-DD') AS RET, O.BIN_NO, O.EMP_CODE,
                (SELECT MAX(TRIM(E.EMP_FNAME || ' ' || E.EMP_LNAME)) FROM BCS_EMPLOYEE E WHERE E.EMP_CODE = O.EMP_CODE) AS EMP_NAME
           FROM BCS_FILE_DET D
           JOIN BCS_FILE_LABEL F ON F.ID = D.FILE_ID AND F.SITE_CODE = :p_site AND F.STATUS <> 'D'
           JOIN BCS_FILE_OWNER O ON O.DET_ID = D.ID AND O.EMP_CODE = :p_emp AND O.TO_DATE IS NULL
          WHERE D.TO_DATE IS NOT NULL AND D.STATUS IN ('C', 'O')
            AND D.ID <> TO_NUMBER(:p_target)
            AND NOT EXISTS (SELECT 1 FROM BCS_FILE_TRANSFER T WHERE T.FILE_ID_FROM = D.FILE_ID AND T.FILE_SEQ_FROM = D.FILE_SEQ)
          ORDER BY F.FILE_NO, D.FILE_SEQ",
        [':p_site' => $site, ':p_emp' => $empCode, ':p_target' => $targetId]
    ) ?: []);
}

/** Everything the page shows for the picks (each pick kept only when still valid). */
function eppFtrData(string $empCode, string $site, string $file, string $det): array
{
    $sites = eppFtrSites($empCode);
    $site = eppFlbPick($site, $sites)
        ?: eppFlbPick((string)($_SESSION['epp_context']['site'] ?? ''), $sites)
        ?: (string)($sites[0]['value'] ?? '');
    $files = $site !== '' ? eppFtrFiles($empCode, $site) : [];
    $file = eppFlbPick($file, $files);
    $targets = $file !== '' ? eppFtrTargets($empCode, $file) : [];
    $det = eppFlbPick($det, $targets);
    return [
        'sites'   => $sites,
        'site'    => $site,
        'files'   => $files,
        'file'    => $file,
        'targets' => $targets,
        'det'     => $det,
        'rows'    => $det !== '' ? eppFtrRows($empCode, $site, $det) : [],
    ];
}
