<?php
/*
 * EPP > Admin > File Label (old file_label.php / file_label_details.php / file_label_sv.php):
 * a department's files and their associate files (volumes).
 *
 *   BCS_FILE_LABEL  a file: SITE_CODE, DEPT_CODE, FILE_NO (next number per site + department),
 *                   FILE_NAME, STATUS A active / C closed / D deleted, CREATED_BY. ID from trigger.
 *   BCS_FILE_DET    its associate files: FILE_SEQ (1, 2, ...), FILE_TYPE (BOX / FLAT),
 *                   FROM_DATE open, TO_DATE close, RET_DATE retention, REMARKS,
 *                   STATUS N new / T sent for authorization / O open / C closed / E empty / X discarded.
 *   BCS_FILE_OWNER  who holds an associate file (EMP_CODE, BIN_NO, FROM_DATE, TO_DATE).
 *
 * Flow, as the old page: add the file (name), add an associate file (type, open date) and Send for
 * Authorize (task "file_label"); once authorized it is Open and can be closed (close / retention
 * date, remarks). A file whose associate files are all closed can be closed itself.
 *
 * - Access: users whose EPP profiles have the screen (BCS_SUBMENU.PROC file_label.php); authorizers
 *   of the "file_label" task may look at the task's file.
 * - A user sees the files they created for the chosen site + department, and the site's files they
 *   hold an associate file of (as the old page). Deleted files are not listed.
 * - Not carried over from the old page: the Open / Closed tabs now follow the file's status (the old
 *   ones hid a new file under "Closed"); a new associate file no longer overwrites the previous
 *   one's close date; dates are checked (open after the previous close, close not before open,
 *   retention not before close).
 */

require_once __DIR__ . "/../item/itemCommon.php";
require_once __DIR__ . "/../common/eppTaskFlow.php";
require_once __DIR__ . "/../vendor/vendorCommon.php";

const EPP_FLB_PROC = 'file_label.php';
const EPP_FLB_TASK = 'file_label';
const EPP_FLB_TYPES = ['BOX', 'FLAT'];
const EPP_FLB_MAX = ['name' => 50, 'remarks' => 100];
const EPP_FLB_DET_STATUS = [
    'N' => 'New',
    'T' => 'Request Pending',
    'O' => 'Open',
    'C' => 'Closed',
    'E' => 'Empty',
    'X' => 'Discarded',
];

/** 'edit' for users with the screen, 'view' for authorizers of the task; stops otherwise. */
function eppFlbAccess(string $empCode, bool $needEdit = false): string
{
    return eppItemAccess($empCode, EPP_FLB_PROC, 'File Label', EPP_FLB_TASK, $needEdit);
}

/** The user's sites: [{value, label}]. */
function eppFlbSites(string $empCode): array
{
    return eppVndUserSites($empCode);
}

/** Departments given to the user (BCS_USER_DEPT_ACCESS): [{value, label}]. */
function eppFlbDepts(string $empCode): array
{
    return array_map(fn($r) => ['value' => trim((string)$r['V']), 'label' => trim((string)$r['D'])], multiRec(
        "SELECT D.DEPT_CODE AS V, D.DEPT_DESC AS D
           FROM HRMSLIVE.HR_DEPARTMENT D
          WHERE D.DEPT_CODE IN (SELECT A.DEPT_CODE FROM BCS_USER_DEPT_ACCESS A WHERE A.EMP_CODE = :p_emp)
          ORDER BY D.DEPT_DESC",
        [':p_emp' => $empCode]
    ) ?: []);
}

/** The value if it is one of the options, else ''. */
function eppFlbPick(string $value, array $options): string
{
    return in_array($value, array_column($options, 'value'), true) ? $value : '';
}

/**
 * Files the user may work on: created by them for the site + department, or held by them at the
 * site (any department). Bind :p_emp, :p_emp2, :p_site, :p_site2, :p_dept.
 */
const EPP_FLB_MINE = "SELECT F.ID FROM BCS_FILE_LABEL F
                      WHERE F.CREATED_BY = :p_emp AND F.SITE_CODE = :p_site AND F.DEPT_CODE = :p_dept
                     UNION
                     SELECT O.FILE_ID FROM BCS_FILE_OWNER O JOIN BCS_FILE_LABEL F ON F.ID = O.FILE_ID
                      WHERE O.EMP_CODE = :p_emp2 AND F.SITE_CODE = :p_site2";

