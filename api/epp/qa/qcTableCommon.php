<?php
/*
 * EPP > QA > Masters > QC Table (old qc_table.php; task "qc_table", PROG_URL edit_qc_table.php): a named set of
 * quality specifications with their expected results, that interim tests and item specs add in one go.
 *
 *   BCS_QC_TABLES         QC_TABLE (5, typed, fixed once saved), TABLE_DESCR (25), EXPIRY_DATE, STATUS N not sent /
 *                         T pending authorization / A authorized, CHG_ON / CHG_BY. Other pages offer only A tables.
 *   BCS_QC_TABLE_DETAILS  QC_TABLE + SPEC_CODE (Authorized specs, once each), EXPECTED_RESULT (500), STATUS A.
 *                         No ID, no CHG columns.
 *
 * The old page saved straight to A. Now, as the other masters with a task: any change (the table or its
 * specifications) sets it Not Sent and takes back an open request; Send For Authorization raises "qc_table" for the
 * whole table; authorizing sets A, rejecting N.
 */

require_once __DIR__ . "/../item/itemCommon.php"; // eppItemAccess, eppItemBy; eppTaskFlow
require_once __DIR__ . "/../vendor/vendorCommon.php"; // eppVndSizes, eppVndOpenTask

const EPP_QCT_PROC = 'qc_table.php';
const EPP_QCT_SCREEN = 'QC Table';
const EPP_QCT_TASK = 'qc_table';
const EPP_QCT_STATUS = ['N' => 'Not Sent', 'T' => 'Pending Authorization', 'A' => 'Authorized'];

/** 'edit' (menu), 'view' (holds the authorization task), or stops with 403. */
function eppQctAccess(string $empCode, bool $needEdit = false): string
{
    return eppItemAccess($empCode, EPP_QCT_PROC, EPP_QCT_SCREEN, EPP_QCT_TASK, $needEdit);
}

function eppQctT($v): string
{
    return trim(preg_replace('/\s+/u', ' ', (string)($v ?? '')));
}

function eppQctStatus($v): string
{
    $s = strtoupper(trim((string)$v));
    return isset(EPP_QCT_STATUS[$s]) ? $s : 'N';
}

/** "YYYY-MM-DD" when valid, else ''. */
function eppQctDate($v): string
{
    $v = trim((string)$v);
    $d = DateTime::createFromFormat('!Y-m-d', $v);
    return $d && $d->format('Y-m-d') === $v ? $v : '';
}

/** Field sizes for the form. */
function eppQctSizes(): array
{
    $s = eppVndSizes(['BCS_QC_TABLES', 'BCS_QC_TABLE_DETAILS']);
    $n = fn($t, $c, $d) => is_int($s[$t][$c] ?? null) && $s[$t][$c] > 0 ? $s[$t][$c] : $d;
    return [
        'code'     => $n('BCS_QC_TABLES', 'QC_TABLE', 5),
        'descr'    => $n('BCS_QC_TABLES', 'TABLE_DESCR', 25),
        'expected' => $n('BCS_QC_TABLE_DETAILS', 'EXPECTED_RESULT', 500),
    ];
}

/** Every table (or one): [{ code, descr, expiry, expired, status, statusText, specs, sent, changedOn / By / Key }]. */
function eppQctList(string $code = ''): array
{
    $b = [];
    $where = '';
    if ($code !== '') {
        $where = 'WHERE TRIM(Q.QC_TABLE) = :p_code';
        $b[':p_code'] = $code;
    }
    $master = eppTaskMaster(EPP_QCT_TASK);
    $sentSql = $master
        ? "(SELECT COUNT(1) FROM BCS_USER_TASKS U WHERE U.TASK_ID = " . (int)$master['ID'] . " AND TRIM(U.TRAN_CODE) = TRIM(Q.QC_TABLE) AND U.STATUS = 'O')"
        : "0";
    return array_map(function ($r) {
        $t = fn($k) => eppQctT($r[$k] ?? '');
        $status = eppQctStatus($r['STATUS']);
        return [
            'code'       => $t('QC_TABLE'),
            'descr'      => $t('TABLE_DESCR'),
            'expiry'     => $t('EXP_ISO'),
            'expiryText' => $t('EXP_TXT'),
            'expired'    => $t('EXPIRED') === '1',
            'status'     => $status,
            'statusText' => EPP_QCT_STATUS[$status],
            'specs'      => (int)$r['SPECS'],
            'sent'       => (int)$r['SENT'] > 0,
            'changedOn'  => $t('CHG_ON_TXT'),
            'changedBy'  => $t('BY_NAME'),
            'changedKey' => $t('CHG_KEY'),
        ];
    }, multiRec(
        "SELECT Q.QC_TABLE, Q.TABLE_DESCR, TO_CHAR(Q.EXPIRY_DATE, 'YYYY-MM-DD') AS EXP_ISO, TO_CHAR(Q.EXPIRY_DATE, 'DD-Mon-YYYY') AS EXP_TXT,
                CASE WHEN Q.EXPIRY_DATE < TRUNC(SYSDATE) THEN '1' ELSE '0' END AS EXPIRED, Q.STATUS,
                (SELECT COUNT(1) FROM BCS_QC_TABLE_DETAILS D WHERE D.QC_TABLE = Q.QC_TABLE) AS SPECS, {$sentSql} AS SENT,
                TO_CHAR(Q.CHG_ON, 'DD-Mon-YYYY HH:MI AM') AS CHG_ON_TXT, TO_CHAR(Q.CHG_ON, 'YYYYMMDDHH24MISS') AS CHG_KEY,
                NVL(GET_EMP_NAME(Q.CHG_BY), Q.CHG_BY) AS BY_NAME
           FROM BCS_QC_TABLES Q
           {$where}
          ORDER BY Q.QC_TABLE",
        $b
    ) ?: []);
}

