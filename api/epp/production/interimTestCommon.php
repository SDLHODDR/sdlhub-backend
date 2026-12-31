<?php
/*
 * EPP > Production > Transaction > Interim Test (old intrm_test.php / intrm_test_sv.php / intrm_test_details.php): a sample of a
 * released work order sent to QC at a stage of production, with QC's results per specification.
 *
 *   BCS_WO_INTRM_TEST      ID (trigger), WORK_ORDER, REQUEST_LABEL (request for), REQUEST_DATE, STAGE (BCS_INTRM_STAGES),
 *                          DMSTC_EXPRT DOMESTIC / EXPERT (as stored by the old page: shown as Export), CNTNR_QTY, SMPL_QTY, UNIT,
 *                          SMPL_DATE, AR_NO, QC_TABLE, TASK_ID (its latest task), STATUS:
 *                            N new (Production) / I with QC / T pending authorization / A authorized.
 *   BCS_WO_INTRM_TEST_DET  its specifications (INTRM_ID): SPEC_CODE, EXPECTED_RESULT (BCS_QUALITY_SPECS'), ACTUAL_RESULT, TEST_DATE.
 *
 * Flow, as the old page. Authorizing a work order issue makes the BOM's interim tests of the operation (New, with their
 * specifications) and an "intrm_test_release" task for each; one can also be added here. Production fills the request and
 * sends it: the "intrm_test_release" task closes, "intrm_test" goes to QC (status I). QC enters the AR number and the actual
 * results (and may add a QC table's specifications or one more specification, or remove one) and sends it: "intrm_test" closes,
 * "intrm_test_conf" asks for authorization (status T). Authorizing sets it A; rejecting sends it back to QC (status I, the
 * "intrm_test" task again, for the one who sent it, with the reason).
 *
 * Changed from the old page:
 * - the request can only be changed while New, and the results only while with QC, by whoever holds its open task (the old
 *   page let anyone with the screen save the request at any status);
 * - Send also saves what is on the form; QC can send only with the AR number and every actual result filled in;
 * - a QC table's specifications are added straight to the list (no popup); a specification can't be added twice;
 * - quantities and dates are checked (in the chosen year), and the work order must be a released one of the company;
 * - the picker lists the year's tests by their request date (the old one went by the work order's date).
 */

require_once __DIR__ . "/workOrderCommon.php";
require_once __DIR__ . "/../vendor/vendorCommon.php"; // eppVndSizes

const EPP_IT_PROC = 'intrm_test.php';
const EPP_IT_SCREEN = 'Interim Test';
const EPP_IT_RELEASE = 'intrm_test_release';
const EPP_IT_QC = 'intrm_test';
const EPP_IT_CONF = 'intrm_test_conf';
const EPP_IT_STATUS = ['N' => 'New', 'I' => 'With QC', 'T' => 'Pending Authorization', 'A' => 'Authorized'];
const EPP_IT_DEST = ['DOMESTIC' => 'Domestic', 'EXPERT' => 'Export'];

/** 'edit' (the screen is in the menu), 'view' (holds one of its task types), or stops with 403. */
function eppItAccess(string $empCode, bool $needEdit = false): string
{
    $menu = multiRec(
        "SELECT 1 AS OK FROM BCS_USER_RIGHTS B
           JOIN BCS_PROFILE_MENU C ON C.PROFILE_ID = B.PROFILE_ID AND C.STATUS = 'A'
           JOIN BCS_SUBMENU F ON F.ID = C.SUB_MENU_ID AND F.STATUS = 'A'
          WHERE TRIM(B.USER_CODE) = :p_emp_code AND NVL(B.STATUS, 'A') = 'A' AND LOWER(TRIM(F.PROC)) LIKE :p_proc AND ROWNUM = 1",
        [':p_emp_code' => $empCode, ':p_proc' => EPP_IT_PROC . '%']
    );
    if ($menu) {
        return 'edit';
    }
    if (!$needEdit) {
        foreach ([EPP_IT_RELEASE, EPP_IT_QC, EPP_IT_CONF] as $g) {
            $m = eppTaskMaster($g);
            if ($m && eppTaskHasProfile((string)$m['ID'], $empCode)) {
                return 'view';
            }
        }
    }
    apiResponse(false, $needEdit ? "You can't change the " . EPP_IT_SCREEN . "." : "You don't have access to the " . EPP_IT_SCREEN . ".", null, 403);
}

/** Text column length of the two tables, or $default (0 when the column is a number). */
function eppItSize(string $table, string $col, int $default): int
{
    $n = eppVndSizes(['BCS_WO_INTRM_TEST', 'BCS_WO_INTRM_TEST_DET'])[$table][$col] ?? null;
    if (is_array($n)) {
        return 0;
    }
    return is_int($n) && $n > 0 ? $n : $default;
}

