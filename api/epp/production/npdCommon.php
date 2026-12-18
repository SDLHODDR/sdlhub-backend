<?php
/*
 * EPP > Production > Masters > NPD, new product development (old npd.php, npd_act.php, npd_trandetails.php, npd_sv.php):
 * a product's plan of stages, each with activities, and the progress their owners report.
 *
 *   BCS_NPD_SETUP           the product: label, description, finance entity, expected dates, owner, viewers
 *   BCS_NPD_STAGES          its stages (NPD_ID): sequence, label, expected dates, owner, viewers
 *   BCS_NPD_ACTVT           a stage's activities (STG_ID): the same, with owners, and the activity it depends on
 *                           (STG_DPND, STG_ACTVT_DPND)
 *   BCS_NPD_ACTVT_TRAN      progress entries of an activity: remarks, % complete
 *   BCS_NPD_ACTVT_TRAN_DOC  their documents;  BCS_NPD_ACTVT_TRAN_CMNT  comments on them (added on the NPD Viewer page, old npd_viewer.php)
 *
 * Viewers and activity owners are employee codes in one column, "01014, 01167". IDs come from the BI_ triggers.
 * Status of the product, its stages and activities: N new, T published (in progress), C closed.
 * Publishing gives every activity owner one "act_tran" task for the product, which opens npd_act.php (EppNpdTask).
 * As before nothing closes an NPD or its tasks.
 *
 * Who may what, as on the live old page: page users see and change every NPD, its stages and activities, and publish;
 * progress is entered by the activity's owners. A stage's viewers comment on the progress of a published NPD (NPD Viewer).
 *
 * Not carried over: saving a published product, stage or activity set it back to New and cleared its actual start date;
 * an owner added to an existing activity got no task; the dates, sequence and dependency were only checked in the browser.
 */

require_once __DIR__ . "/../item/itemCommon.php"; // eppItemAccess, with eppHead + eppTaskFlow
require_once __DIR__ . "/../common/eppUpload.php";

const EPP_NPD_PROC = 'npd.php';
const EPP_NPD_SCREEN = 'NPD';
const EPP_NPD_TASK = 'act_tran';
const EPP_NPD_VIEW_PROC = 'npd_viewer.php';
const EPP_NPD_VIEW_SCREEN = 'NPD Viewer';

function eppNpdStr($v): string
{
    return trim(html_entity_decode((string)($v ?? ''), ENT_QUOTES));
}

/** A Y-m-d date, or ''. */
function eppNpdDate($v): string
{
    $v = trim((string)$v);
    $d = DateTime::createFromFormat('!Y-m-d', $v);
    return $d && $d->format('Y-m-d') === $v ? $v : '';
}

function eppNpdShow(string $iso): string
{
    return $iso === '' ? '' : date('d-M-Y', strtotime($iso));
}

/** "01014, 01167" (or a list) -> its employee codes. */
function eppNpdCodes($v): array
{
    $list = is_array($v) ? $v : explode(',', (string)$v);
    return array_values(array_unique(array_filter(array_map(fn($c) => is_scalar($c) ? trim((string)$c) : '', $list), fn($c) => $c !== '')));
}

/** The user has the NPD page. */
function eppNpdMenuUser(string $empCode): bool
{
    return !empty(multiRec(
        "SELECT 1 AS OK
           FROM BCS_USER_RIGHTS B
           JOIN BCS_PROFILE_MENU C ON C.PROFILE_ID = B.PROFILE_ID AND C.STATUS = 'A'
           JOIN BCS_SUBMENU F ON F.ID = C.SUB_MENU_ID AND F.STATUS = 'A'
          WHERE TRIM(B.USER_CODE) = :p_emp_code AND NVL(B.STATUS, 'A') = 'A' AND LOWER(TRIM(F.PROC)) LIKE :p_proc AND ROWNUM = 1",
        [':p_emp_code' => $empCode, ':p_proc' => EPP_NPD_PROC . '%']
    ));
}

