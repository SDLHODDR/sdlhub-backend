<?php
/*
 * EPP > QA > Maintenance > Instrument (menu 394 instrument.php; the old EPP has no page, only the "Instrument Test" report
 * reports/production.php instrument_test(), which reads these tables): the company's QC instruments, each with the
 * parameters its calibration and maintenance tests record (menu 395 / 396, tasks 211 qc_instr_cal_test / 212
 * qc_instr_maint_test, not built yet).
 *
 *   BCS_QC_INSTRU        ID (trigger), CODE, DESCR, SITE_CODE, MAKE (make/model), FREQ (days), SOP_REF, ASSET_REF,
 *                        TSTPMTR_LABEL / TSTPMTR_RANGE (calibration heading and number of parameters),
 *                        PRVMNT_LABEL / PRVMNT_RANGE (the same for maintenance), CHG_ON / CHG_BY
 *   BCS_QC_INST_TSTPMTR  ID (trigger), QCINST_ID, PMTR, DISP_SEQ        the calibration parameters
 *   BCS_QC_INST_PRVMNT   ID (trigger), QCINST_ID, PRVMNT, DISP_SEQ      the maintenance parameters
 *   BCS_QC_INSTRU_TEST   the tests (QCINST_ID); their values keep DISP_SEQ (and the parameter name).
 *
 * The report shows *_RANGE columns of parameters, so the saved RANGE is the number of parameters saved. No task: saved
 * straight away. A code is unique within the company (the table doesn't enforce it). An instrument can be deleted until
 * it has a test.
 */

require_once __DIR__ . "/../item/itemCommon.php"; // eppItemAccess; eppTaskFlow (eppTaskSite, eppTaskExec)
require_once __DIR__ . "/../vendor/vendorCommon.php"; // eppVndSizes

const EPP_INS_PROC = 'instrument.php';
const EPP_INS_SCREEN = 'Instrument';
const EPP_INS_KINDS = [
    // kind => [table, name column, label column, range column]
    'cal'   => ['BCS_QC_INST_TSTPMTR', 'PMTR', 'TSTPMTR_LABEL', 'TSTPMTR_RANGE'],
    'maint' => ['BCS_QC_INST_PRVMNT', 'PRVMNT', 'PRVMNT_LABEL', 'PRVMNT_RANGE'],
];

function eppInsAccess(string $empCode, bool $needEdit = false): string
{
    return eppItemAccess($empCode, EPP_INS_PROC, EPP_INS_SCREEN, null, $needEdit);
}

function eppInsT($v): string
{
    return trim(preg_replace('/\s+/u', ' ', (string)($v ?? '')));
}

/** The chosen company, or stops. */
function eppInsSite(): string
{
    $site = eppTaskSite();
    if ($site === '') {
        apiResponse(false, "Please choose the EPP year and company first.", null, 400);
    }
    return $site;
}

/** Field lengths for the form: { code, descr, make, sop, asset, calLabel, maintLabel, cal, maint, freq (digits), params (most) }. */
function eppInsSizes(): array
{
    $s = eppVndSizes(['BCS_QC_INSTRU', 'BCS_QC_INST_TSTPMTR', 'BCS_QC_INST_PRVMNT']);
    $len = fn($t, $c, $d) => is_int($s[$t][$c] ?? null) && $s[$t][$c] > 0 ? $s[$t][$c] : $d;
    $digits = fn($t, $c, $d) => is_array($s[$t][$c] ?? null) && $s[$t][$c][0] > 0 ? $s[$t][$c][0] - $s[$t][$c][1] : $d;
    $seq = min($digits('BCS_QC_INST_TSTPMTR', 'DISP_SEQ', 2), $digits('BCS_QC_INST_PRVMNT', 'DISP_SEQ', 2), 4);
    return [
        'code'       => $len('BCS_QC_INSTRU', 'CODE', 10),
        'descr'      => $len('BCS_QC_INSTRU', 'DESCR', 100),
        'make'       => $len('BCS_QC_INSTRU', 'MAKE', 50),
        'sop'        => $len('BCS_QC_INSTRU', 'SOP_REF', 100),
        'asset'      => $len('BCS_QC_INSTRU', 'ASSET_REF', 100),
        'calLabel'   => $len('BCS_QC_INSTRU', 'TSTPMTR_LABEL', 100),
        'maintLabel' => $len('BCS_QC_INSTRU', 'PRVMNT_LABEL', 100),
        'cal'        => $len('BCS_QC_INST_TSTPMTR', 'PMTR', 100),
        'maint'      => $len('BCS_QC_INST_PRVMNT', 'PRVMNT', 100),
        'freq'       => min($digits('BCS_QC_INSTRU', 'FREQ', 5), 9),
        'params'     => (10 ** $seq) - 1,
    ];
}

