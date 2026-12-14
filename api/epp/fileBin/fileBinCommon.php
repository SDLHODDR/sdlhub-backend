<?php
/*
 * EPP > Admin > Transaction > Bin-Bin Transfer (old file_bin_transfer.php / file_label_sv.php
 * saveBinTrans): moves file volumes from one storage bin to another.
 *
 *   BCS_FILE_LABEL  a file (FILE_NO, FILE_NAME, SITE_CODE)
 *   BCS_FILE_DET    its volumes (FILE_SEQ, FROM_DATE open, TO_DATE close, RET_DATE retention,
 *                   STATUS: O open / C closed / ...)
 *   BCS_FILE_OWNER  who holds a volume and in which bin (EMP_CODE, BIN_NO, FROM_DATE, TO_DATE);
 *                   the current row has no TO_DATE. ID from trigger BI_BCS_FILE_OWNER.
 *   BCS_FILE_BIN    the bins (BIN_DESC, e.g. "SDLHO/BIN NO 21")
 *
 * - Access: users whose EPP profiles have the screen (BCS_SUBMENU.PROC file_bin_transfer.php,
 *   or file_bin_remove.php for Remove BIN File).
 * - Volumes of the EPP site's files that are open or closed (STATUS O / C), as the old page;
 *   only where they are now (the old page also listed bins they had left).
 */

require_once __DIR__ . "/../item/itemCommon.php";

// The screen whose menu access is checked: Bin-Bin Transfer by default; Remove BIN File
// (getFileBinRemove.php / saveFileBinRemove.php) defines its own before including this file.
if (!defined('EPP_FBN_PROC')) {
    define('EPP_FBN_PROC', 'file_bin_transfer.php');
    define('EPP_FBN_SCREEN', 'Bin-Bin Transfer');
}

eppItemAccess($empCode, EPP_FBN_PROC, EPP_FBN_SCREEN, null, true);

/** The EPP site; stops when not chosen. */
function eppFbnSite(): string
{
    $site = (string)($_SESSION['epp_context']['site'] ?? '');
    if ($site === '') {
        apiResponse(false, "Please choose your EPP year and site first.", null, 400);
    }
    return $site;
}

/** Current rows of the site's open / closed volumes (O = BCS_FILE_OWNER, D, F). Bind :p_site. */
const EPP_FBN_CURRENT = "FROM BCS_FILE_OWNER O
       JOIN BCS_FILE_DET D ON D.ID = O.DET_ID AND D.STATUS IN ('C', 'O')
       JOIN BCS_FILE_LABEL F ON F.ID = D.FILE_ID AND F.SITE_CODE = :p_site
      WHERE O.TO_DATE IS NULL AND O.BIN_NO IS NOT NULL";

/** Bins holding the site's volumes now, with how many: [{value, label, count}]. */
function eppFbnFromBins(string $site): array
{
    return array_map(fn($r) => [
        'value' => (string)$r['BIN_NO'],
        'label' => (string)$r['BIN_NO'],
        'count' => (int)$r['N'],
    ], multiRec("SELECT O.BIN_NO, COUNT(*) AS N " . EPP_FBN_CURRENT . " GROUP BY O.BIN_NO ORDER BY O.BIN_NO", [':p_site' => $site]) ?: []);
}

/** Bins to move to: open bins of the site (named "<site>/...") and those without a site: [{value, label}]. */
function eppFbnToBins(string $site): array
{
    return array_map(fn($r) => ['value' => (string)$r['BIN_DESC'], 'label' => (string)$r['BIN_DESC']], multiRec(
        "SELECT DISTINCT BIN_DESC FROM BCS_FILE_BIN
          WHERE BIN_DESC IS NOT NULL AND CLOSE_DATE IS NULL
            AND (BIN_DESC LIKE :p_site || '/%' OR INSTR(BIN_DESC, '/') = 0)
          ORDER BY BIN_DESC",
        [':p_site' => $site]
    ) ?: []);
}

/** The volumes now in a bin: [{id, fileName, fileNo, openDate, closeDate, retDate, empCode, empName}]. */
function eppFbnRows(string $site, string $bin): array
{
    return array_map(fn($r) => [
        'id'        => (string)$r['ID'],
        'fileName'  => trim((string)$r['FILE_NAME']),
        'fileNo'    => $r['FILE_NO'] . '/' . $r['FILE_SEQ'],
        'openDate'  => (string)($r['FR'] ?? ''),
        'closeDate' => (string)($r['TOD'] ?? ''),
        'retDate'   => (string)($r['RET'] ?? ''),
        'empCode'   => trim((string)$r['EMP_CODE']),
        'empName'   => trim((string)($r['EMP_NAME'] ?? '')),
    ], multiRec(
        "SELECT O.ID, F.FILE_NAME, F.FILE_NO, D.FILE_SEQ, TO_CHAR(D.FROM_DATE, 'YYYY-MM-DD') AS FR,
                TO_CHAR(D.TO_DATE, 'YYYY-MM-DD') AS TOD, TO_CHAR(D.RET_DATE, 'YYYY-MM-DD') AS RET, O.EMP_CODE,
                (SELECT MAX(TRIM(E.EMP_FNAME || ' ' || E.EMP_LNAME)) FROM BCS_EMPLOYEE E WHERE E.EMP_CODE = O.EMP_CODE) AS EMP_NAME
         " . EPP_FBN_CURRENT . " AND O.BIN_NO = :p_bin
          ORDER BY F.FILE_NO, D.FILE_SEQ",
        [':p_site' => $site, ':p_bin' => $bin]
    ) ?: []);
}
