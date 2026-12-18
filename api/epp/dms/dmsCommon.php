<?php
/*
 * EPP > Admin > Transaction > DMS Setup and DMS Transaction (old proj_mst.php,
 * proj_transact.php and project_mst_sv.php).
 *
 * DMS Setup (BCS_PROJ_SETUP, stages BCS_PROJ_STAGES): a recurring compliance job with its
 * site, frequency, next execution date, execution / notice days, profile and owner (a user
 * of that profile), and its stages (label, description, the stage it depends on, days).
 *
 * DMS Transaction (BCS_PROJ_TRAN, stage rows BCS_PROJ_TRAN_DET): the owner starts a run of a
 * DMS (date, remarks), plans each stage (start date; end = start + days - 1; employee) and
 * assigns it: every stage with no dependency gets a "project_tran_task" task for its
 * employee. Its employee records progress on the DMS Task screen (log, documents); as in the
 * old EPP, the dependent stages get no task of their own (the old stage-close handler was
 * never called).
 * Close Transaction (owner only) moves the DMS's next execution date on by its frequency and
 * closes the run with any open stage tasks.
 *
 * Statuses: run N new, T tasks assigned, C closed; stage N planned, P in progress, C closed.
 * IDs come from the BI_ triggers.
 */

require_once __DIR__ . "/../item/itemCommon.php";
require_once __DIR__ . "/../common/eppUpload.php";

const EPP_DMS_SETUP_PROC = 'proj_mst';
const EPP_DMS_SETUP_SCREEN = 'DMS Setup';
const EPP_DMS_TRAN_PROC = 'proj_transact';
const EPP_DMS_TRAN_SCREEN = 'DMS Transaction';
const EPP_DMS_TASK = 'project_tran_task';
const EPP_DMS_TRAN_STATUS = ['N' => 'New', 'T' => 'Tasks Assigned', 'C' => 'Closed'];

/** The chosen EPP site and its company; stops when not chosen. */
function eppDmsContext(): array
{
    $site = (string)($_SESSION['epp_context']['site'] ?? '');
    if ($site === '') {
        apiResponse(false, "Please choose your EPP year and site first.", null, 400);
    }
    $fin = multiRec("SELECT TRIM(FIN_ENTITY) AS F FROM BCS_SITE WHERE SITE_CODE = :p_site", [':p_site' => $site]);
    return ['site' => $site, 'fin' => (string)($fin[0]['F'] ?? '')];
}

function eppDmsStr($v): string
{
    return trim(html_entity_decode((string)($v ?? ''), ENT_QUOTES));
}

/** Rows {V, D} -> [{value, label}]. */
function eppDmsOpts(array $rows): array
{
    return array_map(fn($r) => ['value' => eppDmsStr($r['V']), 'label' => eppDmsStr($r['D'] ?? $r['V'])], $rows);
}

/** A whole number 0..max from input, or null. */
function eppDmsInt($v, int $max = 99999): ?int
{
    $v = trim((string)$v);
    return preg_match('/^\d{1,9}$/', $v) && (int)$v <= $max ? (int)$v : null;
}

/** A Y-m-d date or ''. */
function eppDmsDate($v): string
{
    $v = trim((string)$v);
    $d = DateTime::createFromFormat('!Y-m-d', $v);
    return $d && $d->format('Y-m-d') === $v ? $v : '';
}

/* ---------------- DMS Setup ---------------- */

/** All DMS: [{value, label}] (as the old picker: every DMS). */
function eppDmsList(): array
{
    return eppDmsOpts(multiRec("SELECT ID AS V, PROJ_LABEL AS D FROM BCS_PROJ_SETUP ORDER BY PROJ_LABEL") ?: []);
}