/** The company's instruments: [{ id, code, descr, make, freq, cal, maint, tests, changedOn / By / Key }]. */
function eppInsList(string $site): array
{
    return array_map(fn($r) => [
        'id'         => (string)$r['ID'],
        'code'       => eppInsT($r['CODE']),
        'descr'      => eppInsT($r['DESCR']),
        'make'       => eppInsT($r['MAKE']),
        'freq'       => (int)$r['FREQ'],
        'cal'        => (int)$r['TSTPMTR_RANGE'],
        'maint'      => (int)$r['PRVMNT_RANGE'],
        'tests'      => (int)$r['TESTS'],
        'changedOn'  => eppInsT($r['CHG_TXT']),
        'changedBy'  => eppInsT($r['BY_NAME']),
        'changedKey' => eppInsT($r['CHG_KEY']),
    ], multiRec(
        "SELECT I.ID, I.CODE, I.DESCR, I.MAKE, I.FREQ, I.TSTPMTR_RANGE, I.PRVMNT_RANGE,
                (SELECT COUNT(*) FROM BCS_QC_INSTRU_TEST T WHERE T.QCINST_ID = I.ID) AS TESTS,
                TO_CHAR(I.CHG_ON, 'DD-Mon-YYYY HH:MI AM') AS CHG_TXT, TO_CHAR(I.CHG_ON, 'YYYYMMDDHH24MISS') AS CHG_KEY,
                NVL(GET_EMP_NAME(I.CHG_BY), I.CHG_BY) AS BY_NAME
           FROM BCS_QC_INSTRU I WHERE I.SITE_CODE = :p_site
          ORDER BY UPPER(I.CODE), I.ID",
        [':p_site' => $site]
    ) ?: []);
}

/** The company's instrument by ID, with its parameters, or null. */
function eppInsLoad(string $site, string $id): ?array
{
    if (!preg_match('/^\d{1,10}$/', $id)) {
        return null;
    }
    $r = multiRec(
        "SELECT I.ID, I.CODE, I.DESCR, I.MAKE, I.FREQ, I.SOP_REF, I.ASSET_REF, I.TSTPMTR_LABEL, I.PRVMNT_LABEL,
                (SELECT COUNT(*) FROM BCS_QC_INSTRU_TEST T WHERE T.QCINST_ID = I.ID) AS TESTS,
                TO_CHAR(I.CHG_ON, 'DD-Mon-YYYY HH:MI AM') AS CHG_TXT, NVL(GET_EMP_NAME(I.CHG_BY), I.CHG_BY) AS BY_NAME
           FROM BCS_QC_INSTRU I WHERE I.ID = :p_id AND I.SITE_CODE = :p_site",
        [':p_id' => $id, ':p_site' => $site]
    )[0] ?? null;
    if (!$r) {
        return null;
    }
    $params = [];
    foreach (EPP_INS_KINDS as $kind => [$table, $col]) {
        $params[$kind] = array_map(
            fn($p) => (string)($p['NAME'] ?? ''),
            multiRec("SELECT {$col} AS NAME FROM {$table} WHERE QCINST_ID = :p_id ORDER BY DISP_SEQ NULLS LAST, ID", [':p_id' => $id]) ?: []
        );
    }
    return [
        'id'         => (string)$r['ID'],
        'code'       => eppInsT($r['CODE']),
        'descr'      => (string)($r['DESCR'] ?? ''),
        'make'       => (string)($r['MAKE'] ?? ''),
        'freq'       => (string)($r['FREQ'] ?? ''),
        'sop'        => (string)($r['SOP_REF'] ?? ''),
        'asset'      => (string)($r['ASSET_REF'] ?? ''),
        'calLabel'   => (string)($r['TSTPMTR_LABEL'] ?? ''),
        'maintLabel' => (string)($r['PRVMNT_LABEL'] ?? ''),
        'cal'        => $params['cal'],
        'maint'      => $params['maint'],
        'tests'      => (int)$r['TESTS'],
        'changedOn'  => eppInsT($r['CHG_TXT']),
        'changedBy'  => eppInsT($r['BY_NAME']),
    ];
}

