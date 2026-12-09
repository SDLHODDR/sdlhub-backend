<?php
/*
 * EPP > Admin > File Label > File Bin Location (old file_bin_location.php / file_label_sv.php
 * saveBinTransLocation): records where a bin holding files is kept (another BCS_FILE_BIN entry),
 * from a date. One BCS_FILE_BIN_LOC row per bin (FROM_DATE, TO_DATE empty, BIN_NO, BIN_NO_LOC).
 *
 * - Access: users whose EPP profiles have the screen (BCS_SUBMENU.PROC file_bin_location.php).
 * - Listed: bins of the EPP site holding files now (current holder rows of Open / Closed associate
 *   files) that have no location yet, by bin number.
 * - Not carried over from the old page: a bin could be given itself as its location, a date could
 *   be saved without a location (or a location without a date), and the "no location yet" check
 *   used NOT IN (nothing listed if a location row had no bin).
 */

require_once __DIR__ . "/fileLabelCommon.php";

const EPP_FBL_PROC = 'file_bin_location.php';

eppItemAccess($empCode, EPP_FBL_PROC, 'File Bin Location', null, true);

/** The EPP site; stops when not chosen. */
function eppFblSite(): string
{
    $site = (string)($_SESSION['epp_context']['site'] ?? '');
    if ($site === '') {
        apiResponse(false, "Please choose your EPP year and site first.", null, 400);
    }
    return $site;
}

/** The site's bins holding files with no location yet: [{bin, count}]. */
function eppFblBins(string $site): array
{
    return array_map(fn($r) => ['bin' => (string)$r['BIN_NO'], 'count' => (int)$r['N']], multiRec(
        "SELECT O.BIN_NO, COUNT(*) AS N
           FROM BCS_FILE_OWNER O
           JOIN BCS_FILE_DET D ON D.ID = O.DET_ID AND D.FILE_ID = O.FILE_ID AND D.STATUS IN ('C', 'O')
           JOIN BCS_FILE_LABEL F ON F.ID = O.FILE_ID AND F.SITE_CODE = :p_site
          WHERE O.BIN_NO IS NOT NULL AND O.TO_DATE IS NULL
            AND NOT EXISTS (SELECT 1 FROM BCS_FILE_BIN_LOC L WHERE L.BIN_NO = O.BIN_NO)
          GROUP BY O.BIN_NO
          ORDER BY TO_NUMBER(REGEXP_SUBSTR(O.BIN_NO, '[0-9]+$')) NULLS LAST, O.BIN_NO",
        [':p_site' => $site]
    ) ?: []);
}

/** Locations a bin can be kept in (BCS_FILE_BIN, as before): [{value, label}]. */
function eppFblLocations(): array
{
    return array_map(fn($r) => ['value' => (string)$r['BIN_DESC'], 'label' => (string)$r['BIN_DESC']], multiRec(
        "SELECT B.BIN_DESC FROM (SELECT DISTINCT BIN_DESC FROM BCS_FILE_BIN WHERE BIN_DESC IS NOT NULL) B
          ORDER BY TO_NUMBER(REGEXP_SUBSTR(B.BIN_DESC, '[0-9]+$')) NULLS LAST, B.BIN_DESC"
    ) ?: []);
}
