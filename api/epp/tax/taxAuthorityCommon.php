<?php
/*
 * EPP > System > Tax Master > Tax Authority (old tax_authority.php / tax_authority_sv.php).
 *
 * BCS_TAX_AUTHORITY, key TAUTH_CODE (ID comes from the insert trigger). As the old page:
 * a new authority gets a code typed by the user (unique, fixed once saved); every save sets
 * STATUS 'A', CHG_ON and CHG_BY. No authorization step.
 *
 * Access: users whose EPP profiles have the Tax Authority screen (tax_authority.php).
 * Text is saved in capitals; sizes come from the data dictionary.
 */

require_once __DIR__ . "/../common/eppHead.php";

const EPP_TA_TABLE = 'BCS_TAX_AUTHORITY';
// Authority types the old page offered (it showed the letters only).
const EPP_TA_TYPES = ['E', 'I', 'L', 'P', 'R', 'S', 'X'];
const EPP_TA_PAY_MODES = ['C' => 'Cash', 'D' => 'Demand Draft', 'E' => 'Electronic', 'P' => 'Pay Order', 'Q' => 'Cheque'];

/** Form fields: name => [label, type (code | text | number | select), required, options key]. */
const EPP_TA_FIELDS = [
    'TAUTH_CODE'   => ['Code', 'code', true, null],
    'TAUTH_NAME'   => ['Name', 'text', true, null],
    'SH_NAME'      => ['Short Name', 'text', true, null],
    'TAUTH_TYPE'   => ['Authority Type', 'select', true, 'types'],
    'PAY_MODE'     => ['Pay Mode', 'select', false, 'payModes'],
    'CR_TERM'      => ['Credit Term', 'select', false, 'creditTerms'],
    'CREDIT_PRD'   => ['Credit Period', 'number', false, null],
    'ACCT_CODE_AP' => ['A/c Payable', 'select', false, 'accounts'],
    'CCTR_CODE_AP' => ['Cost Center Payable', 'select', false, 'cctr'],
    'CHQ_NAME'     => ['Cheque Name', 'text', false, null],
    'ADDR1'        => ['Address 1', 'text', false, null],
    'ADDR2'        => ['Address 2', 'text', false, null],
    'CITY'         => ['City', 'text', false, null],
    'PIN'          => ['Pin', 'pin', false, null],
    'STATE_CODE'   => ['State', 'select', false, 'states'],
    'COUNT_CODE'   => ['Country', 'select', false, 'countries'],
    'STAN_CODE'    => ['Station', 'select', false, 'stations'],
    'CONT_PERS'    => ['Contact Person', 'text', false, null],
    'BANK_REF'     => ['Bank Ref', 'text', false, null],
    'AC_NO'        => ['A/c No', 'text', false, null],
    'AC_IFSC_NO'   => ['IFSC Code', 'text', false, null],
];

/* ---------- access ---------- */
$eppTaAccess = multiRec(
    "SELECT 1 AS OK
       FROM BCS_USER_RIGHTS B
       JOIN BCS_PROFILE_MENU C ON C.PROFILE_ID = B.PROFILE_ID AND C.STATUS = 'A'
       JOIN BCS_SUBMENU F ON F.ID = C.SUB_MENU_ID AND F.STATUS = 'A'
      WHERE TRIM(B.USER_CODE) = :p_emp_code AND NVL(B.STATUS, 'A') = 'A'
        AND LOWER(TRIM(F.PROC)) LIKE 'tax_authority.php%'
        AND ROWNUM = 1",
    [':p_emp_code' => $empCode]
);
if (empty($eppTaAccess)) {
    apiResponse(false, "You don't have access to Tax Authority.", null, 403);
}

/** Column sizes: {COLUMN: length} for text columns, {COLUMN: digits} for numbers. */
function eppTaSizes(): array
{
    static $sizes = null;
    if ($sizes !== null) {
        return $sizes;
    }
    $sizes = [];
    foreach (multiRec(
        "SELECT COLUMN_NAME, DATA_TYPE, CHAR_LENGTH, DATA_PRECISION FROM ALL_TAB_COLUMNS
          WHERE OWNER = SYS_CONTEXT('USERENV', 'CURRENT_SCHEMA') AND TABLE_NAME = :p_table",
        [':p_table' => EPP_TA_TABLE]
    ) ?: [] as $c) {
        $size = $c['DATA_TYPE'] === 'NUMBER' ? (int)$c['DATA_PRECISION'] : (int)$c['CHAR_LENGTH'];
        if ($size > 0) {
            $sizes[$c['COLUMN_NAME']] = $size;
        }
    }
    return $sizes;
}

/** Rows {V, D} -> [{value, label: "CODE - DESC"}]. */
function eppTaOpts(array $rows): array
{
    return array_map(function ($r) {
        $v = trim((string)$r['V']);
        $d = trim((string)($r['D'] ?? ''));
        return ['value' => $v, 'label' => $v . ($d !== '' && $d !== $v ? " - {$d}" : '')];
    }, $rows ?: []);
}

