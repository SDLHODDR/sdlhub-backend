<?php
/*
 * EPP > QA > Maintenance > Calibration Test (menu 395 instrument_cal_test.php, task 211 "qc_instr_cal_test") and, for
 * the same tables with TEST_TYPE M, Maintenance Test (menu 396 instrument_maint_test.php, task 212
 * "qc_instr_maint_test"). The old EPP has no page; the "Instrument Test" report (reports/production.php
 * instrument_test()) shows the records: date, a value per parameter, Checked By (CHG_BY), Verified By (AUTH_BY), remarks.
 *
 *   BCS_QC_INSTRU_TEST          ID (trigger), QCINST_ID (BCS_QC_INSTRU), ASON_DATE, REMARKS, TEST_TYPE C / M, STATUS,
 *                               CHG_ON / CHG_BY, AUTH_ON / AUTH_BY, TASK_ID (BCS_USER_TASKS)
 *   BCS_QC_INSTRU_TSTPMTR_DATA  ID (trigger), TEST_ID, DISP_SEQ, PMTR, PMTR_VAL        calibration values
 *   BCS_QC_INSTRU_PRVMNT_DATA   ID (trigger), TEST_ID, DISP_SEQ, PRVMNT, PRVMNT_VAL    maintenance values
 *
 * The test has no SITE_CODE: its company is the instrument's. Flow: Save (N, changeable) -> Send For Authorization (T,
 * raises the task, TRAN_CODE = the test ID) -> the task authorizes it (A, AUTH_BY / AUTH_ON) or rejects it back to N
 * with the reason. Only instruments with parameters of the type can be tested. A value is kept with its parameter's name
 * and sequence; a test not yet sent follows the instrument's current parameters.
 * Next due = the last Authorized test's date + the instrument's frequency (days).
 */

require_once __DIR__ . "/../stores/adjIssueCommon.php"; // eppAdiYear, eppAdiDate; itemCommon (eppItemAccess), eppTaskFlow
require_once __DIR__ . "/../vendor/vendorCommon.php"; // eppVndSizes

const EPP_ITS_TYPES = [
    'C' => [
        'proc' => 'instrument_cal_test.php', 'screen' => 'Calibration Test', 'group' => 'qc_instr_cal_test', 'word' => 'calibration',
        'param' => 'BCS_QC_INST_TSTPMTR', 'paramCol' => 'PMTR', 'label' => 'TSTPMTR_LABEL',
        'data' => 'BCS_QC_INSTRU_TSTPMTR_DATA', 'name' => 'PMTR', 'value' => 'PMTR_VAL',
    ],
    'M' => [
        'proc' => 'instrument_maint_test.php', 'screen' => 'Maintenance Test', 'group' => 'qc_instr_maint_test', 'word' => 'maintenance',
        'param' => 'BCS_QC_INST_PRVMNT', 'paramCol' => 'PRVMNT', 'label' => 'PRVMNT_LABEL',
        'data' => 'BCS_QC_INSTRU_PRVMNT_DATA', 'name' => 'PRVMNT', 'value' => 'PRVMNT_VAL',
    ],
];
const EPP_ITS_STATUS = ['N' => 'Not Sent', 'T' => 'Pending Authorization', 'A' => 'Authorized'];

/** The type's settings, or stops. */
function eppItsType($type): array
{
    $t = strtoupper(trim((string)$type));
    if (!isset(EPP_ITS_TYPES[$t])) {
        apiResponse(false, "Invalid test type.", null, 400);
    }
    return EPP_ITS_TYPES[$t] + ['type' => $t];
}

function eppItsAccess(array $t, string $empCode, bool $needEdit = false): string
{
    return eppItemAccess($empCode, $t['proc'], $t['screen'], $t['group'], $needEdit);
}

function eppItsT($v): string
{
    return trim(preg_replace('/\s+/u', ' ', (string)($v ?? '')));
}

/** The chosen company, or stops. */
function eppItsSite(): string
{
    $site = eppTaskSite();
    if ($site === '') {
        apiResponse(false, "Please choose the EPP year and company first.", null, 400);
    }
    return $site;
}

function eppItsSizes(array $t): array
{
    $s = eppVndSizes(['BCS_QC_INSTRU_TEST', $t['data']]);
    $len = fn($tab, $c, $d) => is_int($s[$tab][$c] ?? null) && $s[$tab][$c] > 0 ? $s[$tab][$c] : $d;
    return ['remarks' => $len('BCS_QC_INSTRU_TEST', 'REMARKS', 100), 'value' => $len($t['data'], $t['value'], 100)];
}