/** Active users of a profile: [{value, label}]. */
function eppDmsOwners(string $profile): array
{
    if (!ctype_digit($profile)) {
        return [];
    }
    return eppDmsOpts(multiRec(
        "SELECT DISTINCT E.EMP_CODE AS V,
                E.EMP_CODE || ' - ' || TRIM(REGEXP_REPLACE(E.EMP_FNAME || ' ' || E.EMP_MNAME || ' ' || E.EMP_LNAME, ' +', ' ')) AS D
           FROM BCS_EMPLOYEE E
           JOIN BCS_USERS U ON U.EMP_CODE = E.EMP_CODE
           JOIN BCS_USER_RIGHTS R ON R.USER_CODE = U.CODE
          WHERE R.PROFILE_ID = TO_NUMBER(:p_prof) AND E.STATUS = 'A'
          ORDER BY 2",
        [':p_prof' => $profile]
    ) ?: []);
}

/** {sites, profiles} for the setup form. */
function eppDmsSetupOptions(string $fin): array
{
    return [
        'sites'    => eppDmsOpts(multiRec(
            "SELECT SITE_CODE AS V, SITE_CODE AS D FROM BCS_SITE WHERE FIN_ENTITY = :p_fin ORDER BY 1",
            [':p_fin' => $fin]
        ) ?: []),
        'profiles' => eppDmsOpts(multiRec("SELECT PROFILE_ID AS V, PROFILE_DETAIL AS D FROM BCS_PROFILES ORDER BY 2") ?: []),
    ];
}

/** A DMS with its stages, or null. */
function eppDmsRecord(string $id): ?array
{
    if (!ctype_digit($id)) {
        return null;
    }
    $rows = multiRec(
        "SELECT ID, PROJ_LABEL, PROJ_DESCR, SITE_CODE, FREQ_DAYS, TO_CHAR(NEXT_EXEC, 'YYYY-MM-DD') AS NEXT_EXEC,
                EXEC_DAYS, NOTC_DAYS, PROFILE_ID, PROJ_OWNER
           FROM BCS_PROJ_SETUP WHERE ID = TO_NUMBER(:p_id)",
        [':p_id' => $id]
    );
    if (empty($rows)) {
        return null;
    }
    $r = $rows[0];
    $stages = array_map(fn($s) => [
        'id'          => (string)$s['ID'],
        'label'       => eppDmsStr($s['STAG_LABEL']),
        'descr'       => eppDmsStr($s['STAG_DESC']),
        'depend'      => (string)($s['STAG_DEPD_ID'] ?? ''),
        'dependLabel' => eppDmsStr($s['DEP_LABEL'] ?? ''),
        'execDays'    => (string)($s['EXEC_DAYS'] ?? ''),
    ], multiRec(
        "SELECT S.ID, S.STAG_LABEL, S.STAG_DESC, S.STAG_DEPD_ID, S.EXEC_DAYS, D.STAG_LABEL AS DEP_LABEL
           FROM BCS_PROJ_STAGES S LEFT JOIN BCS_PROJ_STAGES D ON D.ID = S.STAG_DEPD_ID
          WHERE S.PROJ_ID = TO_NUMBER(:p_id) ORDER BY S.ID",
        [':p_id' => $id]
    ) ?: []);

    return [
        'id'       => (string)$r['ID'],
        'label'    => eppDmsStr($r['PROJ_LABEL']),
        'descr'    => eppDmsStr($r['PROJ_DESCR']),
        'site'     => eppDmsStr($r['SITE_CODE']),
        'freqDays' => (string)($r['FREQ_DAYS'] ?? ''),
        'nextExec' => (string)($r['NEXT_EXEC'] ?? ''),
        'execDays' => (string)($r['EXEC_DAYS'] ?? ''),
        'notcDays' => (string)($r['NOTC_DAYS'] ?? ''),
        'profile'  => (string)($r['PROFILE_ID'] ?? ''),
        'owner'    => eppDmsStr($r['PROJ_OWNER'] ?? ''),
        'stages'   => $stages,
    ];
}

/* ---------------- DMS Transaction ---------------- */

