<?php
/*
 * EPP > Admin > File Label > File Owner Transfer (old file_owner_transfer.php / file_label_sv.php
 * saveOwnerTrans): hands associate files from one employee to another (e.g. when someone leaves).
 *
 * - Access: users whose EPP profiles have the screen (BCS_SUBMENU.PROC file_owner_transfer.php).
 * - The EPP site's associate files (authorized: Open / Closed) the "from" employee holds now
 *   (BCS_FILE_OWNER row without TO_DATE), not moved into another associate file.
 * - As the old page: the holder row ends yesterday (TO_DATE = SYSDATE - 1) and a new row for the
 *   "to" employee starts today in the same bin (STATUS 'O'); associate files moved into it
 *   (File-Associate Transfer) go along with it, into its bin.
 * - Not carried over from the old page: "Employee From" listed everyone who ever held a file and
 *   "Employee To" included employees who have left; moved-in files of moved-in files now go too.
 */

require_once __DIR__ . "/fileLabelCommon.php";

const EPP_FOW_PROC = 'file_owner_transfer.php';
const EPP_FOW_MAX = 1000;

eppItemAccess($empCode, EPP_FOW_PROC, 'File Owner Transfer', null, true);

/** The EPP site; stops when not chosen. */
function eppFowSite(): string
{
    $site = (string)($_SESSION['epp_context']['site'] ?? '');
    if ($site === '') {
        apiResponse(false, "Please choose your EPP year and site first.", null, 400);
    }
    return $site;
}

/** Current holder rows of the site's handed-over-able associate files (O, D, F). Bind :p_site. */
const EPP_FOW_CURRENT = "FROM BCS_FILE_OWNER O
       JOIN BCS_FILE_DET D ON D.ID = O.DET_ID AND D.STATUS IN ('C', 'O')
       JOIN BCS_FILE_LABEL F ON F.ID = D.FILE_ID AND F.SITE_CODE = :p_site AND F.STATUS <> 'D'
      WHERE O.TO_DATE IS NULL
        AND NOT EXISTS (SELECT 1 FROM BCS_FILE_TRANSFER T WHERE T.FILE_ID_FROM = D.FILE_ID AND T.FILE_SEQ_FROM = D.FILE_SEQ)";

const EPP_FOW_NAME = "E.EMP_CODE || ' - ' || TRIM(E.EMP_FNAME || ' ' || E.EMP_MNAME || ' ' || E.EMP_LNAME)";

/** Employees holding the site's associate files now, with how many: [{value, label, count}]. */
function eppFowFromEmps(string $site): array
{
    return array_map(fn($r) => [
        'value' => trim((string)$r['EMP_CODE']),
        'label' => trim(preg_replace('/\s+/', ' ', (string)($r['NAME'] ?: $r['EMP_CODE']))),
        'count' => (int)$r['N'],
    ], multiRec(
        "SELECT G.EMP_CODE, G.N,
                (SELECT " . EPP_FOW_NAME . " FROM BCS_EMPLOYEE E WHERE E.EMP_CODE = G.EMP_CODE AND ROWNUM = 1) AS NAME
           FROM (SELECT O.EMP_CODE, COUNT(*) AS N " . EPP_FOW_CURRENT . " GROUP BY O.EMP_CODE) G
          ORDER BY G.EMP_CODE",
        [':p_site' => $site]
    ) ?: []);
}

/** Active employees of the site to hand over to: [{value, label}]. */
function eppFowToEmps(string $site): array
{
    return array_map(fn($r) => [
        'value' => trim((string)$r['EMP_CODE']),
        'label' => trim(preg_replace('/\s+/', ' ', (string)$r['NAME'])),
    ], multiRec(
        "SELECT E.EMP_CODE, " . EPP_FOW_NAME . " AS NAME FROM BCS_EMPLOYEE E
          WHERE TRIM(E.PAY_SITE) = :p_site AND E.STATUS = 'A'
          ORDER BY E.EMP_CODE",
        [':p_site' => $site]
    ) ?: []);
}

