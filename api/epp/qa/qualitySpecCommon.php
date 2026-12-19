<?php
/*
 * EPP > QA > Masters > QC Specification (old quality_specs.php; task "quality_spec", PROG_URL edit_quality_specs.php):
 * the quality specifications that QC tables, interim tests and item specs pick (only STATUS A ones).
 *
 *   BCS_QUALITY_SPECS   SPEC_CODE (5, typed, fixed once saved), SPEC_TYPE (BCS_QC_SPEC_TYPE.QSPT_CODE), SPEC_DESCR (50),
 *                       EXPECTED_RESULT (500), STATUS N not sent / T pending authorization / A authorized, CHG_ON / CHG_BY.
 *   BCS_QC_SPECS_TECH   the technical specification: ID (trigger), SPEC_CODE, UDF_SEQ (2 digits), UDF_LBL (label),
 *                       UDF_ALIAS (1 letter, unique in the spec), UNIT (BCS_UOM), STATUS A, CHG_ON / CHG_BY.
 *
 * The old page saved straight to A. Now, as the other masters with a task: any change (the spec or its technical
 * rows) sets it Not Sent and takes back an open request; Send For Authorization raises "quality_spec" for the
 * whole spec; authorizing sets A, rejecting N.
 */

require_once __DIR__ . "/../item/itemCommon.php"; // eppItemAccess, eppItemBy; eppTaskFlow
require_once __DIR__ . "/../vendor/vendorCommon.php"; // eppVndSizes, eppVndOpenTask

const EPP_QSP_PROC = 'quality_specs.php';
const EPP_QSP_SCREEN = 'QC Specification';
const EPP_QSP_TASK = 'quality_spec';
const EPP_QSP_STATUS = ['N' => 'Not Sent', 'T' => 'Pending Authorization', 'A' => 'Authorized'];

/** 'edit' (menu), 'view' (holds the authorization task), or stops with 403. */
function eppQspAccess(string $empCode, bool $needEdit = false): string
{
    return eppItemAccess($empCode, EPP_QSP_PROC, EPP_QSP_SCREEN, EPP_QSP_TASK, $needEdit);
}

function eppQspT($v): string
{
    return trim(preg_replace('/\s+/u', ' ', (string)($v ?? '')));
}

function eppQspStatus($v): string
{
    $s = strtoupper(trim((string)$v));
    return isset(EPP_QSP_STATUS[$s]) ? $s : 'N';
}

/** Field sizes for the form. */
function eppQspSizes(): array
{
    $s = eppVndSizes(['BCS_QUALITY_SPECS', 'BCS_QC_SPECS_TECH']);
    $n = fn($t, $c, $d) => is_int($s[$t][$c] ?? null) && $s[$t][$c] > 0 ? $s[$t][$c] : $d;
    return [
        'code'     => $n('BCS_QUALITY_SPECS', 'SPEC_CODE', 5),
        'descr'    => $n('BCS_QUALITY_SPECS', 'SPEC_DESCR', 50),
        'expected' => $n('BCS_QUALITY_SPECS', 'EXPECTED_RESULT', 500),
        'type'     => $n('BCS_QUALITY_SPECS', 'SPEC_TYPE', 15),
        'label'    => $n('BCS_QC_SPECS_TECH', 'UDF_LBL', 100),
        'alias'    => 1, // the old page's rule (column is wider)
        'seq'      => 2,
    ];
}

/** { types, units } for the form. */
function eppQspOptions(): array
{
    $opts = fn($rows) => array_map(fn($r) => ['value' => eppQspT($r['V']), 'label' => eppQspT($r['D'])], $rows ?: []);
    return [
        'types' => $opts(multiRec("SELECT QSPT_CODE AS V, MAX(QSPT_DESC) AS D FROM BCS_QC_SPEC_TYPE WHERE QSPT_CODE IS NOT NULL GROUP BY QSPT_CODE ORDER BY 2")),
        'units' => $opts(multiRec("SELECT UNIT AS V, UNIT || ' - ' || DESCR AS D FROM BCS_UOM WHERE STATUS = 'A' ORDER BY DESCR")),
    ];
}