/** Stops unless the user has the NPD page. */
function eppNpdAccess(string $empCode): void
{
    eppItemAccess($empCode, EPP_NPD_PROC, EPP_NPD_SCREEN, null, true);
}

/** Text lengths the database takes: { TABLE: { COLUMN: length } }. */
function eppNpdSizes(): array
{
    static $sizes = null;
    if ($sizes === null) {
        $sizes = [];
        foreach (multiRec(
            "SELECT TABLE_NAME, COLUMN_NAME, CHAR_LENGTH FROM ALL_TAB_COLUMNS
              WHERE OWNER = SYS_CONTEXT('USERENV', 'CURRENT_SCHEMA') AND TABLE_NAME LIKE 'BCS\\_NPD\\_%' ESCAPE '\\' AND CHAR_LENGTH > 0"
        ) ?: [] as $c) {
            $sizes[$c['TABLE_NAME']][$c['COLUMN_NAME']] = (int)$c['CHAR_LENGTH'];
        }
    }
    return $sizes;
}

/** The most characters for a column: the old form's limit, or the column's own when shorter. */
function eppNpdMax(string $table, string $column, int $limit): int
{
    $size = eppNpdSizes()[$table][$column] ?? $limit;
    return min($limit, $size);
}

/** Active employees: [{value, label}]. */
function eppNpdEmployees(): array
{
    return array_map(fn($r) => [
        'value' => trim((string)$r['EMP_CODE']),
        'label' => trim((string)$r['EMP_CODE']) . ' - ' . trim(preg_replace('/\s+/', ' ', eppNpdStr($r['NM']))),
    ], multiRec(
        "SELECT EMP_CODE, EMP_FNAME || ' ' || EMP_MNAME || ' ' || EMP_LNAME AS NM FROM BCS_EMPLOYEE WHERE STATUS = 'A' ORDER BY EMP_CODE"
    ) ?: []);
}

/** Codes -> names ("TEJAS JADHAV"), inactive employees too. */
function eppNpdNames(array $codes): array
{
    $names = [];
    foreach (array_chunk(array_values(array_unique($codes)), 500) as $part) {
        $binds = [];
        foreach ($part as $i => $c) {
            $binds[":p_c{$i}"] = $c;
        }
        foreach (multiRec(
            "SELECT EMP_CODE, EMP_FNAME || ' ' || EMP_LNAME AS NM FROM BCS_EMPLOYEE WHERE EMP_CODE IN (" . implode(', ', array_keys($binds)) . ")",
            $binds
        ) ?: [] as $r) {
            $names[trim((string)$r['EMP_CODE'])] = trim(preg_replace('/\s+/', ' ', eppNpdStr($r['NM'])));
        }
    }
    return $names;
}

/** The chosen site's finance entity: [{value, label}] (as before, the only choice). */
function eppNpdFinents(): array
{
    return array_map(fn($r) => [
        'value' => trim((string)$r['FIN_ENTITY']),
        'label' => trim((string)$r['FIN_ENTITY']) . ' - ' . eppNpdStr($r['DESCR']),
    ], multiRec(
        "SELECT F.FIN_ENTITY, F.DESCR FROM BCS_FINENT F JOIN BCS_SITE S ON S.FIN_ENTITY = F.FIN_ENTITY WHERE S.SITE_CODE = :p_site",
        [':p_site' => eppTaskSite()]
    ) ?: []);
}