/** The select lists of the page (cost centres depend on the account: eppTaCctrs). */
function eppTaOptions(): array
{
    // Types in use that the old list didn't have (e.g. an old "F") stay selectable.
    $types = EPP_TA_TYPES;
    foreach (multiRec("SELECT DISTINCT TRIM(TAUTH_TYPE) AS T FROM BCS_TAX_AUTHORITY WHERE TAUTH_TYPE IS NOT NULL") ?: [] as $r) {
        if ($r['T'] !== '' && !in_array($r['T'], $types, true)) {
            $types[] = $r['T'];
        }
    }
    sort($types);

    return [
        'types'       => array_map(fn($t) => ['value' => $t, 'label' => $t], $types),
        'payModes'    => array_map(fn($v, $l) => ['value' => $v, 'label' => $l], array_keys(EPP_TA_PAY_MODES), EPP_TA_PAY_MODES),
        'creditTerms' => eppTaOpts(multiRec("SELECT CR_TERM AS V, DESCR AS D FROM BCS_CREDIT_TERMS WHERE STATUS = 'A' ORDER BY CR_TERM")),
        'accounts'    => eppTaOpts(multiRec("SELECT ACCT_CODE AS V, DESCR AS D FROM BCS_ACCOUNTS WHERE STATUS = 'A' ORDER BY ACCT_CODE")),
        'states'      => eppTaOpts(multiRec("SELECT STATE_CODE AS V, DESCR AS D FROM BCS_STATE WHERE STATUS = 'A' ORDER BY STATE_CODE")),
        'countries'   => eppTaOpts(multiRec("SELECT COUNT_CODE AS V, DESCR AS D FROM BCS_COUNTRY WHERE STATUS = 'A' ORDER BY COUNT_CODE")),
        'stations'    => eppTaOpts(multiRec("SELECT STAN_CODE AS V, DESCR AS D FROM BCS_STATION WHERE STATUS = 'A' ORDER BY STAN_CODE")),
    ];
}

/** Active cost centres of an account: [{value, label}]. */
function eppTaCctrs(string $acct): array
{
    if ($acct === '') {
        return [];
    }
    return eppTaOpts(multiRec(
        "SELECT A.CCTR_CODE AS V, C.DESCR AS D FROM BCS_COSTCTR C JOIN BCS_ACCT_CCTR A ON A.CCTR_CODE = C.CCTR_CODE
          WHERE C.STATUS = 'A' AND A.ACCT_CODE = :p_acct ORDER BY 1",
        [':p_acct' => $acct]
    ));
}

/** Authorities for the picker, by code: [{code, label, status}]. */
function eppTaList(): array
{
    return array_map(fn($r) => [
        'code'   => trim((string)$r['TAUTH_CODE']),
        'label'  => trim((string)$r['TAUTH_CODE']) . ' - ' . trim((string)$r['TAUTH_NAME']),
        'status' => trim((string)$r['STATUS']),
    ], multiRec("SELECT TAUTH_CODE, TAUTH_NAME, STATUS FROM BCS_TAX_AUTHORITY ORDER BY TAUTH_CODE") ?: []);
}

/** One authority: { code, status, changedOn, changedBy, values: {FIELD: text}, cctr }; null when not found. */
function eppTaGet(string $code): ?array
{
    $cols = array_map(fn($c) => $c === 'CREDIT_PRD' ? "TO_CHAR(CREDIT_PRD) AS CREDIT_PRD" : $c, array_keys(EPP_TA_FIELDS));
    $rows = multiRec(
        "SELECT " . implode(', ', $cols) . ", STATUS, TO_CHAR(CHG_ON, 'DD-Mon-YYYY HH24:MI') AS CHG_ON_TXT, CHG_BY
           FROM BCS_TAX_AUTHORITY WHERE TAUTH_CODE = :p_code",
        [':p_code' => $code]
    );
    if (empty($rows)) {
        return null;
    }
    $r = $rows[0];
    $values = [];
    foreach (array_keys(EPP_TA_FIELDS) as $f) {
        $values[$f] = trim((string)($r[$f] ?? ''));
    }
    return [
        'code'      => $values['TAUTH_CODE'],
        'status'    => trim((string)($r['STATUS'] ?? '')),
        'changedOn' => (string)($r['CHG_ON_TXT'] ?? ''),
        'changedBy' => trim((string)($r['CHG_BY'] ?? '')),
        'values'    => $values,
        'cctr'      => eppTaCctrs($values['ACCT_CODE_AP']),
    ];
}

/** Runs one statement in the open transaction; returns the rows changed. */
function eppTaExec(string $sql, array &$binds): int
{
    global $sql___func___con;

    $stmt = oci_parse($sql___func___con, $sql);
    if (!$stmt) {
        throw new RuntimeException(oci_error($sql___func___con)['message'] ?? 'Unable to prepare the query.');
    }
    foreach ($binds as $name => $value) {
        oci_bind_by_name($stmt, $name, $binds[$name]);
    }
    if (!@oci_execute($stmt, OCI_NO_AUTO_COMMIT)) {
        $error = oci_error($stmt) ?: [];
        oci_free_statement($stmt);
        throw new RuntimeException($error['message'] ?? 'Unable to save.', (int)($error['code'] ?? 0));
    }
    $count = oci_num_rows($stmt);
    oci_free_statement($stmt);

    return $count;
}