/** "DD-Mon-YYYY" of a YYYY-MM-DD date. */
function eppItsDateText(string $iso): string
{
    $d = DateTime::createFromFormat('!Y-m-d', $iso);
    return $d ? $d->format('d-M-Y') : $iso;
}

/** SQL (columns LAST_ISO, NEXT_ISO) of the instrument I's last Authorized test of the type and when the next is due. */
function eppItsDueSql(): string
{
    return "(SELECT TO_CHAR(MAX(T.ASON_DATE), 'YYYY-MM-DD') FROM BCS_QC_INSTRU_TEST T
              WHERE T.QCINST_ID = I.ID AND T.TEST_TYPE = :p_type AND T.STATUS = 'A') AS LAST_ISO,
            (SELECT TO_CHAR(MAX(T.ASON_DATE) + I.FREQ, 'YYYY-MM-DD') FROM BCS_QC_INSTRU_TEST T
              WHERE T.QCINST_ID = I.ID AND T.TEST_TYPE = :p_type AND T.STATUS = 'A') AS NEXT_ISO";
}

/** The due fields of a row: { lastDone, nextDue, nextDueIso, overdue }. */
function eppItsDue(array $r): array
{
    $next = (string)($r['NEXT_ISO'] ?? '');
    return [
        'lastDone'   => ($r['LAST_ISO'] ?? '') !== '' && $r['LAST_ISO'] !== null ? eppItsDateText((string)$r['LAST_ISO']) : '',
        'nextDue'    => $next !== '' ? eppItsDateText($next) : '',
        'nextDueIso' => $next,
        'overdue'    => $next !== '' && $next < date('Y-m-d'),
    ];
}

/** The company's instruments with parameters of the type: [{ value, label, code, descr, freq, params, lastDone, nextDue... }]. */
function eppItsInstruments(array $t, string $site): array
{
    return array_map(fn($r) => [
        'value'  => (string)$r['ID'],
        'label'  => eppItsT($r['CODE']) . ' - ' . eppItsT($r['DESCR']),
        'code'   => eppItsT($r['CODE']),
        'descr'  => eppItsT($r['DESCR']),
        'freq'   => (int)$r['FREQ'],
        'params' => (int)$r['N'],
    ] + eppItsDue($r), multiRec(
        "SELECT I.ID, I.CODE, I.DESCR, I.FREQ, P.N, " . eppItsDueSql() . "
           FROM BCS_QC_INSTRU I
           JOIN (SELECT QCINST_ID, COUNT(*) AS N FROM {$t['param']} GROUP BY QCINST_ID) P ON P.QCINST_ID = I.ID
          WHERE I.SITE_CODE = :p_site
          ORDER BY UPPER(I.CODE), I.ID",
        [':p_site' => $site, ':p_type' => $t['type']]
    ) ?: []);
}

/** The company's instrument with its current parameters of the type, or null (also when it has none). */
function eppItsInstrument(array $t, string $site, string $id): ?array
{
    if (!preg_match('/^\d{1,10}$/', $id)) {
        return null;
    }
    $r = multiRec(
        "SELECT I.ID, I.CODE, I.DESCR, I.MAKE, I.FREQ, I.SOP_REF, I.ASSET_REF, I.{$t['label']} AS LABEL, " . eppItsDueSql() . "
           FROM BCS_QC_INSTRU I WHERE I.ID = :p_id AND I.SITE_CODE = :p_site",
        [':p_id' => $id, ':p_site' => $site, ':p_type' => $t['type']]
    )[0] ?? null;
    if (!$r) {
        return null;
    }
    $params = array_map(
        fn($p) => eppItsT($p['NAME']),
        multiRec("SELECT {$t['paramCol']} AS NAME FROM {$t['param']} WHERE QCINST_ID = :p_id ORDER BY DISP_SEQ NULLS LAST, ID", [':p_id' => $id]) ?: []
    );
    if (!$params) {
        return null;
    }
    return [
        'id'     => (string)$r['ID'],
        'code'   => eppItsT($r['CODE']),
        'descr'  => eppItsT($r['DESCR']),
        'make'   => eppItsT($r['MAKE']),
        'freq'   => (int)$r['FREQ'],
        'sop'    => eppItsT($r['SOP_REF']),
        'asset'  => eppItsT($r['ASSET_REF']),
        'label'  => eppItsT($r['LABEL']),
        'params' => $params,
    ] + eppItsDue($r);
}