function eppItSizes(): array
{
    return [
        'requestFor' => eppItSize('BCS_WO_INTRM_TEST', 'REQUEST_LABEL', 100),
        'arNo'       => eppItSize('BCS_WO_INTRM_TEST', 'AR_NO', 10),
        'result'     => eppItSize('BCS_WO_INTRM_TEST_DET', 'ACTUAL_RESULT', 500),
    ];
}

/** Released work orders of the site with an issue (and $current): [{value, label}]. */
function eppItOrders(string $site, string $current = ''): array
{
    $b = [':p_site' => $site];
    if ($current !== '') {
        $b[':p_cur'] = $current;
    }
    return array_map(fn($r) => [
        'value' => eppWoTrim($r['WORK_ORDER']),
        'label' => eppWoTrim($r['WORK_ORDER']) . ' - ' . eppWoTrim($r['BOM_CODE']) . ' - ' . eppWoTrim($r['DESCR']),
    ], multiRec(
        "SELECT A.WORK_ORDER, A.BOM_CODE, C.DESCR
           FROM BCS_WORK_ORDER A JOIN BCS_BOM C ON C.BOM_CODE = A.BOM_CODE
          WHERE A.SITE_CODE = :p_site AND (A.STATUS = 'R'" . ($current !== '' ? " OR A.WORK_ORDER = :p_cur" : '') . ")
            AND EXISTS (SELECT 1 FROM BCS_WORK_ORDER_ISSUE B WHERE B.WORK_ORDER = A.WORK_ORDER)
          ORDER BY A.WORK_ORDER DESC",
        $b
    ) ?: []);
}

/** The form's lists: stages, units, QC tables. */
function eppItOptions(): array
{
    $opts = fn($rows) => array_map(fn($r) => ['value' => eppWoTrim($r['V']), 'label' => eppWoTrim($r['D'])], $rows ?: []);
    return [
        'stages'   => $opts(multiRec("SELECT STG_CODE AS V, STG_DESC AS D FROM BCS_INTRM_STAGES ORDER BY STG_DESC")),
        'units'    => $opts(multiRec("SELECT UNIT AS V, UNIT AS D FROM BCS_UOM WHERE STATUS = 'A' ORDER BY UNIT")),
        'dests'    => array_map(fn($k) => ['value' => $k, 'label' => EPP_IT_DEST[$k]], array_keys(EPP_IT_DEST)),
        'qcTables' => $opts(multiRec("SELECT QC_TABLE AS V, QC_TABLE || ' - ' || TABLE_DESCR AS D FROM BCS_QC_TABLES WHERE STATUS = 'A' ORDER BY 2")),
    ];
}

/** Active specifications not yet on the test: [{value, label}]. */
function eppItSpecOptions(string $id): array
{
    return array_map(fn($r) => ['value' => eppWoTrim($r['SPEC_CODE']), 'label' => eppWoTrim($r['SPEC_CODE']) . ' - ' . eppWoTrim($r['SPEC_DESCR'])], multiRec(
        "SELECT SPEC_CODE, SPEC_DESCR FROM BCS_QUALITY_SPECS
          WHERE STATUS = 'A' AND SPEC_CODE NOT IN (SELECT SPEC_CODE FROM BCS_WO_INTRM_TEST_DET WHERE INTRM_ID = TO_NUMBER(:p_id) AND SPEC_CODE IS NOT NULL)
          ORDER BY SPEC_CODE",
        [':p_id' => $id]
    ) ?: []);
}

function eppItRow(string $id): ?array
{
    if (!ctype_digit($id)) {
        return null;
    }
    return multiRec(
        "SELECT TO_CHAR(T.ID) AS ID, T.WORK_ORDER, TO_CHAR(T.REQUEST_DATE, 'YYYY-MM-DD') AS REQ_ISO, T.REQUEST_LABEL, T.STAGE, T.DMSTC_EXPRT,
                T.CNTNR_QTY, T.SMPL_QTY, T.UNIT, TO_CHAR(T.SMPL_DATE, 'YYYY-MM-DD') AS SMPL_ISO, T.AR_NO, T.QC_TABLE, NVL(T.STATUS, 'N') AS STATUS,
                W.SITE_CODE, W.ITEM_CODE, W.BOM_CODE,
                (SELECT MAX(B.DESCR) FROM BCS_BOM B WHERE B.BOM_CODE = W.BOM_CODE) AS BOM_DESCR,
                (SELECT MAX(I.DESCR) FROM BCS_ITEM I WHERE I.ITEM_CODE = W.ITEM_CODE) AS ITEM_DESCR,
                (SELECT MAX(S.STG_DESC) FROM BCS_INTRM_STAGES S WHERE S.STG_CODE = T.STAGE) AS STG_DESC
           FROM BCS_WO_INTRM_TEST T LEFT JOIN BCS_WORK_ORDER W ON W.WORK_ORDER = T.WORK_ORDER
          WHERE T.ID = TO_NUMBER(:p_id)",
        [':p_id' => $id]
    )[0] ?? null;
}