/**
 * Checks the form. Returns [values, errors]: values { code, descr, make, freq, sop, asset, calLabel, maintLabel, cal: [],
 * maint: [] }; errors { field | "cal.<n>" | "maint.<n>": message }.
 */
function eppInsCheck(array $d, string $site, string $id): array
{
    $max = eppInsSizes();
    $v = [];
    $e = [];
    $text = function (string $name, string $label, bool $need, bool $upper = false) use ($d, $max, &$v, &$e) {
        $s = eppInsT($d[$name] ?? '');
        if ($upper) {
            $s = mb_strtoupper($s);
        }
        $v[$name] = $s;
        if ($s === '' && $need) {
            $e[$name] = "Please enter the {$label}.";
        } elseif (mb_strlen($s) > $max[$name]) {
            $e[$name] = "The {$label} can be at most {$max[$name]} characters.";
        }
    };
    $text('code', 'code', true, true);
    $text('descr', 'description', true);
    $text('make', 'make / model', false);
    $text('sop', 'SOP reference', true);
    $text('asset', 'asset reference', true);
    $text('calLabel', 'calibration heading', false);
    $text('maintLabel', 'maintenance heading', false);

    $freq = trim((string)($d['freq'] ?? ''));
    $v['freq'] = $freq;
    if (!preg_match('/^\d{1,' . $max['freq'] . '}$/', $freq) || (int)$freq < 1) {
        $e['freq'] = "Please enter the frequency in days (a whole number from 1, up to {$max['freq']} digits).";
    }

    foreach (['cal' => 'calibration', 'maint' => 'maintenance'] as $kind => $word) {
        $list = [];
        foreach (array_values(is_array($d[$kind] ?? null) ? $d[$kind] : []) as $i => $p) {
            $p = eppInsT(is_scalar($p) ? $p : '');
            if ($p === '') {
                $e["{$kind}.{$i}"] = "Please enter " . ($i + 1) . ". {$word} parameter, or remove it.";
            } elseif (mb_strlen($p) > $max[$kind]) {
                $e["{$kind}.{$i}"] = "A {$word} parameter can be at most {$max[$kind]} characters.";
            } else {
                foreach ($list as $j => $q) {
                    if (mb_strtoupper($q) === mb_strtoupper($p)) {
                        $e["{$kind}.{$i}"] = "{$p} is already " . ($j + 1) . ". {$word} parameter.";
                    }
                }
            }
            $list[] = $p;
        }
        if (count($list) > $max['params']) {
            $e[$kind] = "An instrument can have at most {$max['params']} {$word} parameters.";
        }
        if ($list && $v["{$kind}Label"] === '') {
            $e["{$kind}Label"] = "Please enter the {$word} heading (shown over its parameters).";
        }
        $v[$kind] = $list;
    }

    if (!isset($e['code']) && multiRec(
        "SELECT 1 AS OK FROM BCS_QC_INSTRU WHERE SITE_CODE = :p_site AND UPPER(TRIM(CODE)) = :p_code AND ID <> :p_id AND ROWNUM = 1",
        [':p_site' => $site, ':p_code' => $v['code'], ':p_id' => $id === '' ? '0' : $id]
    )) {
        $e['code'] = "Another instrument of {$site} has the code {$v['code']}.";
    }
    return [$v, $e];
}

/** Saves the parameters of the instrument again, numbered 1, 2, ... */
function eppInsSaveParams(string $id, array $v): void
{
    foreach (EPP_INS_KINDS as $kind => [$table, $col]) {
        $b = [':p_id' => $id];
        eppTaskExec("DELETE FROM {$table} WHERE QCINST_ID = :p_id", $b);
        foreach ($v[$kind] as $i => $p) {
            $b = [':p_id' => $id, ':p_name' => $p, ':p_seq' => (string)($i + 1)];
            eppTaskExec("INSERT INTO {$table} (QCINST_ID, {$col}, DISP_SEQ) VALUES (:p_id, :p_name, TO_NUMBER(:p_seq))", $b);
        }
    }
}
