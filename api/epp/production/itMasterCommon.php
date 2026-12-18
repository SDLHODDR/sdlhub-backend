<?php
/*
 * EPP > Production > Masters > Interim Test Master (menu edit_intrm_test_mst.php, task "intrm_test_mst"; no old page in
 * the code copies): the interim test templates. A BOM operation lists templates (BCS_BOM_INTRM_TEST); when a work order's
 * operation is issued each one becomes the order's interim test (woIssueCommon.php eppWiInterimTests: dated the
 * authorization date + NO_OF_DAYS, with the template's specifications and expected results).
 *
 *   BCS_INTRM_TEST      ID (trigger), REQUEST_LABEL (Request For), STAGE (BCS_INTRM_STAGES), DMSTC_EXPRT (DOMESTIC / EXPERT
 *                       = Export), CNTNR_QTY (text), SMPL_QTY (3 decimals), UNIT, QC_TABLE (last one added), REMARKS,
 *                       NO_OF_DAYS, STATUS N not sent / T pending authorization / A authorized, CHG_ON / CHG_BY.
 *   BCS_INTRM_TEST_DET  ID (trigger), INTRM_ID, SPEC_CODE (BCS_QUALITY_SPECS), EXPECTED_RESULT, CHG_ON / CHG_BY.
 *
 * Built from the old Interim Test form (intrm_test.php, the same fields without the work order) and the masters' rule:
 * any change (the template or its specifications) sets it Not Sent and takes back a request still open; Send For
 * Authorization raises the "intrm_test_mst" task for the whole template; authorizing sets A, rejecting N.
 */

require_once __DIR__ . "/workOrderCommon.php"; // eppItemAccess, eppTaskExec, eppTaskRaise / Withdraw, eppAdi*, eppWo*
require_once __DIR__ . "/../vendor/vendorCommon.php"; // eppVndSizes

const EPP_IMT_PROC = 'edit_intrm_test_mst.php';
const EPP_IMT_SCREEN = 'Interim Test Master';
const EPP_IMT_TASK = 'intrm_test_mst';
const EPP_IMT_STATUS = ['N' => 'Not Sent', 'T' => 'Pending Authorization', 'A' => 'Authorized'];
const EPP_IMT_DEST = ['DOMESTIC' => 'Domestic', 'EXPERT' => 'Export'];

/** 'edit' (menu), 'view' (holds the authorization task), or stops with 403. */
function eppImtAccess(string $empCode, bool $needEdit = false): string
{
    return eppItemAccess($empCode, EPP_IMT_PROC, EPP_IMT_SCREEN, EPP_IMT_TASK, $needEdit);
}

function eppImtStatus($v): string
{
    $s = strtoupper(trim((string)$v));
    return isset(EPP_IMT_STATUS[$s]) ? $s : 'N';
}

/** Field sizes for the form. */
function eppImtSizes(): array
{
    $s = eppVndSizes(['BCS_INTRM_TEST', 'BCS_INTRM_TEST_DET']);
    $n = fn($t, $c, $d) => is_int($s[$t][$c] ?? null) && $s[$t][$c] > 0 ? $s[$t][$c] : $d;
    return [
        'label'        => $n('BCS_INTRM_TEST', 'REQUEST_LABEL', 100),
        'containerQty' => $n('BCS_INTRM_TEST', 'CNTNR_QTY', 25),
        'remarks'      => $n('BCS_INTRM_TEST', 'REMARKS', 100),
        'expected'     => $n('BCS_INTRM_TEST_DET', 'EXPECTED_RESULT', 500),
    ];
}