/** Its specifications: [{ id, specCode, descr, expected, actual }]. */
function eppItSpecs(string $id): array
{
    return array_map(fn($r) => [
        'id' => (string)$r['ID'], 'specCode' => eppWoTrim($r['SPEC_CODE']), 'descr' => eppWoTrim($r['SPEC_DESCR']),
        'expected' => eppWoTrim($r['EXPECTED_RESULT']), 'actual' => eppWoTrim($r['ACTUAL_RESULT']),
    ], multiRec(
        "SELECT TO_CHAR(D.ID) AS ID, D.SPEC_CODE, D.EXPECTED_RESULT, D.ACTUAL_RESULT,
                (SELECT MAX(S.SPEC_DESCR) FROM BCS_QUALITY_SPECS S WHERE S.SPEC_CODE = D.SPEC_CODE) AS SPEC_DESCR
           FROM BCS_WO_INTRM_TEST_DET D WHERE D.INTRM_ID = TO_NUMBER(:p_id) ORDER BY D.ID",
        [':p_id' => $id]
    ) ?: []);
}

/** The open task of a type for the test, as eppTaskLoad gives it (canDecide: this user may act on it), or null. */
function eppItOpenTask(string $group, string $id, string $empCode): ?array
{
    $m = eppTaskMaster($group);
    if (!$m) {
        return null;
    }
    $tid = (string)(multiRec(
        "SELECT TO_CHAR(MAX(ID)) AS ID FROM BCS_USER_TASKS WHERE TASK_ID = :p_tid AND TRAN_CODE = :p_code AND STATUS = 'O'",
        [':p_tid' => $m['ID'], ':p_code' => $id]
    )[0]['ID'] ?? '');
    return $tid === '' ? null : eppTaskLoad($tid, $empCode);
}

/**
 * What the user may do with the test: 'request' (change and send the request: New, from the screen or the release task),
 * 'results' (QC: with QC and holding its "intrm_test" task), or ''.
 */
function eppItCan(?array $r, string $empCode, string $access): string
{
    if (!$r) {
        return $access === 'edit' ? 'request' : '';
    }
    if (eppWoTrim($r['SITE_CODE']) !== eppTaskSite()) {
        return '';
    }
    $st = eppWoTrim($r['STATUS']);
    if ($st === 'N') {
        $t = eppItOpenTask(EPP_IT_RELEASE, (string)$r['ID'], $empCode);
        return $access === 'edit' || ($t && $t['canDecide']) ? 'request' : '';
    }
    if ($st === 'I') {
        $t = eppItOpenTask(EPP_IT_QC, (string)$r['ID'], $empCode);
        return $t && $t['canDecide'] ? 'results' : '';
    }
    return '';
}

/** The test for the page, or null. */
function eppItLoad(string $id, string $empCode, string $access): ?array
{
    $r = eppItRow($id);
    if (!$r) {
        return null;
    }
    $st = eppWoTrim($r['STATUS']);
    $can = eppItCan($r, $empCode, $access);
    $num = fn($v) => $v === null ? '' : eppPoNumText($v);
    $item = eppWoTrim($r['ITEM_CODE']);
    return [
        'test' => [
            'id'         => (string)$r['ID'],
            'site'       => eppWoTrim($r['SITE_CODE']),
            'workOrder'  => eppWoTrim($r['WORK_ORDER']),
            'orderLabel' => eppWoTrim($r['WORK_ORDER']) . ' - ' . eppWoTrim($r['BOM_CODE']) . ' - ' . eppWoTrim($r['BOM_DESCR']),
            'itemName'   => $item === '' ? '' : "{$item} - " . eppWoTrim($r['ITEM_DESCR']),
            'requestFor' => eppWoTrim($r['REQUEST_LABEL']),
            'date'       => (string)$r['REQ_ISO'],
            'stage'      => eppWoTrim($r['STAGE']),
            'stageText'  => eppWoTrim($r['STG_DESC']),
            'dest'       => eppWoTrim($r['DMSTC_EXPRT']),
            'containerQty' => $num($r['CNTNR_QTY']),
            'sampleQty'  => $num($r['SMPL_QTY']),
            'unit'       => eppWoTrim($r['UNIT']),
            'sampleDate' => (string)$r['SMPL_ISO'],
            'arNo'       => eppWoTrim($r['AR_NO']),
            'qcTable'    => eppWoTrim($r['QC_TABLE']),
            'status'     => $st,
            'statusText' => EPP_IT_STATUS[$st] ?? $st,
        ],
        'can'      => $can,
        'specs'    => eppItSpecs($id),
        'specOpts' => $can === 'results' ? eppItSpecOptions($id) : [],
    ];
}