/** The company's tests of the type dated in the EPP year: [{ id, code (= id), date, dateKey, instrument, status... }]. */
function eppItsList(array $t, string $site): array
{
    [, $fr, $to] = eppAdiYear();
    $b = [':p_site' => $site, ':p_type' => $t['type']];
    $year = '';
    if ($fr !== '' && $to !== '') {
        $year = " AND T.ASON_DATE BETWEEN TO_DATE(:p_fr, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD')";
        $b += [':p_fr' => substr($fr, 0, 10), ':p_to' => substr($to, 0, 10)];
    }
    return array_map(fn($r) => [
        'id'         => (string)$r['ID'],
        'code'       => (string)$r['ID'],
        'date'       => eppItsT($r['DT']),
        'dateKey'    => eppItsT($r['DT_KEY']),
        'instrument' => eppItsT($r['CODE']) . ' - ' . eppItsT($r['DESCR']),
        'status'     => eppItsT($r['STATUS']),
        'statusText' => EPP_ITS_STATUS[eppItsT($r['STATUS'])] ?? eppItsT($r['STATUS']),
        'checkedBy'  => eppItsT($r['CHK_NAME']),
        'verifiedBy' => eppItsT($r['AUTH_NAME']),
        'changedOn'  => eppItsT($r['CHG_TXT']),
        'changedBy'  => eppItsT($r['CHK_NAME']),
        'changedKey' => eppItsT($r['CHG_KEY']),
    ], multiRec(
        "SELECT T.ID, TO_CHAR(T.ASON_DATE, 'DD-Mon-YYYY') AS DT, TO_CHAR(T.ASON_DATE, 'YYYYMMDD') AS DT_KEY, I.CODE, I.DESCR,
                T.STATUS, NVL(GET_EMP_NAME(T.CHG_BY), T.CHG_BY) AS CHK_NAME, NVL(GET_EMP_NAME(T.AUTH_BY), T.AUTH_BY) AS AUTH_NAME,
                TO_CHAR(T.CHG_ON, 'DD-Mon-YYYY HH:MI AM') AS CHG_TXT, TO_CHAR(T.CHG_ON, 'YYYYMMDDHH24MISS') AS CHG_KEY
           FROM BCS_QC_INSTRU_TEST T JOIN BCS_QC_INSTRU I ON I.ID = T.QCINST_ID AND I.SITE_CODE = :p_site
          WHERE T.TEST_TYPE = :p_type{$year}
          ORDER BY T.ASON_DATE DESC, T.ID DESC",
        $b
    ) ?: []);
}