/** Every spec (or one): [{ code, descr, type, typeText, expected, status, statusText, tech, sent, changedOn / By / Key }]. */
function eppQspList(string $code = ''): array
{
    $b = [];
    $where = '';
    if ($code !== '') {
        $where = 'WHERE TRIM(Q.SPEC_CODE) = :p_code';
        $b[':p_code'] = $code;
    }
    $master = eppTaskMaster(EPP_QSP_TASK);
    $sentSql = $master
        ? "(SELECT COUNT(1) FROM BCS_USER_TASKS U WHERE U.TASK_ID = " . (int)$master['ID'] . " AND TRIM(U.TRAN_CODE) = TRIM(Q.SPEC_CODE) AND U.STATUS = 'O')"
        : "0";
    return array_map(function ($r) {
        $t = fn($k) => eppQspT($r[$k] ?? '');
        $status = eppQspStatus($r['STATUS']);
        return [
            'code'       => $t('SPEC_CODE'),
            'descr'      => $t('SPEC_DESCR'),
            'type'       => $t('SPEC_TYPE'),
            'typeText'   => $t('TYPE_DESC') ?: $t('SPEC_TYPE'),
            'expected'   => $t('EXPECTED_RESULT'),
            'status'     => $status,
            'statusText' => EPP_QSP_STATUS[$status],
            'tech'       => (int)$r['TECH'],
            'sent'       => (int)$r['SENT'] > 0,
            'changedOn'  => $t('CHG_ON_TXT'),
            'changedBy'  => $t('BY_NAME'),
            'changedKey' => $t('CHG_KEY'),
        ];
    }, multiRec(
        "SELECT Q.SPEC_CODE, Q.SPEC_DESCR, Q.SPEC_TYPE, T.TYPE_DESC, Q.EXPECTED_RESULT, Q.STATUS,
                (SELECT COUNT(1) FROM BCS_QC_SPECS_TECH X WHERE X.SPEC_CODE = Q.SPEC_CODE) AS TECH, {$sentSql} AS SENT,
                TO_CHAR(Q.CHG_ON, 'DD-Mon-YYYY HH:MI AM') AS CHG_ON_TXT, TO_CHAR(Q.CHG_ON, 'YYYYMMDDHH24MISS') AS CHG_KEY,
                NVL(GET_EMP_NAME(Q.CHG_BY), Q.CHG_BY) AS BY_NAME
           FROM BCS_QUALITY_SPECS Q
           LEFT JOIN (SELECT QSPT_CODE, MAX(QSPT_DESC) AS TYPE_DESC FROM BCS_QC_SPEC_TYPE GROUP BY QSPT_CODE) T ON T.QSPT_CODE = Q.SPEC_TYPE
           {$where}
          ORDER BY Q.SPEC_CODE",
        $b
    ) ?: []);
}

/** The spec's technical specification: [{ id, seq, label, alias, unit }], by sequence. */
function eppQspTech(string $code): array
{
    return array_map(fn($r) => [
        'id'    => $r['ID'],
        'seq'   => eppQspT($r['UDF_SEQ']),
        'label' => eppQspT($r['UDF_LBL']),
        'alias' => eppQspT($r['UDF_ALIAS']),
        'unit'  => eppQspT($r['UNIT']),
    ], multiRec(
        "SELECT TO_CHAR(ID) AS ID, TO_CHAR(UDF_SEQ) AS UDF_SEQ, UDF_LBL, UDF_ALIAS, UNIT FROM BCS_QC_SPECS_TECH
          WHERE TRIM(SPEC_CODE) = :p_code ORDER BY UDF_SEQ, ID",
        [':p_code' => $code]
    ) ?: []);
}

/** One spec with its technical rows: { spec, tech } or null. */
function eppQspLoad(string $code): ?array
{
    $code = trim($code);
    if ($code === '') {
        return null;
    }
    $s = eppQspList($code)[0] ?? null;
    return $s ? ['spec' => $s, 'tech' => eppQspTech($code)] : null;
}

/** The spec was changed: to be sent (again), an open request taken back. Doesn't commit. */
function eppQspChanged(string $code, string $empCode): void
{
    $b = [':p_code' => $code, ':p_by' => eppItemBy($empCode, 'BCS_QUALITY_SPECS', 'CHG_BY')];
    eppTaskExec("UPDATE BCS_QUALITY_SPECS SET STATUS = 'N', CHG_ON = SYSDATE, CHG_BY = :p_by WHERE TRIM(SPEC_CODE) = :p_code", $b);
    eppTaskWithdraw(EPP_QSP_TASK, $code, 'CHANGED AFTER SENDING, SEND AGAIN', $empCode);
}

/* ---------- the "quality_spec" task (tasks/decideEppTask.php) ---------- */

/** Stops unless the spec is pending authorization. */
function eppQspCheckDecide(string $code): void
{
    $r = multiRec("SELECT STATUS FROM BCS_QUALITY_SPECS WHERE TRIM(SPEC_CODE) = :p_code", [':p_code' => trim($code)]);
    if (!$r) {
        apiResponse(false, "This specification no longer exists.", null, 404);
    }
    if (eppQspStatus($r[0]['STATUS']) !== 'T') {
        apiResponse(false, "This specification isn't pending authorization.", null, 409);
    }
}

/** Authorize ('C'): A. Reject ('X'): back to Not Sent. Runs inside the caller's transaction. */
function eppQspDecided(string $code, string $decision, string $empCode): void
{
    $b = [':p_code' => trim($code)];
    $set = $decision === 'C' ? "STATUS = 'A'" : "STATUS = 'N'";
    if (eppTaskExec("UPDATE BCS_QUALITY_SPECS SET {$set} WHERE TRIM(SPEC_CODE) = :p_code AND STATUS = 'T'", $b) !== 1) {
        global $sql___func___con;
        oci_rollback($sql___func___con);
        apiResponse(false, "This specification isn't pending authorization any more. Please reload.", null, 409);
    }
}