/** All runs: [{value, label}] ("DMS - date - remarks", newest first, as the old picker). */
function eppDmsTranList(): array
{
    return array_map(fn($r) => [
        'value' => (string)$r['ID'],
        'label' => eppDmsStr($r['PROJ_LABEL']) . ' - ' . $r['DT'] . (eppDmsStr($r['REMARKS']) !== '' ? ' - ' . eppDmsStr($r['REMARKS']) : ''),
    ], multiRec(
        "SELECT T.ID, P.PROJ_LABEL, TO_CHAR(T.ASON_DATE, 'DD-Mon-YYYY') AS DT, T.REMARKS
           FROM BCS_PROJ_TRAN T JOIN BCS_PROJ_SETUP P ON P.ID = T.PROJ_ID
          ORDER BY T.ID DESC"
    ) ?: []);
}

/** DMS the user owns (plus $current): [{value, label}]. */
function eppDmsMine(string $empCode, string $current = ''): array
{
    return eppDmsOpts(multiRec(
        "SELECT ID AS V, PROJ_LABEL AS D FROM BCS_PROJ_SETUP
          WHERE PROJ_OWNER = :p_emp OR ID = TO_NUMBER(NULLIF(:p_cur, ''))
          ORDER BY ID DESC",
        [':p_emp' => $empCode, ':p_cur' => ctype_digit($current) ? $current : '']
    ) ?: []);
}

/** Active employees: [{value, label}]. */
function eppDmsEmployees(): array
{
    return eppDmsOpts(multiRec(
        "SELECT EMP_CODE AS V, EMP_CODE || ' - ' || TRIM(EMP_FNAME || ' ' || EMP_LNAME) AS D
           FROM BCS_EMPLOYEE WHERE STATUS = 'A' ORDER BY EMP_FNAME, EMP_LNAME"
    ) ?: []);
}

/**
 * A run with its stage plan, or null:
 * {id, projId, projLabel, owner, date, remarks, status, statusLabel,
 *  stages: [{stageId, label, dependLabel, execDays, detId, start, end, emp, status, logs}],
 *  canSaveStages, canAssign, canClose}.
 */
function eppDmsTranRecord(string $id, string $empCode): ?array
{
    if (!ctype_digit($id)) {
        return null;
    }
    $rows = multiRec(
        "SELECT T.ID, T.PROJ_ID, TO_CHAR(T.ASON_DATE, 'YYYY-MM-DD') AS ASON, T.REMARKS, T.STATUS, P.PROJ_LABEL, P.PROJ_OWNER
           FROM BCS_PROJ_TRAN T JOIN BCS_PROJ_SETUP P ON P.ID = T.PROJ_ID
          WHERE T.ID = TO_NUMBER(:p_id)",
        [':p_id' => $id]
    );
    if (empty($rows)) {
        return null;
    }
    $t = $rows[0];
    $status = trim((string)$t['STATUS']);
    $stages = array_map(fn($s) => [
        'stageId'     => (string)$s['ID'],
        'label'       => eppDmsStr($s['STAG_LABEL']),
        'dependLabel' => eppDmsStr($s['DEP_LABEL'] ?? ''),
        'execDays'    => (int)($s['EXEC_DAYS'] ?? 0),
        'detId'       => (string)($s['DET_ID'] ?? ''),
        'start'       => (string)($s['EXPT_START'] ?? ''),
        'end'         => (string)($s['EXPT_END'] ?? ''),
        'emp'         => eppDmsStr($s['EMP_CODE_ASS'] ?? ''),
        'status'      => trim((string)($s['DET_STATUS'] ?? '')),
        'logs'        => (int)($s['LOGS'] ?? 0),
    ], multiRec(
        "SELECT S.ID, S.STAG_LABEL, S.EXEC_DAYS, D.STAG_LABEL AS DEP_LABEL,
                X.ID AS DET_ID, TO_CHAR(X.EXPT_START, 'YYYY-MM-DD') AS EXPT_START, TO_CHAR(X.EXPT_END, 'YYYY-MM-DD') AS EXPT_END,
                X.EMP_CODE_ASS, X.STATUS AS DET_STATUS,
                (SELECT COUNT(1) FROM BCS_PROJ_TRAN_LOG L WHERE L.PROJ_TRAN_ID = :p_id AND L.PROJ_STG_ID = S.ID) AS LOGS
           FROM BCS_PROJ_STAGES S
           LEFT JOIN BCS_PROJ_STAGES D ON D.ID = S.STAG_DEPD_ID
           LEFT JOIN BCS_PROJ_TRAN_DET X ON X.PROJ_STG_ID = S.ID AND X.PROJ_TRAN_ID = TO_NUMBER(:p_id)
          WHERE S.PROJ_ID = TO_NUMBER(:p_proj)
          ORDER BY S.ID",
        [':p_id' => $id, ':p_proj' => (string)$t['PROJ_ID']]
    ) ?: []);

    $planned = count(array_filter($stages, fn($s) => $s['status'] === 'N'));
    $isOwner = mb_strtoupper(trim((string)$t['PROJ_OWNER'])) === mb_strtoupper($empCode);

    return [
        'id'            => (string)$t['ID'],
        'projId'        => (string)$t['PROJ_ID'],
        'projLabel'     => eppDmsStr($t['PROJ_LABEL']),
        'owner'         => eppDmsStr($t['PROJ_OWNER'] ?? ''),
        'date'          => (string)$t['ASON'],
        'remarks'       => eppDmsStr($t['REMARKS'] ?? ''),
        'status'        => $status,
        'statusLabel'   => EPP_DMS_TRAN_STATUS[$status] ?? $status,
        'stages'        => $stages,
        'canSaveStages' => $status === 'N' && count($stages) > 0,
        // As the old page: every stage planned and none assigned yet.
        'canAssign'     => $status === 'N' && count($stages) > 0 && $planned === count($stages),
        'canClose'      => $status === 'T' && $isOwner,
    ];
}