/** Every NPD, or the published ones $viewer is a stage viewer of: [{ id, code, label, descr, start, end, status, ownerName, stages, changedOn, changedBy, changedKey }]. */
function eppNpdList(?string $viewer = null): array
{
    return array_map(fn($r) => [
        'id'         => (string)$r['ID'],
        'code'       => (string)$r['ID'],
        'label'      => eppNpdStr($r['PROD_LABEL']),
        'start'      => (string)$r['START_ISO'],
        'end'        => (string)$r['END_ISO'],
        'status'     => trim((string)$r['STATUS']) ?: 'N',
        'ownerName'  => eppNpdStr($r['OWNER_NAME']),
        'stages'     => (int)$r['STAGES'],
        'changedOn'  => (string)$r['CHG_ON_TXT'],
        'changedBy'  => eppNpdStr($r['BY_NAME']),
        'changedKey' => (string)$r['CHG_KEY'],
    ], multiRec(
        "SELECT TO_CHAR(N.ID) AS ID, N.PROD_LABEL, TO_CHAR(N.EXP_START_DATE, 'YYYY-MM-DD') AS START_ISO,
                TO_CHAR(N.EXP_END_DATE, 'YYYY-MM-DD') AS END_ISO, N.STATUS, GET_EMP_NAME(N.NPD_OWNER) AS OWNER_NAME,
                (SELECT COUNT(*) FROM BCS_NPD_STAGES S WHERE S.NPD_ID = N.ID) AS STAGES,
                TO_CHAR(N.CHG_ON, 'DD-Mon-YYYY HH:MI AM') AS CHG_ON_TXT, TO_CHAR(N.CHG_ON, 'YYYYMMDDHH24MISS') AS CHG_KEY,
                NVL(GET_EMP_NAME(N.CHG_BY), N.CHG_BY) AS BY_NAME
           FROM BCS_NPD_SETUP N" . ($viewer === null ? '' : "
          WHERE N.STATUS = 'T' AND EXISTS (
                SELECT 1 FROM BCS_NPD_STAGES V
                 WHERE V.NPD_ID = N.ID AND ',' || REPLACE(UPPER(V.STAG_VIEWERS), ' ', '') || ',' LIKE '%,' || :p_me || ',%')") . "
          ORDER BY N.ID DESC",
        $viewer === null ? [] : [':p_me' => mb_strtoupper(trim($viewer))]
    ) ?: []);
}

/**
 * One NPD as this user sees it, or null:
 * { id, label, descr, finent, start, end, owner, viewers, status, changedOn, changedBy, people: { code: name },
 *   datesLocked, canPublish, canComment,
 *   stages: [{ id, seq, label, descr, start, end, owner, viewers, status, datesLocked, canDelete,
 *     activities: [{ id, seq, label, descr, start, end, owners, status, stageDep, activityDep, depLabel, percent, canDelete, canLog,
 *       logs: [{ id, on, by, remarks, percent, docs: [{ id, name }], comments: [{ id, on, by, text }] }] }] }] }
 */