/** { stages, dests, units, qcTables } for the form. */
function eppImtOptions(): array
{
    $opts = fn($rows) => array_map(fn($r) => ['value' => eppWoTrim($r['V']), 'label' => eppWoTrim($r['D'])], $rows ?: []);
    return [
        'stages'   => $opts(multiRec("SELECT STG_CODE AS V, STG_DESC AS D FROM BCS_INTRM_STAGES ORDER BY STG_DESC")),
        'dests'    => array_map(fn($k) => ['value' => $k, 'label' => EPP_IMT_DEST[$k]], array_keys(EPP_IMT_DEST)),
        'units'    => $opts(multiRec("SELECT UNIT AS V, UNIT AS D FROM BCS_UOM WHERE STATUS = 'A' ORDER BY UNIT")),
        'qcTables' => $opts(multiRec("SELECT QC_TABLE AS V, QC_TABLE || ' - ' || TABLE_DESCR AS D FROM BCS_QC_TABLES WHERE STATUS = 'A' ORDER BY 2")),
    ];
}

/** Every template: [{ id, code, label, ...fields, status, statusText, specs, sent, changedOn, changedBy, changedKey }]. */
function eppImtList(string $id = ''): array
{
    $b = [];
    $where = '';
    if ($id !== '') {
        $where = 'WHERE T.ID = TO_NUMBER(:p_id)';
        $b[':p_id'] = $id;
    }
    $master = eppTaskMaster(EPP_IMT_TASK);
    $sentSql = $master
        ? "(SELECT COUNT(1) FROM BCS_USER_TASKS U WHERE U.TASK_ID = " . (int)$master['ID'] . " AND U.TRAN_CODE = TO_CHAR(T.ID) AND U.STATUS = 'O')"
        : "0";
    return array_map(function ($r) {
        $t = fn($k) => eppWoTrim($r[$k] ?? '');
        $status = eppImtStatus($r['STATUS']);
        return [
            'id'           => $t('ID'),
            'code'         => $t('ID'),
            'label'        => $t('REQUEST_LABEL'),
            'stage'        => $t('STAGE'),
            'stageText'    => $t('STG_DESC') ?: $t('STAGE'),
            'dest'         => $t('DMSTC_EXPRT'),
            'destText'     => EPP_IMT_DEST[$t('DMSTC_EXPRT')] ?? $t('DMSTC_EXPRT'),
            'containerQty' => $t('CNTNR_QTY'),
            'sampleQty'    => eppPoNumText($r['SMPL_QTY']),
            'unit'         => $t('UNIT'),
            'qcTable'      => $t('QC_TABLE'),
            'remarks'      => $t('REMARKS'),
            'days'         => eppPoNumText($r['DAYS']),
            'status'       => $status,
            'statusText'   => EPP_IMT_STATUS[$status],
            'specs'        => (int)$r['SPECS'],
            'sent'         => (int)$r['SENT'] > 0,
            'changedOn'    => $t('CHG_ON_TXT'),
            'changedBy'    => $t('BY_NAME'),
            'changedKey'   => $t('CHG_KEY'),
        ];
    }, multiRec(
        "SELECT TO_CHAR(T.ID) AS ID, T.REQUEST_LABEL, T.STAGE, S.STG_DESC, T.DMSTC_EXPRT, T.CNTNR_QTY, " . eppWoNum('T.SMPL_QTY') . " AS SMPL_QTY,
                T.UNIT, T.QC_TABLE, T.REMARKS, " . eppWoNum('T.NO_OF_DAYS') . " AS DAYS, T.STATUS,
                (SELECT COUNT(1) FROM BCS_INTRM_TEST_DET D WHERE D.INTRM_ID = T.ID) AS SPECS, {$sentSql} AS SENT,
                TO_CHAR(T.CHG_ON, 'DD-Mon-YYYY HH:MI AM') AS CHG_ON_TXT, TO_CHAR(T.CHG_ON, 'YYYYMMDDHH24MISS') AS CHG_KEY,
                NVL(GET_EMP_NAME(T.CHG_BY), T.CHG_BY) AS BY_NAME
           FROM BCS_INTRM_TEST T
           LEFT JOIN (SELECT STG_CODE, MAX(STG_DESC) AS STG_DESC FROM BCS_INTRM_STAGES GROUP BY STG_CODE) S ON S.STG_CODE = T.STAGE
           {$where}
          ORDER BY T.REQUEST_LABEL, T.ID",
        $b
    ) ?: []);
}