/** A stage's log of a run: [{date, emp, remarks, docs: [{id, name}]}] (newest first). */
function eppDmsStageLog(string $tranId, string $stageId): array
{
    $logs = multiRec(
        "SELECT L.ID, TO_CHAR(L.ASON_DATE, 'YYYY-MM-DD') AS ASON, L.REMARKS, L.LGEMP_CODE,
                NVL(GET_EMP_NAME(L.LGEMP_CODE), L.LGEMP_CODE) AS EMP_NAME
           FROM BCS_PROJ_TRAN_LOG L
          WHERE L.PROJ_TRAN_ID = TO_NUMBER(:p_tran) AND L.PROJ_STG_ID = TO_NUMBER(:p_stg)
          ORDER BY L.ID DESC",
        [':p_tran' => $tranId, ':p_stg' => $stageId]
    ) ?: [];
    $docs = [];
    foreach (multiRec(
        "SELECT ID, PROJ_LOG_ID, NVL(DOC_LABEL, DOC_URL) AS NM, DOC_URL FROM BCS_PROJ_TRAN_DOC
          WHERE PROJ_TRAN_ID = TO_NUMBER(:p_tran) AND PROJ_STG_ID = TO_NUMBER(:p_stg) ORDER BY ID",
        [':p_tran' => $tranId, ':p_stg' => $stageId]
    ) ?: [] as $d) {
        $ext = pathinfo((string)$d['DOC_URL'], PATHINFO_EXTENSION);
        $name = basename(eppDmsStr($d['NM']));
        $docs[(string)$d['PROJ_LOG_ID']][] = ['id' => (string)$d['ID'], 'name' => $name . ($ext !== '' && pathinfo($name, PATHINFO_EXTENSION) === '' ? ".{$ext}" : '')];
    }
    return array_map(fn($l) => [
        'date'    => (string)$l['ASON'],
        'emp'     => eppDmsStr($l['EMP_NAME'] ?? $l['LGEMP_CODE']),
        'remarks' => eppDmsStr($l['REMARKS'] ?? ''),
        'docs'    => $docs[(string)$l['ID']] ?? [],
    ], $logs);
}