function eppNpdRecord(string $id, string $empCode, bool $menuUser): ?array
{
    if (!ctype_digit($id)) {
        return null;
    }
    $bind = [':p_id' => $id];
    $n = multiRec(
        "SELECT TO_CHAR(N.ID) AS ID, N.PROD_LABEL, N.PROD_DESCR, N.FINENT, TO_CHAR(N.EXP_START_DATE, 'YYYY-MM-DD') AS START_ISO,
                TO_CHAR(N.EXP_END_DATE, 'YYYY-MM-DD') AS END_ISO, N.NPD_OWNER, N.NPD_VIEWERS, N.STATUS,
                TO_CHAR(N.CHG_ON, 'DD-Mon-YYYY HH:MI AM') AS CHG_ON_TXT, NVL(GET_EMP_NAME(N.CHG_BY), N.CHG_BY) AS BY_NAME
           FROM BCS_NPD_SETUP N WHERE N.ID = TO_NUMBER(:p_id)",
        $bind
    )[0] ?? null;
    if (!$n) {
        return null;
    }
    $stages = multiRec(
        "SELECT TO_CHAR(ID) AS ID, STAG_SEQ, STAG_LABEL, STAG_DESC, TO_CHAR(EXP_START_DATE, 'YYYY-MM-DD') AS START_ISO,
                TO_CHAR(EXP_END_DATE, 'YYYY-MM-DD') AS END_ISO, STAG_OWNER, STAG_VIEWERS, STATUS
           FROM BCS_NPD_STAGES WHERE NPD_ID = TO_NUMBER(:p_id) ORDER BY STAG_SEQ, ID",
        $bind
    ) ?: [];
    $acts = multiRec(
        "SELECT TO_CHAR(ID) AS ID, TO_CHAR(STG_ID) AS STG_ID, ACTVT_SEQ, ACTVT_LABEL, ACTVT_DESC, ACTVT_OWNER,
                TO_CHAR(EXP_START_DATE, 'YYYY-MM-DD') AS START_ISO, TO_CHAR(EXP_END_DATE, 'YYYY-MM-DD') AS END_ISO,
                TO_CHAR(STG_DPND) AS STG_DPND, TO_CHAR(STG_ACTVT_DPND) AS STG_ACTVT_DPND, STATUS
           FROM BCS_NPD_ACTVT WHERE NPD_ID = TO_NUMBER(:p_id) ORDER BY ACTVT_SEQ, ID",
        $bind
    ) ?: [];
    $logs = multiRec(
        "SELECT TO_CHAR(ID) AS ID, TO_CHAR(ACTVT_ID) AS ACTVT_ID, REMARKS, TO_CHAR(PERC_CMPLT) AS PERC, CHG_BY,
                TO_CHAR(CHG_ON, 'DD-Mon-YYYY HH:MI AM') AS ON_TXT
           FROM BCS_NPD_ACTVT_TRAN WHERE NPD_ID = TO_NUMBER(:p_id) ORDER BY BCS_NPD_ACTVT_TRAN.ID DESC",
        $bind
    ) ?: [];
    $docs = [];
    foreach (multiRec(
        "SELECT TO_CHAR(ID) AS ID, TO_CHAR(ACTVT_TRAN_ID) AS TRAN, DOC_DESC, DOC_PATH FROM BCS_NPD_ACTVT_TRAN_DOC
          WHERE NPD_ID = TO_NUMBER(:p_id) ORDER BY BCS_NPD_ACTVT_TRAN_DOC.ID",
        $bind
    ) ?: [] as $d) {
        $docs[$d['TRAN']][] = ['id' => $d['ID'], 'name' => eppNpdStr($d['DOC_DESC']) ?: basename(eppNpdStr($d['DOC_PATH']))];
    }
    $comments = multiRec(
        "SELECT TO_CHAR(ID) AS ID, TO_CHAR(ACTVT_TRAN_ID) AS TRAN, CMNT_DESC, CMNT_BY, TO_CHAR(CMNT_ON, 'DD-Mon-YYYY HH:MI AM') AS ON_TXT
           FROM BCS_NPD_ACTVT_TRAN_CMNT WHERE NPD_ID = TO_NUMBER(:p_id) ORDER BY BCS_NPD_ACTVT_TRAN_CMNT.ID",
        $bind
    ) ?: [];

    // By number, whatever the column's type.
    usort($stages, fn($x, $y) => (int)$x['STAG_SEQ'] <=> (int)$y['STAG_SEQ']);
    usort($acts, fn($x, $y) => (int)$x['ACTVT_SEQ'] <=> (int)$y['ACTVT_SEQ']);

    $owner = trim((string)$n['NPD_OWNER']);
    $viewers = eppNpdCodes($n['NPD_VIEWERS']);
    $status = trim((string)$n['STATUS']) ?: 'N';
    $me = mb_strtoupper(trim($empCode));
    $isMe = fn($code) => $code !== '' && mb_strtoupper($code) === $me;

    $codes = array_merge([$owner], $viewers);
    foreach ($stages as $s) {
        $codes = array_merge($codes, [trim((string)$s['STAG_OWNER'])], eppNpdCodes($s['STAG_VIEWERS']));
    }
    foreach ($acts as $a) {
        $codes = array_merge($codes, eppNpdCodes($a['ACTVT_OWNER']));
    }
    $codes = array_merge($codes, array_map(fn($l) => trim((string)$l['CHG_BY']), $logs), array_map(fn($c) => trim((string)$c['CMNT_BY']), $comments));
    $people = eppNpdNames(array_filter($codes, fn($c) => $c !== ''));
    $name = fn($code) => $people[trim((string)$code)] ?? trim((string)$code);

    $cmtOf = [];
    foreach ($comments as $c) {
        $cmtOf[$c['TRAN']][] = ['id' => $c['ID'], 'on' => (string)$c['ON_TXT'], 'by' => $name($c['CMNT_BY']), 'text' => eppNpdStr($c['CMNT_DESC'])];
    }
    $logOf = [];
    foreach ($logs as $l) {
        $logOf[$l['ACTVT_ID']][] = [
            'id' => $l['ID'], 'on' => (string)$l['ON_TXT'], 'by' => $name($l['CHG_BY']), 'remarks' => eppNpdStr($l['REMARKS']),
            'percent' => (float)$l['PERC'], 'docs' => $docs[$l['ID']] ?? [], 'comments' => $cmtOf[$l['ID']] ?? [],
        ];
    }
    $labelOf = [];
    $neededActs = [];
    $neededStages = [];
    foreach ($acts as $a) {
        $labelOf[$a['ID']] = eppNpdStr($a['ACTVT_LABEL']);
        $neededActs[trim((string)$a['STG_ACTVT_DPND'])] = true;
        $neededStages[trim((string)$a['STG_DPND'])] = true;
    }
    $actOf = [];
    $mine = false;
    foreach ($acts as $a) {
        $owners = eppNpdCodes($a['ACTVT_OWNER']);
        $own = (bool)array_filter($owners, $isMe);
        $mine = $mine || $own;
        $rows = $logOf[$a['ID']] ?? [];
        $dep = trim((string)$a['STG_ACTVT_DPND']);
        $actOf[$a['STG_ID']][] = [
            'id' => $a['ID'], 'seq' => trim((string)$a['ACTVT_SEQ']), 'label' => eppNpdStr($a['ACTVT_LABEL']), 'descr' => eppNpdStr($a['ACTVT_DESC']),
            'start' => (string)$a['START_ISO'], 'end' => (string)$a['END_ISO'], 'owners' => $owners,
            'status' => trim((string)$a['STATUS']) ?: 'N', 'stageDep' => trim((string)$a['STG_DPND']), 'activityDep' => $dep,
            'depLabel' => $labelOf[$dep] ?? '', 'percent' => $rows[0]['percent'] ?? 0,
            'canDelete' => $status === 'N' && !$rows && !isset($neededActs[$a['ID']]),
            'canLog' => $own && $status === 'T', 'logs' => $rows,
        ];
    }
    $outStages = [];
    $stageViewer = false;
    foreach ($stages as $s) {
        $sOwner = trim((string)$s['STAG_OWNER']);
        $sViewers = eppNpdCodes($s['STAG_VIEWERS']);
        $stageViewer = $stageViewer || (bool)array_filter($sViewers, $isMe);
        $mine = $mine || $isMe($sOwner) || $stageViewer;
        $list = $actOf[$s['ID']] ?? [];
        $outStages[] = [
            'id' => $s['ID'], 'seq' => trim((string)$s['STAG_SEQ']), 'label' => eppNpdStr($s['STAG_LABEL']), 'descr' => eppNpdStr($s['STAG_DESC']),
            'start' => (string)$s['START_ISO'], 'end' => (string)$s['END_ISO'], 'owner' => $sOwner, 'viewers' => $sViewers,
            'status' => trim((string)$s['STATUS']) ?: 'N', 'datesLocked' => (bool)$list || isset($neededStages[$s['ID']]),
            'canDelete' => $menuUser && $status === 'N' && !$list,
            'activities' => array_map(fn($a) => ['canDelete' => $menuUser && $a['canDelete']] + $a, $list),
        ];
    }
    if (!$menuUser && !$mine && !$isMe($owner) && !array_filter($viewers, $isMe)) {
        return null;
    }

    return [
        'id' => (string)$n['ID'], 'label' => eppNpdStr($n['PROD_LABEL']), 'descr' => eppNpdStr($n['PROD_DESCR']),
        'finent' => trim((string)$n['FINENT']), 'start' => (string)$n['START_ISO'], 'end' => (string)$n['END_ISO'],
        'owner' => $owner, 'viewers' => $viewers, 'status' => $status,
        'changedOn' => (string)$n['CHG_ON_TXT'], 'changedBy' => eppNpdStr($n['BY_NAME']), 'people' => (object)$people,
        'datesLocked' => (bool)$stages, 'canPublish' => $menuUser && $status === 'N' && (bool)$acts,
        'canComment' => $stageViewer && $status === 'T',
        'stages' => $outStages,
    ];
}