/** The site's tests of the chosen year for the picker, latest first. */
function eppItList(string $site): array
{
    [, $fr, $to] = eppAdiYear();
    if ($fr === '' || $to === '') {
        return [];
    }
    return array_map(fn($r) => [
        'value' => (string)$r['ID'],
        'label' => eppWoTrim($r['WORK_ORDER']) . ' - ' . eppWoTrim($r['REQUEST_LABEL']),
    ], multiRec(
        "SELECT TO_CHAR(T.ID) AS ID, T.WORK_ORDER, T.REQUEST_LABEL
           FROM BCS_WO_INTRM_TEST T JOIN BCS_WORK_ORDER W ON W.WORK_ORDER = T.WORK_ORDER
          WHERE W.SITE_CODE = :p_site AND T.REQUEST_DATE BETWEEN TO_DATE(:p_fr, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD')
          ORDER BY T.ID DESC",
        [':p_site' => $site, ':p_fr' => $fr, ':p_to' => $to]
    ) ?: []);
}

/** The site's tests of a month (the table view). */
function eppItMonth(string $site, string $month): array
{
    return array_map(fn($r) => [
        'id'         => (string)$r['ID'],
        'date'       => (string)$r['REQ_ISO'],
        'workOrder'  => eppWoTrim($r['WORK_ORDER']),
        'requestFor' => eppWoTrim($r['REQUEST_LABEL']),
        'stage'      => eppWoTrim($r['STG_DESC']),
        'dest'       => EPP_IT_DEST[eppWoTrim($r['DMSTC_EXPRT'])] ?? eppWoTrim($r['DMSTC_EXPRT']),
        'arNo'       => eppWoTrim($r['AR_NO']),
        'status'     => eppWoTrim($r['STATUS']),
        'statusText' => EPP_IT_STATUS[eppWoTrim($r['STATUS'])] ?? eppWoTrim($r['STATUS']),
    ], multiRec(
        "SELECT TO_CHAR(T.ID) AS ID, TO_CHAR(T.REQUEST_DATE, 'YYYY-MM-DD') AS REQ_ISO, T.WORK_ORDER, T.REQUEST_LABEL, T.DMSTC_EXPRT, T.AR_NO,
                NVL(T.STATUS, 'N') AS STATUS, (SELECT MAX(S.STG_DESC) FROM BCS_INTRM_STAGES S WHERE S.STG_CODE = T.STAGE) AS STG_DESC
           FROM BCS_WO_INTRM_TEST T JOIN BCS_WORK_ORDER W ON W.WORK_ORDER = T.WORK_ORDER
          WHERE W.SITE_CODE = :p_site AND TRUNC(T.REQUEST_DATE, 'MM') = TO_DATE(:p_mon, 'YYYY-MM')
          ORDER BY T.REQUEST_DATE DESC, T.ID DESC",
        [':p_site' => $site, ':p_mon' => $month]
    ) ?: []);
}

/** Locks the test for a change and checks what the user may do. Returns its row. */
function eppItLock(string $id, string $empCode, string $access, string $need): array
{
    $b = [':p_id' => $id];
    if (!ctype_digit($id) || eppTaskExec("UPDATE BCS_WO_INTRM_TEST SET STATUS = STATUS WHERE ID = TO_NUMBER(:p_id)", $b) !== 1) {
        apiResponse(false, "This interim test wasn't found.", null, 404);
    }
    $r = eppItRow($id);
    if (eppWoTrim($r['SITE_CODE']) !== eppTaskSite()) {
        apiResponse(false, "This interim test belongs to " . eppWoTrim($r['SITE_CODE']) . ". Please choose that company.", null, 400);
    }
    if (eppItCan($r, $empCode, $access) !== $need) {
        $st = eppWoTrim($r['STATUS']);
        apiResponse(false, "This interim test is " . (EPP_IT_STATUS[$st] ?? $st) . ($need === 'results'
            ? (in_array($st, ['I'], true) ? " and its QC task isn't yours." : ": its results can't be changed.")
            : ($st === 'N' ? " and you can't change it." : ": it can't be changed.")), null, 409);
    }
    return $r;
}

/** Closes the test's open task of a type (status C), as the old Send did. */
function eppItCloseTask(string $group, string $id, string $site, string $empCode): ?string
{
    $m = eppTaskMaster($group);
    if (!$m) {
        return null;
    }
    $last = null;
    foreach (multiRec(
        "SELECT TO_CHAR(ID) AS ID FROM BCS_USER_TASKS WHERE TASK_ID = :p_tid AND TRAN_CODE = :p_code AND STATUS = 'O'",
        [':p_tid' => $m['ID'], ':p_code' => $id]
    ) ?: [] as $t) {
        $b = [':p_by' => mb_substr(mb_strtoupper($empCode), 0, 20), ':p_id' => (string)$t['ID']];
        if (eppTaskExec("UPDATE BCS_USER_TASKS SET STATUS = 'C', AUTH_BY = :p_by, AUTH_ON = SYSDATE WHERE ID = TO_NUMBER(:p_id) AND STATUS = 'O'", $b)) {
            eppTaskLog((string)$t['ID'], (string)$m['ID'], $id, $site, 'C', null, $empCode);
            $last = (string)$t['ID'];
        }
    }
    return $last;
}

/** Raises the next task for the test ("item - work order - request for", the item's series) and stores it on the test. */
function eppItRaise(string $group, array $r, string $status, ?string $ref, string $empCode): string
{
    $desc = eppWoTrim($r['ITEM_CODE']) . ' - ' . eppWoTrim($r['WORK_ORDER']) . ' - ' . eppWoTrim($r['REQUEST_LABEL']);
    $tid = eppTaskRaise($group, (string)$r['ID'], $desc, $empCode);
    if ($tid === null) {
        eppAdiFail("The \"{$group}\" task isn't set up (BCS_TASK_MASTER).");
    }
    $ser = eppWoTrim(multiRec(
        "SELECT MAX(ITEM_SER) AS S FROM BCS_SITE_ITEMS WHERE ITEM_CODE = :p_i AND SITE_CODE = :p_s",
        [':p_i' => eppWoTrim($r['ITEM_CODE']), ':p_s' => eppWoTrim($r['SITE_CODE'])]
    )[0]['S'] ?? '');
    eppWoTaskMore($tid, $ser, $ref);
    $b = [':p_tid' => $tid, ':p_st' => $status, ':p_id' => (string)$r['ID']];
    eppTaskExec("UPDATE BCS_WO_INTRM_TEST SET TASK_ID = TO_NUMBER(:p_tid), STATUS = :p_st WHERE ID = TO_NUMBER(:p_id)", $b);
    return $tid;
}

/** "intrm_test_conf" may be decided: pending, from the test's company. Returns its row. */
function eppItCheckDecide(string $id): array
{
    $r = eppItRow($id);
    if (!$r) {
        apiResponse(false, "This interim test no longer exists.", null, 404);
    }
    $st = eppWoTrim($r['STATUS']);
    if ($st !== 'T') {
        apiResponse(false, "This interim test is " . (EPP_IT_STATUS[$st] ?? $st) . ", not pending authorization.", null, 409);
    }
    $site = eppWoTrim($r['SITE_CODE']);
    if ($site !== eppTaskSite()) {
        apiResponse(false, "This interim test belongs to {$site}. Please choose that company to authorize it.", null, 400);
    }
    return $r;
}

/**
 * "intrm_test_conf" was decided: authorized sets the test A; rejected sends it back to QC (status I) with the "intrm_test" task
 * again, for the one who sent it, with the reason. Runs in the caller's transaction.
 */
function eppItDecided(array $r, string $decision, string $remarks, array $task, string $empCode): void
{
    $b = [':p_id' => (string)$r['ID']];
    if ($decision === 'C') {
        eppTaskExec("UPDATE BCS_WO_INTRM_TEST SET STATUS = 'A' WHERE ID = TO_NUMBER(:p_id) AND STATUS = 'T'", $b);
        return;
    }
    $tid = eppItRaise(EPP_IT_QC, $r, 'I', $task['id'], $empCode);
    $tb = [
        ':p_for' => $task['createdBy'] === '' ? null : mb_substr($task['createdBy'], 0, 10),
        ':p_rem' => mb_substr(mb_strtoupper($remarks), 0, 200), ':p_id' => $tid,
    ];
    eppTaskExec("UPDATE BCS_USER_TASKS SET EMP_CODE_FOR = :p_for, REMARKS = :p_rem WHERE ID = TO_NUMBER(:p_id)", $tb);
}