/** A template's specifications: [{ id, specCode, descr, expected }]. */
function eppImtSpecs(string $id): array
{
    return array_map(fn($r) => [
        'id'       => $r['ID'],
        'specCode' => eppWoTrim($r['SPEC_CODE']),
        'descr'    => eppWoTrim($r['SPEC_DESCR']),
        'expected' => eppWoTrim($r['EXPECTED_RESULT']),
    ], multiRec(
        "SELECT TO_CHAR(D.ID) AS ID, D.SPEC_CODE, S.SPEC_DESCR, D.EXPECTED_RESULT
           FROM BCS_INTRM_TEST_DET D LEFT JOIN BCS_QUALITY_SPECS S ON S.SPEC_CODE = D.SPEC_CODE
          WHERE D.INTRM_ID = TO_NUMBER(:p_id) ORDER BY D.SPEC_CODE, D.ID",
        [':p_id' => $id]
    ) ?: []);
}

/** Active specifications not on the template yet: [{value, label}]. */
function eppImtSpecOptions(string $id): array
{
    return array_map(fn($r) => ['value' => eppWoTrim($r['SPEC_CODE']), 'label' => eppWoTrim($r['SPEC_CODE']) . ' - ' . eppWoTrim($r['SPEC_DESCR'])], multiRec(
        "SELECT SPEC_CODE, SPEC_DESCR FROM BCS_QUALITY_SPECS
          WHERE STATUS = 'A' AND SPEC_CODE NOT IN (SELECT SPEC_CODE FROM BCS_INTRM_TEST_DET WHERE INTRM_ID = TO_NUMBER(:p_id) AND SPEC_CODE IS NOT NULL)
          ORDER BY SPEC_CODE",
        [':p_id' => $id]
    ) ?: []);
}

/** One template with its specifications: { test, specs, specOpts } or null. */
function eppImtLoad(string $id): ?array
{
    if (!ctype_digit($id)) {
        return null;
    }
    $t = eppImtList($id)[0] ?? null;
    return $t ? ['test' => $t, 'specs' => eppImtSpecs($id), 'specOpts' => eppImtSpecOptions($id)] : null;
}

/** The template was changed: to be sent (again), and an open request is taken back. Doesn't commit. */
function eppImtChanged(string $id, string $empCode): void
{
    $b = [':p_id' => $id, ':p_by' => eppItemBy($empCode, 'BCS_INTRM_TEST', 'CHG_BY')];
    eppTaskExec("UPDATE BCS_INTRM_TEST SET STATUS = 'N', CHG_ON = SYSDATE, CHG_BY = :p_by WHERE ID = TO_NUMBER(:p_id)", $b);
    eppTaskWithdraw(EPP_IMT_TASK, $id, 'CHANGED AFTER SENDING, SEND AGAIN', $empCode);
}

/* ---------- the "intrm_test_mst" task (tasks/decideEppTask.php) ---------- */

/** Stops unless the template is pending authorization. */
function eppImtCheckDecide(string $id): void
{
    $r = ctype_digit($id) ? multiRec("SELECT STATUS FROM BCS_INTRM_TEST WHERE ID = TO_NUMBER(:p_id)", [':p_id' => $id]) : [];
    if (!$r) {
        apiResponse(false, "This interim test no longer exists.", null, 404);
    }
    if (eppImtStatus($r[0]['STATUS']) !== 'T') {
        apiResponse(false, "This interim test isn't pending authorization.", null, 409);
    }
}

/** Authorize ('C'): A. Reject ('X'): back to Not Sent. Runs inside the caller's transaction. */
function eppImtDecided(string $id, string $decision, string $empCode): void
{
    $b = [':p_id' => $id];
    $set = $decision === 'C' ? "STATUS = 'A'" : "STATUS = 'N'";
    if (eppTaskExec("UPDATE BCS_INTRM_TEST SET {$set} WHERE ID = TO_NUMBER(:p_id) AND STATUS = 'T'", $b) !== 1) {
        global $sql___func___con;
        oci_rollback($sql___func___con);
        apiResponse(false, "This interim test isn't pending authorization any more. Please reload.", null, 409);
    }
}