/** Files + associate files (not deleted) for the site + department, or the one file of $onlyFileId. */
function eppFlbFiles(string $empCode, string $site, string $dept, ?string $onlyFileId = null): array
{
    if ($onlyFileId !== null) {
        $where = "F.ID = TO_NUMBER(:p_fid)";
        $binds = [':p_fid' => $onlyFileId];
    } else {
        $where = "F.ID IN (" . EPP_FLB_MINE . ") AND F.STATUS <> 'D'";
        $binds = [':p_emp' => $empCode, ':p_emp2' => $empCode, ':p_site' => $site, ':p_site2' => $site, ':p_dept' => $dept];
    }

    $files = multiRec(
        "SELECT F.ID, F.FILE_NO, F.FILE_NAME, F.SITE_CODE, F.DEPT_CODE, F.STATUS,
                (SELECT MAX(D.DEPT_DESC) FROM HRMSLIVE.HR_DEPARTMENT D WHERE D.DEPT_CODE = F.DEPT_CODE) AS DEPT_DESC
           FROM BCS_FILE_LABEL F
          WHERE {$where}
          ORDER BY F.FILE_NO DESC",
        $binds
    ) ?: [];
    if (!$files) {
        return [];
    }

    // Associate files of these files, with who they were passed on to (other holders / file transfer).
    $dets = multiRec(
        "SELECT D.ID, D.FILE_ID, D.FILE_SEQ, D.FILE_TYPE, D.STATUS, D.REMARKS,
                TO_CHAR(D.FROM_DATE, 'YYYY-MM-DD') AS FR, TO_CHAR(D.TO_DATE, 'YYYY-MM-DD') AS TOD,
                TO_CHAR(D.RET_DATE, 'YYYY-MM-DD') AS RET,
                (SELECT MAX(T.FILE_ID_TO || '/' || T.FILE_SEQ_TO || ' - ' || L.FILE_NAME)
                   FROM BCS_FILE_TRANSFER T JOIN BCS_FILE_LABEL L ON L.ID = T.FILE_ID_TO
                  WHERE T.FILE_ID_FROM = D.FILE_ID AND T.FILE_SEQ_FROM = D.FILE_SEQ) AS MOVED_TO,
                (SELECT MAX(TRIM(E.EMP_FNAME || ' ' || E.EMP_LNAME) || ' (' || O.EMP_CODE || ')')
                   FROM BCS_FILE_OWNER O JOIN BCS_EMPLOYEE E ON E.EMP_CODE = O.EMP_CODE
                  WHERE O.DET_ID = D.ID AND O.TO_DATE IS NULL AND O.EMP_CODE <> :p_me) AS HELD_BY
           FROM BCS_FILE_DET D
          WHERE D.FILE_ID IN (SELECT F.ID FROM BCS_FILE_LABEL F WHERE {$where})
          ORDER BY D.FILE_ID, D.FILE_SEQ",
        $binds + [':p_me' => $empCode]
    ) ?: [];

    $byFile = [];
    foreach ($dets as $d) {
        $status = (string)$d['STATUS'];
        $byFile[(string)$d['FILE_ID']][] = [
            'id'         => (string)$d['ID'],
            'seq'        => (int)$d['FILE_SEQ'],
            'type'       => (string)$d['FILE_TYPE'],
            'openDate'   => (string)$d['FR'],
            'closeDate'  => (string)$d['TOD'],
            'retDate'    => (string)$d['RET'],
            'remarks'    => trim((string)$d['REMARKS']),
            'status'     => $status,
            'statusText' => EPP_FLB_DET_STATUS[$status] ?? $status,
            'transferTo' => trim((string)($d['MOVED_TO'] ?: $d['HELD_BY'])),
        ];
    }

    return array_map(function ($f) use ($byFile) {
        $id = (string)$f['ID'];
        $list = $byFile[$id] ?? [];
        $active = $f['STATUS'] === 'A';
        // Any associate file not closed yet (new, pending or open) keeps the file open.
        $anyOpen = (bool)array_filter($list, fn($d) => $d['closeDate'] === '');
        $last = end($list) ?: null;
        foreach ($list as $i => $d) {
            $list[$i]['fileNo'] = $f['FILE_NO'] . '/' . $d['seq'];
            $list[$i]['canSend'] = $active && $d['status'] === 'N';
            $list[$i]['canDelete'] = $active && $d['status'] === 'N';
            $list[$i]['canClose'] = $active && $d['status'] === 'O';
        }
        return [
            'id'        => $id,
            'fileNo'    => (string)$f['FILE_NO'],
            'name'      => trim((string)$f['FILE_NAME']),
            'site'      => trim((string)$f['SITE_CODE']),
            'dept'      => trim((string)$f['DEPT_CODE']),
            'deptName'  => trim((string)($f['DEPT_DESC'] ?? '')),
            'status'    => (string)$f['STATUS'],
            'dets'      => $list,
            'canEdit'   => $active && !$list,
            'canDelete' => $active && !$list,
            'canNew'    => $active && !$anyOpen,
            'canClose'  => $active && $list && !$anyOpen,
            'nextSeq'   => ($last ? $last['seq'] : 0) + 1,
            'lastClose' => $last ? $last['closeDate'] : '',
        ];
    }, $files);
}