/** The table's specifications: [{ specCode, descr, expected }]. */
function eppQctSpecs(string $code): array
{
    return array_map(fn($r) => [
        'specCode' => eppQctT($r['SPEC_CODE']),
        'descr'    => eppQctT($r['SPEC_DESCR']),
        'expected' => eppQctT($r['EXPECTED_RESULT']),
    ], multiRec(
        "SELECT D.SPEC_CODE, S.SPEC_DESCR, D.EXPECTED_RESULT
           FROM BCS_QC_TABLE_DETAILS D LEFT JOIN BCS_QUALITY_SPECS S ON S.SPEC_CODE = D.SPEC_CODE
          WHERE TRIM(D.QC_TABLE) = :p_code ORDER BY D.SPEC_CODE",
        [':p_code' => $code]
    ) ?: []);
}

/** Authorized specifications not on the table yet: [{ value, label, expected }]. */
function eppQctSpecOptions(string $code): array
{
    return array_map(fn($r) => [
        'value'    => eppQctT($r['SPEC_CODE']),
        'label'    => eppQctT($r['SPEC_CODE']) . ' - ' . eppQctT($r['SPEC_DESCR']),
        'expected' => eppQctT($r['EXPECTED_RESULT']),
    ], multiRec(
        "SELECT SPEC_CODE, SPEC_DESCR, EXPECTED_RESULT FROM BCS_QUALITY_SPECS
          WHERE STATUS = 'A' AND SPEC_CODE NOT IN (SELECT SPEC_CODE FROM BCS_QC_TABLE_DETAILS WHERE TRIM(QC_TABLE) = :p_code AND SPEC_CODE IS NOT NULL)
          ORDER BY SPEC_DESCR",
        [':p_code' => $code]
    ) ?: []);
}

/** One table with its specifications: { table, specs, specOpts } or null. */
function eppQctLoad(string $code): ?array
{
    $code = trim($code);
    if ($code === '') {
        return null;
    }
    $t = eppQctList($code)[0] ?? null;
    return $t ? ['table' => $t, 'specs' => eppQctSpecs($code), 'specOpts' => eppQctSpecOptions($code)] : null;
}

/** The table was changed: to be sent (again), an open request taken back. Doesn't commit. */
function eppQctChanged(string $code, string $empCode): void
{
    $b = [':p_code' => $code, ':p_by' => eppItemBy($empCode, 'BCS_QC_TABLES', 'CHG_BY')];
    eppTaskExec("UPDATE BCS_QC_TABLES SET STATUS = 'N', CHG_ON = SYSDATE, CHG_BY = :p_by WHERE TRIM(QC_TABLE) = :p_code", $b);
    eppTaskWithdraw(EPP_QCT_TASK, $code, 'CHANGED AFTER SENDING, SEND AGAIN', $empCode);
}

/* ---------- the "qc_table" task (tasks/decideEppTask.php) ---------- */

/** Stops unless the table is pending authorization. */
function eppQctCheckDecide(string $code): void
{
    $r = multiRec("SELECT STATUS FROM BCS_QC_TABLES WHERE TRIM(QC_TABLE) = :p_code", [':p_code' => trim($code)]);
    if (!$r) {
        apiResponse(false, "This QC table no longer exists.", null, 404);
    }
    if (eppQctStatus($r[0]['STATUS']) !== 'T') {
        apiResponse(false, "This QC table isn't pending authorization.", null, 409);
    }
}

/** Authorize ('C'): A. Reject ('X'): back to Not Sent. Runs inside the caller's transaction. */
function eppQctDecided(string $code, string $decision, string $empCode): void
{
    $b = [':p_code' => trim($code)];
    $set = $decision === 'C' ? "STATUS = 'A'" : "STATUS = 'N'";
    if (eppTaskExec("UPDATE BCS_QC_TABLES SET {$set} WHERE TRIM(QC_TABLE) = :p_code AND STATUS = 'T'", $b) !== 1) {
        global $sql___func___con;
        oci_rollback($sql___func___con);
        apiResponse(false, "This QC table isn't pending authorization any more. Please reload.", null, 409);
    }
}