/** The company's test of the type, for the page, or null. A test not yet sent follows the instrument's current parameters. */
function eppItsLoad(array $t, string $site, string $id): ?array
{
    if (!preg_match('/^\d{1,10}$/', $id)) {
        return null;
    }
    $r = multiRec(
        "SELECT T.ID, T.QCINST_ID, TO_CHAR(T.ASON_DATE, 'YYYY-MM-DD') AS DT, T.REMARKS, T.STATUS, T.TASK_ID, T.CHG_BY,
                NVL(GET_EMP_NAME(T.CHG_BY), T.CHG_BY) AS CHK_NAME, TO_CHAR(T.CHG_ON, 'DD-Mon-YYYY HH:MI AM') AS CHG_TXT,
                NVL(GET_EMP_NAME(T.AUTH_BY), T.AUTH_BY) AS AUTH_NAME, TO_CHAR(T.AUTH_ON, 'DD-Mon-YYYY HH:MI AM') AS AUTH_TXT,
                (SELECT U.REMARKS FROM BCS_USER_TASKS U WHERE U.ID = T.TASK_ID AND U.STATUS = 'X') AS REJ_REMARKS
           FROM BCS_QC_INSTRU_TEST T JOIN BCS_QC_INSTRU I ON I.ID = T.QCINST_ID AND I.SITE_CODE = :p_site
          WHERE T.ID = :p_id AND T.TEST_TYPE = :p_type",
        [':p_id' => $id, ':p_site' => $site, ':p_type' => $t['type']]
    )[0] ?? null;
    if (!$r) {
        return null;
    }
    $status = eppItsT($r['STATUS']);
    $stored = multiRec(
        "SELECT DISP_SEQ, {$t['name']} AS NAME, {$t['value']} AS VAL FROM {$t['data']} WHERE TEST_ID = :p_id ORDER BY DISP_SEQ NULLS LAST, ID",
        [':p_id' => $id]
    ) ?: [];
    $ins = eppItsInstrument($t, $site, (string)$r['QCINST_ID']);
    if ($status === 'N' && $ins) {
        // The instrument's parameters now, with the values kept for the same parameter.
        $byName = [];
        foreach ($stored as $s) {
            $byName[mb_strtoupper(eppItsT($s['NAME']))] ??= (string)($s['VAL'] ?? '');
        }
        $values = array_map(fn($p) => ['name' => $p, 'value' => $byName[mb_strtoupper($p)] ?? ''], $ins['params']);
    } else {
        $values = array_map(fn($s) => ['name' => eppItsT($s['NAME']), 'value' => (string)($s['VAL'] ?? '')], $stored);
    }
    if (!$ins) {
        // No parameters of the type any more: what was saved, for viewing.
        $i = multiRec("SELECT ID, CODE, DESCR, MAKE, FREQ, SOP_REF, ASSET_REF FROM BCS_QC_INSTRU WHERE ID = :p_id", [':p_id' => (string)$r['QCINST_ID']])[0] ?? [];
        $ins = [
            'id' => (string)$r['QCINST_ID'], 'code' => eppItsT($i['CODE'] ?? ''), 'descr' => eppItsT($i['DESCR'] ?? ''),
            'make' => eppItsT($i['MAKE'] ?? ''), 'freq' => (int)($i['FREQ'] ?? 0), 'sop' => eppItsT($i['SOP_REF'] ?? ''),
            'asset' => eppItsT($i['ASSET_REF'] ?? ''), 'label' => '', 'params' => [],
            'lastDone' => '', 'nextDue' => '', 'nextDueIso' => '', 'overdue' => false,
        ];
    }
    return [
        'id'          => (string)$r['ID'],
        'instrument'  => $ins,
        'date'        => (string)$r['DT'],
        'remarks'     => (string)($r['REMARKS'] ?? ''),
        'values'      => $values,
        'status'      => $status,
        'statusText'  => EPP_ITS_STATUS[$status] ?? $status,
        'checkedBy'   => eppItsT($r['CHK_NAME']),
        'changedOn'   => eppItsT($r['CHG_TXT']),
        'verifiedBy'  => eppItsT($r['AUTH_NAME']),
        'verifiedOn'  => eppItsT($r['AUTH_TXT']),
        'rejected'    => $status === 'N' ? eppItsT($r['REJ_REMARKS']) : '',
        'createdBy'   => eppItsT($r['CHG_BY']),
    ];
}

/** Task check: the test is pending authorization and the instrument is the chosen company's. */
function eppItsCheckDecide(array $t, string $code): void
{
    $r = multiRec(
        "SELECT T.STATUS, I.SITE_CODE FROM BCS_QC_INSTRU_TEST T JOIN BCS_QC_INSTRU I ON I.ID = T.QCINST_ID
          WHERE T.ID = :p_id AND T.TEST_TYPE = :p_type",
        [':p_id' => preg_match('/^\d{1,10}$/', trim($code)) ? trim($code) : '0', ':p_type' => $t['type']]
    )[0] ?? null;
    if (!$r) {
        apiResponse(false, "This {$t['word']} test no longer exists.", null, 404);
    }
    if (eppItsT($r['SITE_CODE']) !== eppTaskSite()) {
        apiResponse(false, "This {$t['word']} test is of " . eppItsT($r['SITE_CODE']) . ". Please choose that company first.", null, 409);
    }
    if (eppItsT($r['STATUS']) !== 'T') {
        apiResponse(false, "This {$t['word']} test isn't pending authorization.", null, 409);
    }
}

/** Authorize ('C'): A, verified by the user. Reject ('X'): back to Not Sent. Runs inside the caller's transaction. */
function eppItsDecided(array $t, string $code, string $decision, string $empCode): void
{
    $b = [':p_id' => trim($code), ':p_type' => $t['type']];
    if ($decision === 'C') {
        $b[':p_by'] = mb_substr(mb_strtoupper($empCode), 0, 10);
        $set = "STATUS = 'A', AUTH_BY = :p_by, AUTH_ON = SYSDATE";
    } else {
        $set = "STATUS = 'N'";
    }
    if (eppTaskExec("UPDATE BCS_QC_INSTRU_TEST SET {$set} WHERE ID = :p_id AND TEST_TYPE = :p_type AND STATUS = 'T'", $b) !== 1) {
        global $sql___func___con;
        oci_rollback($sql___func___con);
        apiResponse(false, "This {$t['word']} test isn't pending authorization any more. Please reload.", null, 409);
    }
}