/* ---------------- DMS Task (old proj_trandetail.php) ---------------- */

/**
 * One stage of a run, opened from its "project_tran_task" task: the DMS, the stage plan,
 * and the log of this stage and the stages it depends on (as the old page's CONNECT BY).
 * canLog: the run isn't closed, the stage is in progress, and the user is its employee or
 * the DMS owner. A document can be removed only by whoever wrote its log line, while canLog.
 * Null when the stage isn't found, or the user may not see it.
 */
function eppDmsTaskRecord(string $detId, string $empCode, bool $menuUser): ?array
{
    if (!ctype_digit($detId)) {
        return null;
    }
    $r = multiRec(
        "SELECT D.ID, D.PROJ_ID, D.PROJ_TRAN_ID, D.PROJ_STG_ID, D.STAG_LABEL, D.EMP_CODE_ASS, D.STATUS,
                NVL(GET_EMP_NAME(D.EMP_CODE_ASS), D.EMP_CODE_ASS) AS EMP_NAME,
                TO_CHAR(D.EXPT_START, 'YYYY-MM-DD') AS XS, TO_CHAR(D.EXPT_END, 'YYYY-MM-DD') AS XE,
                TO_CHAR(D.ACT_START, 'YYYY-MM-DD') AS AS_, S.PROJ_LABEL, S.PROJ_DESCR, S.PROJ_OWNER,
                T.STATUS AS TRAN_STATUS, T.REMARKS AS TRAN_REMARKS, TO_CHAR(T.ASON_DATE, 'YYYY-MM-DD') AS TRAN_DATE
           FROM BCS_PROJ_TRAN_DET D
           JOIN BCS_PROJ_SETUP S ON S.ID = D.PROJ_ID
           JOIN BCS_PROJ_TRAN T ON T.ID = D.PROJ_TRAN_ID
          WHERE D.ID = TO_NUMBER(:p_id)",
        [':p_id' => $detId]
    );
    if (empty($r)) {
        return null;
    }
    $r = $r[0];
    $me = mb_strtoupper(trim($empCode));
    $assignee = mb_strtoupper(trim((string)$r['EMP_CODE_ASS'])) === $me;
    $owner = mb_strtoupper(trim((string)$r['PROJ_OWNER'])) === $me;
    if (!$assignee && !$owner && !$menuUser) {
        return null;
    }
    $canLog = trim((string)$r['TRAN_STATUS']) === 'T' && trim((string)$r['STATUS']) === 'P' && ($assignee || $owner);

    // This stage, then the stages it depends on (nearest first).
    $chain = multiRec(
        "SELECT L.PROJ_STG_ID, L.STAG_LABEL, LEVEL AS LV FROM BCS_PROJ_TRAN_DET L
          START WITH L.ID = TO_NUMBER(:p_id)
          CONNECT BY NOCYCLE PRIOR L.STAG_DEPD_ID = L.ID
          ORDER BY LEVEL",
        [':p_id' => $detId]
    ) ?: [];
    $log = [];
    foreach ($chain as $c) {
        foreach (eppDmsTaskLog((string)$r['PROJ_TRAN_ID'], (string)$c['PROJ_STG_ID']) as $l) {
            $l['stage'] = eppDmsStr($c['STAG_LABEL']);
            $l['canDelete'] = $canLog && $l['by'] === $me;
            unset($l['by']);
            $log[] = $l;
        }
    }

    return [
        'id'          => (string)$r['ID'],
        'tranId'      => (string)$r['PROJ_TRAN_ID'],
        'label'       => eppDmsStr($r['PROJ_LABEL']),
        'description' => eppDmsStr($r['PROJ_DESCR'] ?? ''),
        'tranDate'    => (string)($r['TRAN_DATE'] ?? ''),
        'tranRemarks' => eppDmsStr($r['TRAN_REMARKS'] ?? ''),
        'tranStatus'  => EPP_DMS_TRAN_STATUS[trim((string)$r['TRAN_STATUS'])] ?? trim((string)$r['TRAN_STATUS']),
        'stage'       => eppDmsStr($r['STAG_LABEL']),
        'employee'    => trim((string)$r['EMP_CODE_ASS']) . ' - ' . eppDmsStr($r['EMP_NAME']),
        'start'       => (string)$r['XS'],
        'end'         => (string)$r['XE'],
        'actualStart' => (string)($r['AS_'] ?? ''),
        'status'      => ['N' => 'Planned', 'P' => 'In Progress', 'C' => 'Closed'][trim((string)$r['STATUS'])] ?? trim((string)$r['STATUS']),
        'log'         => $log,
        'canLog'      => $canLog,
    ];
}