/** The record for a change, or a 404. */
function eppNpdNeed(string $id, string $empCode): array
{
    $record = eppNpdRecord($id, $empCode, true);
    if (!$record) {
        apiResponse(false, "This NPD wasn't found. Please reload the page.", null, 404);
    }
    return $record;
}

/**
 * Opens the product's "act_tran" task for an activity owner, unless it is open already. Returns whether one was opened.
 * One per owner and product (eppTaskRaise keeps one per record only). Doesn't commit.
 */
function eppNpdRaise(string $npdId, string $label, string $owner, string $empCode): bool
{
    $master = eppTaskMaster(EPP_NPD_TASK);
    if (!$master) {
        throw new RuntimeException("The task group " . EPP_NPD_TASK . " isn't set up in BCS_TASK_MASTER.");
    }
    $site = eppTaskSite();
    $tid = (string)$master['ID'];
    $by = mb_substr(mb_strtoupper($empCode), 0, 10);
    $old = multiRec(
        "SELECT TO_CHAR(ID) AS ID, STATUS FROM BCS_USER_TASKS
          WHERE TASK_ID = TO_NUMBER(:p_tid) AND TRAN_CODE = :p_code AND TRIM(EMP_CODE_FOR) = :p_for
          ORDER BY CASE WHEN STATUS = 'O' THEN 0 ELSE 1 END, BCS_USER_TASKS.ID DESC",
        [':p_tid' => $tid, ':p_code' => $npdId, ':p_for' => $owner]
    );
    if ($old && trim((string)$old[0]['STATUS']) === 'O') {
        return false;
    }
    $b = [
        ':p_tid' => $tid, ':p_by' => $by, ':p_days' => (int)($master['EXPIRY_DAYS'] ?? 0), ':p_code' => $npdId,
        ':p_desc' => mb_substr(mb_strtoupper($label), 0, 120), ':p_site' => $site, ':p_for' => $owner, ':p_new' => '',
    ];
    eppTaskExec(
        "INSERT INTO BCS_USER_TASKS (TASK_ID, CREATED_ON, CREATED_BY, EXPIRE_ON, STATUS, TRAN_CODE, TASK_TYPE, TRAN_DESC, SITE_CODE, EMP_CODE_FOR)
         VALUES (TO_NUMBER(:p_tid), SYSDATE, :p_by, TRUNC(SYSDATE) + :p_days, 'O', :p_code, 'A', :p_desc, :p_site, :p_for)
         RETURNING TO_CHAR(ID) INTO :p_new",
        $b,
        [':p_new']
    );
    $taskId = (string)$b[':p_new'];
    eppTaskLog($taskId, $tid, $npdId, $site, 'O', null, $empCode);
    $b = [':p_for' => $owner, ':p_id' => $taskId];
    eppTaskExec(
        "UPDATE BCS_USER_TASKS_LOG SET EMP_CODE_FOR = :p_for
          WHERE ID = (SELECT MAX(ID) FROM BCS_USER_TASKS_LOG WHERE USER_TASKID = TO_NUMBER(:p_id))",
        $b
    );
    return true;
}

/** Commits, or throws. */
function eppNpdCommit(): void
{
    global $sql___func___con;
    if (!oci_commit($sql___func___con)) {
        throw new RuntimeException(oci_error($sql___func___con)['message'] ?? 'Commit failed.');
    }
}
