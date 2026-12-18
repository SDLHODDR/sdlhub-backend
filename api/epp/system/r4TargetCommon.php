<?php
/*
 * EPP > System > Masters > Target Capturing (menu proc edit_target_capturing.php; the old
 * EPP had no page for it, the rows were kept by hand).
 *
 * BCS_R4_TGT: the regional (state) targets of the R4 sales report (old reports/sales.php,
 * rep_r4), which lists each row's state grouped by MIS_FLAG, with TGT_VAL as the target
 * (in lakhs). One row per state. ID comes from the table's trigger (bcs_R4_TGT_seq).
 * Columns kept as they are on the old rows: PRD_CODE (period, e.g. 201707), TGT, MTH,
 * OP_PENDING, PRIM_DAY, DISP_CO.
 *
 * Text is saved in capitals (as the old EPP). Rows are never deleted.
 * Only users whose EPP profiles have the screen may use these APIs.
 */

require_once __DIR__ . "/../common/eppHead.php";

/* Editable columns: name => [type, label]. Numbers take their digits / decimals from the table. */
const EPP_R4_FIELDS = [
    'STATE_CODE' => ['select', 'State'],
    'DESCR'      => ['text', 'Description'],
    'MIS_FLAG'   => ['text', 'MIS Flag'],
    'SR_NO'      => ['number', 'Display Sequence'],
    'TGT_VAL'    => ['number', 'Target Value'],
    'OP_PENDING' => ['number', 'Opening Pending'],
    'PRD_CODE'   => ['text', 'Period Code'],
    'MTH'        => ['number', 'Month'],
    'TGT'        => ['number', 'TGT'],
    'PRIM_DAY'   => ['number', 'Prim Day'],
    'DISP_CO'    => ['text', 'Disp Co'],
];
const EPP_R4_REQUIRED = ['STATE_CODE', 'DESCR', 'MIS_FLAG', 'TGT_VAL'];

/* ---------- access ---------- */
$r4Access = multiRec(
    "SELECT 1 AS OK
       FROM BCS_USER_RIGHTS B
       JOIN BCS_PROFILE_MENU C ON C.PROFILE_ID = B.PROFILE_ID AND C.STATUS = 'A'
       JOIN BCS_SUBMENU F ON F.ID = C.SUB_MENU_ID AND F.STATUS = 'A'
      WHERE TRIM(B.USER_CODE) = :p_emp_code AND NVL(B.STATUS, 'A') = 'A'
        AND LOWER(TRIM(F.PROC)) LIKE 'edit_target_capturing.php%'
        AND ROWNUM = 1",
    [':p_emp_code' => $empCode]
);
if (empty($r4Access)) {
    apiResponse(false, "You don't have access to Target Capturing.", null, 403);
}

/**
 * The form fields with the table's sizes: [{name, label, type, required, max, digits, scale}].
 * Fields whose column isn't in the table are left out.
 */
function eppR4Fields(): array
{
    $cols = [];
    foreach (multiRec(
        "SELECT COLUMN_NAME, DATA_TYPE, CHAR_LENGTH, DATA_PRECISION, DATA_SCALE FROM ALL_TAB_COLUMNS
          WHERE TABLE_NAME = 'BCS_R4_TGT' AND OWNER = SYS_CONTEXT('USERENV', 'CURRENT_SCHEMA')"
    ) as $c) {
        $cols[$c['COLUMN_NAME']] = $c;
    }

    $fields = [];
    foreach (EPP_R4_FIELDS as $name => [$type, $label]) {
        $c = $cols[$name] ?? null;
        if (!$c) {
            continue;
        }
        $f = ['name' => $name, 'label' => $label, 'type' => $type, 'required' => in_array($name, EPP_R4_REQUIRED, true)];
        if ($type === 'number') {
            $scale = (int)($c['DATA_SCALE'] ?? 0);
            $f['scale'] = $scale;
            $f['digits'] = max(1, ((int)$c['DATA_PRECISION'] ?: 12) - $scale);
            $f['max'] = $f['digits'] + ($scale > 0 ? $scale + 1 : 0);
        } else {
            $f['max'] = (int)$c['CHAR_LENGTH'] ?: null;
        }
        $fields[] = $f;
    }
    return $fields;
}

/** Active states: [{value, label}]. */
function eppR4States(): array
{
    $rows = multiRec("SELECT STATE_CODE, DESCR FROM BCS_STATE WHERE STATUS = 'A' ORDER BY STATE_CODE");
    return array_map(fn($r) => [
        'value' => trim((string)$r['STATE_CODE']),
        'label' => trim((string)$r['STATE_CODE']) . ' - ' . trim((string)$r['DESCR']),
    ], $rows ?: []);
}

/** All targets: [{id, values: {COL: text}, stateName, changedOn, changedBy}] by MIS flag, sequence, state. */
function eppR4Rows(array $fields): array
{
    $names = array_column($fields, 'name');
    $rows = multiRec(
        "SELECT A.ID, " . implode(', ', array_map(fn($n) => "A.{$n}", $names)) . ",
                TRIM(S.DESCR) AS STATE_NAME, TO_CHAR(A.CHG_ON, 'DD-Mon-YYYY') AS CHG_ON_TXT, A.CHG_BY
           FROM BCS_R4_TGT A
           LEFT JOIN BCS_STATE S ON S.STATE_CODE = A.STATE_CODE
          ORDER BY A.MIS_FLAG, A.SR_NO, A.STATE_CODE"
    );

    return array_map(function ($r) use ($fields) {
        $values = [];
        foreach ($fields as $f) {
            $v = trim((string)($r[$f['name']] ?? ''));
            // Numbers as typed (".5" from Oracle -> "0.50").
            if ($f['type'] === 'number' && $v !== '' && is_numeric($v)) {
                $v = number_format((float)$v, $f['scale'], '.', '');
            }
            $values[$f['name']] = $v;
        }
        return [
            'id'        => (string)$r['ID'],
            'values'    => $values,
            'stateName' => (string)($r['STATE_NAME'] ?? ''),
            'changedOn' => (string)($r['CHG_ON_TXT'] ?? ''),
            'changedBy' => trim((string)($r['CHG_BY'] ?? '')),
        ];
    }, $rows ?: []);
}

/** Everything the page shows: {rows, fields, states}. */
function eppR4PageData(): array
{
    $fields = eppR4Fields();
    return ['rows' => eppR4Rows($fields), 'fields' => $fields, 'states' => eppR4States()];
}

/** Runs one bound statement without committing; returns the rows changed. Throws on failure. */
function eppR4Exec(string $sql, array &$binds, array $out = []): int
{
    global $sql___func___con;

    $stmt = oci_parse($sql___func___con, $sql);
    if (!$stmt) {
        throw new RuntimeException(oci_error($sql___func___con)['message'] ?? 'Unable to prepare the query.');
    }
    foreach ($binds as $name => $value) {
        oci_bind_by_name($stmt, $name, $binds[$name], in_array($name, $out, true) ? 40 : -1);
    }
    if (!oci_execute($stmt, OCI_NO_AUTO_COMMIT)) {
        $error = oci_error($stmt);
        oci_free_statement($stmt);
        throw new RuntimeException($error['message'] ?? 'Unable to save.');
    }
    $count = oci_num_rows($stmt);
    oci_free_statement($stmt);

    return $count;
}