/** The log lines of one stage of a run, newest first: [{id, date, emp, by, remarks, docs}]. */
function eppDmsTaskLog(string $tranId, string $stageId): array
{
    $logs = multiRec(
        "SELECT L.ID, TO_CHAR(L.ASON_DATE, 'YYYY-MM-DD') AS ASON, L.REMARKS, L.LGEMP_CODE,
                NVL(GET_EMP_NAME(L.LGEMP_CODE), L.LGEMP_CODE) AS EMP_NAME
           FROM BCS_PROJ_TRAN_LOG L
          WHERE L.PROJ_TRAN_ID = TO_NUMBER(:p_tran) AND L.PROJ_STG_ID = TO_NUMBER(:p_stg)
          ORDER BY L.ID DESC",
        [':p_tran' => $tranId, ':p_stg' => $stageId]
    ) ?: [];
    $docs = [];
    foreach (multiRec(
        "SELECT ID, PROJ_LOG_ID, NVL(DOC_LABEL, DOC_URL) AS NM, DOC_URL FROM BCS_PROJ_TRAN_DOC
          WHERE PROJ_TRAN_ID = TO_NUMBER(:p_tran) AND PROJ_STG_ID = TO_NUMBER(:p_stg) ORDER BY ID",
        [':p_tran' => $tranId, ':p_stg' => $stageId]
    ) ?: [] as $d) {
        $ext = pathinfo((string)$d['DOC_URL'], PATHINFO_EXTENSION);
        $name = basename(eppDmsStr($d['NM']));
        $docs[(string)$d['PROJ_LOG_ID']][] = ['id' => (string)$d['ID'], 'name' => $name . ($ext !== '' && pathinfo($name, PATHINFO_EXTENSION) === '' ? ".{$ext}" : '')];
    }
    return array_map(fn($l) => [
        'id'      => (string)$l['ID'],
        'date'    => (string)$l['ASON'],
        'emp'     => trim((string)$l['LGEMP_CODE']) . ' - ' . eppDmsStr($l['EMP_NAME'] ?? $l['LGEMP_CODE']),
        'by'      => mb_strtoupper(trim((string)$l['LGEMP_CODE'])),
        'remarks' => eppDmsStr($l['REMARKS'] ?? ''),
        'docs'    => $docs[(string)$l['ID']] ?? [],
    ], $logs);
}

/** Whether the user has the DMS Transaction menu (without stopping when not). */
function eppDmsMenuUser(string $empCode): bool
{
    return !empty(multiRec(
        "SELECT 1 AS OK FROM BCS_USER_RIGHTS B
           JOIN BCS_PROFILE_MENU C ON C.PROFILE_ID = B.PROFILE_ID AND C.STATUS = 'A'
           JOIN BCS_SUBMENU F ON F.ID = C.SUB_MENU_ID AND F.STATUS = 'A'
          WHERE TRIM(B.USER_CODE) = :p_emp AND NVL(B.STATUS, 'A') = 'A' AND LOWER(TRIM(F.PROC)) LIKE :p_proc AND ROWNUM = 1",
        [':p_emp' => $empCode, ':p_proc' => EPP_DMS_TRAN_PROC . '%']
    ));
}