/** The employee's associate files: [{id (holder row), fileNo, fileName, binNo, openDate, closeDate, moved}]. */
function eppFowRows(string $site, string $emp): array
{
    return array_map(fn($r) => [
        'id'        => (string)$r['ID'],
        'fileNo'    => $r['FILE_NO'] . '/' . $r['FILE_SEQ'],
        'fileName'  => trim((string)$r['FILE_NAME']),
        'binNo'     => trim((string)($r['BIN_NO'] ?? '')),
        'openDate'  => (string)($r['FR'] ?? ''),
        'closeDate' => (string)($r['TOD'] ?? ''),
        'moved'     => (int)$r['MOVED'],
    ], multiRec(
        "SELECT O.ID, F.FILE_NO, D.FILE_SEQ, F.FILE_NAME, O.BIN_NO,
                TO_CHAR(D.FROM_DATE, 'YYYY-MM-DD') AS FR, TO_CHAR(D.TO_DATE, 'YYYY-MM-DD') AS TOD,
                (SELECT COUNT(*) FROM BCS_FILE_TRANSFER T WHERE T.FILE_ID_TO = D.FILE_ID AND T.FILE_SEQ_TO = D.FILE_SEQ) AS MOVED
         " . EPP_FOW_CURRENT . " AND O.EMP_CODE = :p_emp
          ORDER BY F.FILE_NO, D.FILE_SEQ",
        [':p_site' => $site, ':p_emp' => $emp]
    ) ?: []);
}

/** What the page shows for the employee from. */
function eppFowData(string $site, string $emp): array
{
    $from = eppFowFromEmps($site);
    $emp = eppFlbPick($emp, $from);
    return [
        'site'     => $site,
        'fromEmps' => $from,
        'toEmps'   => eppFowToEmps($site),
        'emp'      => $emp,
        'rows'     => $emp !== '' ? eppFowRows($site, $emp) : [],
    ];
}

/** Ends the associate file's current holder rows and starts one for $to in $bin. */
function eppFowHandOver(string $fileId, string $detId, string $to, ?string $bin, string $by): void
{
    $b = [':p_det' => $detId, ':p_by' => $by];
    eppFlbExec(
        "UPDATE BCS_FILE_OWNER SET TO_DATE = SYSDATE - 1, CHG_ON = SYSDATE, CHG_BY = :p_by
          WHERE DET_ID = TO_NUMBER(:p_det) AND TO_DATE IS NULL",
        $b
    );
    eppFlbExec(
        "INSERT INTO BCS_FILE_OWNER (FILE_ID, DET_ID, EMP_CODE, FROM_DATE, TO_DATE, BIN_NO, STATUS, CHG_ON, CHG_BY)
         VALUES (TO_NUMBER(:p_file), TO_NUMBER(:p_det), :p_emp, SYSDATE, NULL, :p_bin, 'O', SYSDATE, :p_by)",
        [':p_file' => $fileId, ':p_det' => $detId, ':p_emp' => $to, ':p_bin' => $bin, ':p_by' => $by]
    );
}

/** Associate files moved into this one (File-Associate Transfer), and theirs: [[FILE_ID, DET_ID]]. */
function eppFowMovedIn(string $fileId, string $seq, array &$seen = []): array
{
    $out = [];
    foreach (multiRec(
        "SELECT D.ID, D.FILE_ID, D.FILE_SEQ FROM BCS_FILE_TRANSFER T
           JOIN BCS_FILE_DET D ON D.FILE_ID = T.FILE_ID_FROM AND D.FILE_SEQ = T.FILE_SEQ_FROM
          WHERE T.FILE_ID_TO = TO_NUMBER(:p_file) AND T.FILE_SEQ_TO = TO_NUMBER(:p_seq)",
        [':p_file' => $fileId, ':p_seq' => $seq]
    ) ?: [] as $r) {
        $id = (string)$r['ID'];
        if (isset($seen[$id])) {
            continue;   // a loop in the transfers: each file once
        }
        $seen[$id] = true;
        $out[] = [(string)$r['FILE_ID'], $id];
        $out = array_merge($out, eppFowMovedIn((string)$r['FILE_ID'], (string)$r['FILE_SEQ'], $seen));
    }
    return $out;
}