/** The file if the user may work on it (see EPP_FLB_MINE, any department), else stops. */
function eppFlbOwnFile(string $empCode, string $fileId): array
{
    $rows = ctype_digit($fileId) ? multiRec(
        "SELECT F.ID, F.FILE_NO, F.FILE_NAME, F.SITE_CODE, F.DEPT_CODE, F.STATUS
           FROM BCS_FILE_LABEL F
          WHERE F.ID = TO_NUMBER(:p_fid)
            AND (F.CREATED_BY = :p_emp
                 OR EXISTS (SELECT 1 FROM BCS_FILE_OWNER O WHERE O.FILE_ID = F.ID AND O.EMP_CODE = :p_emp2))",
        [':p_fid' => $fileId, ':p_emp' => $empCode, ':p_emp2' => $empCode]
    ) : [];
    if (!$rows || $rows[0]['STATUS'] === 'D') {
        apiResponse(false, "This file doesn't exist or isn't yours.", null, 404);
    }
    return $rows[0];
}

/** The associate file (with its file) if the user may work on it, else stops. */
function eppFlbOwnDet(string $empCode, string $detId): array
{
    $rows = ctype_digit($detId) ? multiRec(
        "SELECT D.ID, D.FILE_ID, D.FILE_SEQ, D.STATUS, TO_CHAR(D.FROM_DATE, 'YYYY-MM-DD') AS FR
           FROM BCS_FILE_DET D WHERE D.ID = TO_NUMBER(:p_id)",
        [':p_id' => $detId]
    ) : [];
    if (!$rows) {
        apiResponse(false, "This associate file doesn't exist.", null, 404);
    }
    $file = eppFlbOwnFile($empCode, (string)$rows[0]['FILE_ID']);
    return $rows[0] + ['FILE' => $file];
}

/** Stops unless the file is still active (not closed). */
function eppFlbRequireActive(array $file): void
{
    if ($file['STATUS'] !== 'A') {
        apiResponse(false, "File {$file['FILE_NO']} is closed and can't be changed.", null, 409);
    }
}

/** "YYYY-MM-DD" from the request, '' when empty; stops with a field error when not a date. */
function eppFlbDate(array $input, string $name, string $label): string
{
    $value = trim((string)($input[$name] ?? ''));
    if ($value === '') {
        return '';
    }
    $d = DateTime::createFromFormat('!Y-m-d', $value);
    if (!$d || $d->format('Y-m-d') !== $value) {
        apiResponse(false, "Please enter a valid {$label}.", null, 400, [$name => "Please enter a valid {$label}."]);
    }
    return $value;
}

/** Runs one change inside the open transaction (no auto commit); throws on failure. No OUT binds: use eppTaskExec. */
function eppFlbExec(string $sql, array $binds, array $out = []): int
{
    return eppTaskExec($sql, $binds, $out);
}

/**
 * Authorize / reject of a "file_label" task (decideEppTask.php): the associate file becomes Open,
 * or goes back to New so it can be changed and sent again.
 */
function eppFlbDecided(string $detId, string $decision, string $empCode): void
{
    $binds = [':p_id' => $detId, ':p_by' => mb_substr(mb_strtoupper($empCode), 0, 10)];
    if ($decision === 'C') {
        eppFlbExec(
            "UPDATE BCS_FILE_DET SET STATUS = 'O', AUTH_BY = :p_by, AUTH_ON = SYSDATE
              WHERE ID = TO_NUMBER(:p_id) AND STATUS = 'T'",
            $binds
        );
    } else {
        eppFlbExec(
            "UPDATE BCS_FILE_DET SET STATUS = 'N', CHG_BY = :p_by, CHG_ON = SYSDATE
              WHERE ID = TO_NUMBER(:p_id) AND STATUS = 'T'",
            $binds
        );
    }
}
