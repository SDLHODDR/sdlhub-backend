<?php
/*
 * EPP > System > Tax Master > Tax Environments: one screen for the whole tax set-up
 * (old tax_codes.php + tax_environments.php):
 *
 *   Tax Code     BCS_TAX_CODES        key TAX_CODE
 *   Tax Base     BCS_TAX_BASE         key TAX_BASE = the tax code; its sequence BCS_TAX_BASED_SEQ
 *   Tax Set      BCS_TAX_SET          key TAX_SET = TAX_CODE = TAX_BASE = the tax code;
 *                                     its rates BCS_TAX_SET_RATE (TAX_SET, EFF_FROM)
 *   Environment  BCS_TAX_ENVIRONMENTS key TAX_ENV; its states BCS_TAX_ENV_STATE and tax code
 *                                     sequence BCS_TAX_ENV_SEQ
 * IDs of all these tables come from their insert triggers.
 *
 * Authorization, as one request per environment (task group "tax_environments"):
 * - A NEW record (code, base, set, rate, environment) is saved pending ('T'); it can be used
 *   on this screen straight away (a pending tax code can go into an environment's sequence).
 * - A change of an Active record keeps it Active (invoices keep working); the task is for
 *   review. A record that isn't Active (old 'N') becomes pending when changed.
 * - "Send for Authorization" raises / refreshes the environment's task. Authorizing it sets
 *   the environment and every pending tax code (with its base, set and rates) used in its
 *   sequence - or in those codes' base sequences - Active (EPP_TASK_RECORDS, eppTaskFlow.php).
 * State / sequence rows have no status: they apply as soon as they are saved (as before).
 *
 * Access: users with the Tax Environments or Tax Codes screen may view and change; users whose
 * profiles hold the tax_environments task may view (to authorize). Text is saved in capitals;
 * sizes come from the data dictionary.
 */

require_once __DIR__ . "/../common/eppHead.php";
require_once __DIR__ . "/../common/eppTaskFlow.php";

const EPP_TAX_TASK = 'tax_environments';
const EPP_TAX_TABLES = [
    'BCS_TAX_CODES', 'BCS_TAX_BASE', 'BCS_TAX_BASED_SEQ', 'BCS_TAX_SET', 'BCS_TAX_SET_RATE',
    'BCS_TAX_ENVIRONMENTS', 'BCS_TAX_ENV_STATE', 'BCS_TAX_ENV_SEQ',
];

/* Fixed lists. Codes already saved that a list doesn't have are added as they are. */
const EPP_TAX_EFFECTS = ['+' => 'Positive (+ve)', '-' => 'Negative (-ve)'];
const EPP_TAX_TYPES = ['C' => 'Charges', 'D' => 'Discount', 'E' => 'Excise', 'O' => 'Octroi', 'S' => 'Sales Tax', 'T' => 'TDS', 'F' => 'TCS'];
const EPP_TAX_ROUNDS = ['N' => 'None', 'X' => 'Next', 'R' => 'Near', 'P' => 'Previous'];
// The old page offered "R" twice (Rate, then MRP over it); MRP is saved as "M".
const EPP_TAX_APPLY_ON = ['G' => 'Gross Amount', 'N' => 'Net Amount', 'Q' => 'Quantity', 'R' => 'Rate', 'M' => 'MRP'];
const EPP_TAX_OPERATORS = ['A' => 'Add', 'D' => 'Division', 'M' => 'Multiple', 'S' => 'Subtract'];
const EPP_TAX_RATE_TYPES = ['Q' => 'Quantity * Rate', 'P' => 'Percent', 'F' => 'Fixed', 'M' => 'Multiplier'];
const EPP_TAX_YES_NO = ['Y' => 'Yes', 'N' => 'No'];

/*
 * Form fields by section: name => [label, type, required, options key].
 * Types: key (the record's code, typed for a new one), text, group (tax group: picked or typed),
 * num (decimal), int (digits), select, multi (comma list), date (YYYY-MM-DD).
 */
const EPP_TAX_FIELDS = [
    'code' => [
        'TAX_CODE'    => ['Tax Code', 'key', true, null],
        'DESCR'       => ['Description', 'text', true, null],
        'EFFECT'      => ['Effect', 'select', true, 'effects'],
        'TAUTH_CODE'  => ['Tax Authority', 'select', false, 'authorities'],
        'ACCT_CODE'   => ['A/c', 'select', false, 'accounts'],
        'CCTR_CODE'   => ['Cost Center', 'select', false, 'cctr:ACCT_CODE'],
        'TAX_GROUP'   => ['Tax Group', 'group', true, null],
        'TAX_TYPE'    => ['Tax Type', 'select', false, 'taxTypes'],
        'ROUND'       => ['Round', 'select', false, 'rounds'],
        'ROUND_TO'    => ['Round To', 'num', false, null],
        'PAY_TAX'     => ['Hold & Pay', 'select', false, 'yesNo'],
        'PRINT_TAX'   => ['Print Tax on Document', 'select', false, 'yesNo'],
        'EDIT_OPTION' => ['Edit Option', 'select', false, 'yesNo'],
        'SERIES_EDIT' => ['Series Edit', 'multi', false, 'tranRefs'],
    ],
    'base' => [
        'APPLY_ON'       => ['Apply On', 'select', true, 'applyOn'],
        'APPLY_PERC'     => ['Apply Percentage', 'num', true, null],
        'APPLY_OPERATOR' => ['Apply Operator', 'select', false, 'operators'],
    ],
    'baseSeq' => [
        'TAX_CODE' => ['Tax Code', 'select', true, 'seqCodes'],
        'SEQ_NO'   => ['Sequence', 'int', true, null],
    ],
    'set' => [
        'SLAB_BASE'      => ['Slab Base', 'select', true, 'applyOn'],
        'RECO_PERC'      => ['Reco %', 'num', false, null],
        'ACCT_CODE_RECO' => ['A/c Reco', 'select', false, 'accounts'],
        'CCTR_CODE_RECO' => ['Cost Center Reco', 'select', false, 'cctr:ACCT_CODE_RECO'],
        'HOLD_TAX'       => ['Hold Tax', 'select', false, 'yesNo'],
    ],
    'rate' => [
        'EFF_FROM'  => ['Effect From', 'date', true, null],
        'EFF_TO'    => ['Effect To', 'date', false, null],
        'RATE'      => ['Rate', 'num', true, null],
        'RATE_SLAB' => ['Rate Slab', 'text', true, null],
        'TAX_TYPE'  => ['Tax Type', 'select', false, 'rateTypes'],
        'MIN_SLAB'  => ['Minimum Slab', 'num', false, null],
        'MAX_SLAB'  => ['Maximum Slab', 'num', false, null],
    ],
    'env' => [
        'TAX_ENV' => ['Tax Environment Code', 'key', true, null],
        'DESCR'   => ['Description', 'text', true, null],
        // "Valid up to": sales orders use an environment only while NVL(STATUS_DATE, 01-Jan-3000) >= the order date.
        'STATUS_DATE' => ['Valid Up To', 'date', false, null],
    ],
    'envState' => [
        'STATE_CODE_FR' => ['State Code From', 'select', true, 'states'],
        'STATE_CODE_TO' => ['State Code To', 'select', true, 'states'],
        'TAX_CLASS'     => ['Tax Class', 'select', true, 'taxClasses'],
        'TAX_CHAP'      => ['Tax Chapter', 'select', true, 'taxChapters'],
    ],
    'envSeq' => [
        'REF_SER'  => ['Reference Series', 'select', true, 'tranRefs'],
        'SEQ_NO'   => ['Sequence No', 'int', true, null],
        'TAX_CODE' => ['Tax Code', 'select', true, 'seqCodes'],
    ],
];

/** The table of each section (sizes are checked against it). */
const EPP_TAX_SECTION_TABLE = [
    'code' => 'BCS_TAX_CODES', 'base' => 'BCS_TAX_BASE', 'baseSeq' => 'BCS_TAX_BASED_SEQ', 'set' => 'BCS_TAX_SET',
    'rate' => 'BCS_TAX_SET_RATE', 'env' => 'BCS_TAX_ENVIRONMENTS', 'envState' => 'BCS_TAX_ENV_STATE', 'envSeq' => 'BCS_TAX_ENV_SEQ',
];

/* ---------------------------------------------------------------- access */

/**
 * 'edit' (has the Tax Environments or Tax Codes screen) or 'view' (may authorize the
 * environment task). Stops with 403 when neither, or when $needEdit and the user can only view.
 */
function eppTaxAccess(string $empCode, bool $needEdit = false): string
{
    $menu = multiRec(
        "SELECT 1 AS OK
           FROM BCS_USER_RIGHTS B
           JOIN BCS_PROFILE_MENU C ON C.PROFILE_ID = B.PROFILE_ID AND C.STATUS = 'A'
           JOIN BCS_SUBMENU F ON F.ID = C.SUB_MENU_ID AND F.STATUS = 'A'
          WHERE TRIM(B.USER_CODE) = :p_emp_code AND NVL(B.STATUS, 'A') = 'A'
            AND (LOWER(TRIM(F.PROC)) LIKE 'tax_environments.php%' OR LOWER(TRIM(F.PROC)) LIKE 'tax_codes.php%')
            AND ROWNUM = 1",
        [':p_emp_code' => $empCode]
    );
    if (!empty($menu)) {
        return 'edit';
    }
    $master = eppTaskMaster(EPP_TAX_TASK);
    if (!$needEdit && $master && eppTaskHasProfile((string)$master['ID'], $empCode)) {
        return 'view';
    }
    apiResponse(false, $needEdit ? "You can't change the tax set-up." : "You don't have access to Tax Environments.", null, 403);
}

/* ---------------------------------------------------------------- sizes and lists */

/** Column sizes: {TABLE: {COLUMN: length, or [precision, scale] for numbers}}. */
function eppTaxSizes(): array
{
    static $sizes = null;
    if ($sizes !== null) {
        return $sizes;
    }
    $binds = [];
    foreach (EPP_TAX_TABLES as $i => $t) {
        $binds[":p_t{$i}"] = $t;
    }
    $sizes = [];
    foreach (multiRec(
        "SELECT TABLE_NAME, COLUMN_NAME, DATA_TYPE, CHAR_LENGTH, DATA_PRECISION, DATA_SCALE FROM ALL_TAB_COLUMNS
          WHERE OWNER = SYS_CONTEXT('USERENV', 'CURRENT_SCHEMA') AND TABLE_NAME IN (" . implode(', ', array_keys($binds)) . ")",
        $binds
    ) ?: [] as $c) {
        $sizes[$c['TABLE_NAME']][$c['COLUMN_NAME']] = $c['DATA_TYPE'] === 'NUMBER'
            ? [(int)$c['DATA_PRECISION'], (int)$c['DATA_SCALE']]
            : (int)$c['CHAR_LENGTH'];
    }
    return $sizes;
}

/** Rows {V, D} -> [{value, label: "CODE - DESC"}]. */
function eppTaxOpts(array $rows): array
{
    return array_map(function ($r) {
        $v = trim((string)$r['V']);
        $d = trim((string)($r['D'] ?? ''));
        return ['value' => $v, 'label' => $v . ($d !== '' && $d !== $v ? " - {$d}" : '')];
    }, $rows ?: []);
}

/** A fixed list as options, plus the codes already saved in $table.$col that it lacks. */
function eppTaxFixed(array $map, ?string $table = null, ?string $col = null): array
{
    $opts = array_map(fn($v, $l) => ['value' => (string)$v, 'label' => $l], array_keys($map), $map);
    if ($table && $col) {
        foreach (multiRec("SELECT DISTINCT TRIM({$col}) AS V FROM {$table} WHERE {$col} IS NOT NULL ORDER BY 1") ?: [] as $r) {
            if ($r['V'] !== '' && !isset($map[$r['V']])) {
                $opts[] = ['value' => $r['V'], 'label' => $r['V']];
            }
        }
    }
    return $opts;
}

/** Tax codes that may go into a sequence: Active or pending (pending ones are marked). */
function eppTaxSeqCodes(): array
{
    return array_map(fn($r) => [
        'value' => trim((string)$r['V']),
        'label' => trim((string)$r['V']) . ' - ' . trim((string)$r['D']) . ($r['STATUS'] === 'T' ? ' (pending)' : ''),
    ], multiRec("SELECT TAX_CODE AS V, DESCR AS D, STATUS FROM BCS_TAX_CODES WHERE STATUS IN ('A', 'T') ORDER BY TAX_CODE") ?: []);
}

/** The select lists of the page (cost centres depend on an account: eppTaxCctrs). */
function eppTaxOptions(): array
{
    static $options = null;
    if ($options !== null) {
        return $options;
    }
    $options = [
        'effects'     => eppTaxFixed(EPP_TAX_EFFECTS, 'BCS_TAX_CODES', 'EFFECT'),
        'taxTypes'    => eppTaxFixed(EPP_TAX_TYPES, 'BCS_TAX_CODES', 'TAX_TYPE'),
        'rounds'      => eppTaxFixed(EPP_TAX_ROUNDS, 'BCS_TAX_CODES', 'ROUND'),
        'applyOn'     => eppTaxFixed(EPP_TAX_APPLY_ON, 'BCS_TAX_BASE', 'APPLY_ON'),
        'operators'   => eppTaxFixed(EPP_TAX_OPERATORS, 'BCS_TAX_BASE', 'APPLY_OPERATOR'),
        'rateTypes'   => eppTaxFixed(EPP_TAX_RATE_TYPES, 'BCS_TAX_SET_RATE', 'TAX_TYPE'),
        'yesNo'       => eppTaxFixed(EPP_TAX_YES_NO),
        'authorities' => eppTaxOpts(multiRec("SELECT TAUTH_CODE AS V, TAUTH_NAME AS D FROM BCS_TAX_AUTHORITY WHERE STATUS = 'A' ORDER BY TAUTH_CODE")),
        'accounts'    => eppTaxOpts(multiRec("SELECT ACCT_CODE AS V, DESCR AS D FROM BCS_ACCOUNTS WHERE STATUS = 'A' ORDER BY ACCT_CODE")),
        'taxGroups'   => eppTaxOpts(multiRec("SELECT DISTINCT TRIM(TAX_GROUP) AS V, NULL AS D FROM BCS_TAX_CODES WHERE TAX_GROUP IS NOT NULL ORDER BY 1")),
        'tranRefs'    => eppTaxOpts(multiRec("SELECT TRIM(TRAN_REF) AS V, DESCR AS D FROM BCS_TRAN_REF WHERE STATUS = 'A' ORDER BY TRAN_REF")),
        'states'      => eppTaxOpts(multiRec("SELECT STATE_CODE AS V, DESCR AS D FROM BCS_STATE WHERE STATUS = 'A' ORDER BY STATE_CODE")),
        'taxClasses'  => eppTaxOpts(multiRec("SELECT TAX_CLASS AS V, DESCR AS D FROM BCS_TAXCLASS WHERE STATUS = 'A' ORDER BY TAX_CLASS")),
        'taxChapters' => eppTaxOpts(multiRec("SELECT TAX_CHAP AS V, DESCR AS D FROM BCS_TAXCHAP WHERE STATUS = 'A' ORDER BY TAX_CHAP")),
        'seqCodes'    => eppTaxSeqCodes(),
    ];
    return $options;
}

/** Active cost centres of an account: [{value, label}]. */
function eppTaxCctrs(string $acct): array
{
    if ($acct === '') {
        return [];
    }
    return eppTaxOpts(multiRec(
        "SELECT A.CCTR_CODE AS V, C.DESCR AS D FROM BCS_COSTCTR C JOIN BCS_ACCT_CCTR A ON A.CCTR_CODE = C.CCTR_CODE
          WHERE C.STATUS = 'A' AND A.ACCT_CODE = :p_acct ORDER BY 1",
        [':p_acct' => $acct]
    ));
}

/* ---------------------------------------------------------------- reading */

/** Pickers: environments and tax codes, by code: [{code, label, status}]. */
/** " (Inactive)" / " (Pending)" after a picker label of a record that isn't Active. */
function eppTaxStatusTag(?string $status): string
{
    $status = trim((string)$status);
    return $status === 'A' ? '' : ($status === 'T' ? ' (Pending)' : ' (Inactive)');
}

function eppTaxEnvList(): array
{
    return array_map(fn($r) => [
        'code'   => trim((string)$r['C']),
        'label'  => trim((string)$r['C']) . ' - ' . trim((string)$r['D']) . eppTaxStatusTag($r['S'])
                    . ($r['S'] === 'A' && $r['EXPIRED'] === 'Y' ? ' (Expired)' : ''),
        'status' => trim((string)$r['S']),
    ], multiRec(
        "SELECT TAX_ENV AS C, DESCR AS D, STATUS AS S,
                CASE WHEN STATUS_DATE < TRUNC(SYSDATE) THEN 'Y' ELSE 'N' END AS EXPIRED
           FROM BCS_TAX_ENVIRONMENTS ORDER BY TAX_ENV"
    ) ?: []);
}

function eppTaxCodeList(): array
{
    return array_map(fn($r) => [
        'code' => trim((string)$r['C']), 'label' => trim((string)$r['C']) . ' - ' . trim((string)$r['D']) . eppTaxStatusTag($r['S']),
        'status' => trim((string)$r['S']),
    ], multiRec("SELECT TAX_CODE AS C, DESCR AS D, STATUS AS S FROM BCS_TAX_CODES ORDER BY TAX_CODE") ?: []);
}

/** Open task of an environment ('' when none). */
function eppTaxOpenTask(string $env): string
{
    $master = eppTaskMaster(EPP_TAX_TASK);
    if (!$master) {
        return '';
    }
    $rows = multiRec(
        "SELECT MAX(ID) AS ID FROM BCS_USER_TASKS WHERE TASK_ID = :p_tid AND TRAN_CODE = :p_code AND STATUS = 'O'",
        [':p_tid' => $master['ID'], ':p_code' => $env]
    );
    return (string)($rows[0]['ID'] ?? '');
}

/**
 * Pending tax codes the environment's authorization covers: [{code, descr, parts: [Tax Code, Tax Base, ...]}]
 * (parts: what of the code is pending).
 */
function eppTaxEnvPending(string $env): array
{
    $rows = multiRec(
        "SELECT C.TAX_CODE, C.DESCR,
                C.STATUS AS CODE_ST,
                (SELECT B.STATUS FROM BCS_TAX_BASE B WHERE B.TAX_BASE = C.TAX_CODE) AS BASE_ST,
                (SELECT T.STATUS FROM BCS_TAX_SET T WHERE T.TAX_SET = C.TAX_CODE) AS SET_ST,
                (SELECT COUNT(*) FROM BCS_TAX_SET_RATE R WHERE R.TAX_SET = C.TAX_CODE AND R.STATUS = 'T') AS RATES_T
           FROM BCS_TAX_CODES C
          WHERE C.TAX_CODE IN (" . EPP_TASK_TAX_ENV_CODES . ")
          ORDER BY C.TAX_CODE",
        [':p_code' => $env]
    );
    $out = [];
    foreach ($rows ?: [] as $r) {
        $parts = [];
        if ($r['CODE_ST'] === 'T') {
            $parts[] = 'Tax Code';
        }
        if ($r['BASE_ST'] === 'T') {
            $parts[] = 'Tax Base';
        }
        if ($r['SET_ST'] === 'T') {
            $parts[] = 'Tax Set';
        }
        if ((int)$r['RATES_T'] > 0) {
            $parts[] = (int)$r['RATES_T'] === 1 ? '1 rate' : "{$r['RATES_T']} rates";
        }
        if ($parts) {
            $out[] = ['code' => trim((string)$r['TAX_CODE']), 'descr' => trim((string)$r['DESCR']), 'parts' => $parts];
        }
    }
    return $out;
}

/** One environment with its states, sequence and what its authorization covers; null when not found. */
function eppTaxEnvGet(string $env): ?array
{
    $rows = multiRec(
        "SELECT TAX_ENV, DESCR, SITE_CODE, STATUS, TO_CHAR(CHG_ON, 'DD-Mon-YYYY HH24:MI') AS CHG_ON_TXT, CHG_BY,
                TO_CHAR(STATUS_DATE, 'YYYY-MM-DD') AS STATUS_DATE, TO_CHAR(STATUS_DATE, 'DD-Mon-YYYY') AS STATUS_DATE_TXT,
                CASE WHEN STATUS_DATE < TRUNC(SYSDATE) THEN 'Y' ELSE 'N' END AS EXPIRED
           FROM BCS_TAX_ENVIRONMENTS WHERE TAX_ENV = :p_env",
        [':p_env' => $env]
    );
    if (empty($rows)) {
        return null;
    }
    $r = $rows[0];
    $states = multiRec(
        "SELECT A.ID, A.STATE_CODE_FR, B.DESCR AS FR_NAME, A.STATE_CODE_TO, BB.DESCR AS TO_NAME,
                A.TAX_CLASS, D.DESCR AS CLASS_NAME, A.TAX_CHAP, C.DESCR AS CHAP_NAME
           FROM BCS_TAX_ENV_STATE A
           LEFT JOIN BCS_STATE B ON B.STATE_CODE = A.STATE_CODE_FR
           LEFT JOIN BCS_STATE BB ON BB.STATE_CODE = A.STATE_CODE_TO
           LEFT JOIN BCS_TAXCLASS D ON D.TAX_CLASS = A.TAX_CLASS
           LEFT JOIN BCS_TAXCHAP C ON C.TAX_CHAP = A.TAX_CHAP
          WHERE A.TAX_ENV = :p_env
          ORDER BY A.STATE_CODE_FR, A.STATE_CODE_TO, A.TAX_CLASS, A.TAX_CHAP",
        [':p_env' => $env]
    );
    // Rate in force today (the latest start when periods overlap).
    $seqs = multiRec(
        "SELECT A.ID, TRIM(A.REF_SER) AS REF_SER, R.DESCR AS REF_NAME, A.SEQ_NO, A.TAX_CODE, C.DESCR AS CODE_NAME, C.STATUS AS CODE_STATUS,
                (SELECT MAX(X.RATE) KEEP (DENSE_RANK LAST ORDER BY X.EFF_FROM) FROM BCS_TAX_SET_RATE X
                  WHERE X.TAX_SET = A.TAX_CODE AND TRUNC(SYSDATE) BETWEEN X.EFF_FROM AND NVL(X.EFF_TO, DATE '3000-01-01')) AS RATE
           FROM BCS_TAX_ENV_SEQ A
           LEFT JOIN BCS_TAX_CODES C ON C.TAX_CODE = A.TAX_CODE
           LEFT JOIN BCS_TRAN_REF R ON TRIM(R.TRAN_REF) = TRIM(A.REF_SER)
          WHERE A.TAX_ENV = :p_env
          ORDER BY A.REF_SER, A.SEQ_NO",
        [':p_env' => $env]
    );
    $name = fn($code, $descr) => trim((string)$code) . (trim((string)$descr) !== '' ? ' - ' . trim((string)$descr) : '');

    return [
        'code'      => trim((string)$r['TAX_ENV']),
        'descr'     => trim((string)$r['DESCR']),
        'validTo'   => (string)($r['STATUS_DATE'] ?? ''),
        'validToText' => (string)($r['STATUS_DATE_TXT'] ?? ''),
        'expired'   => ($r['EXPIRED'] ?? 'N') === 'Y',
        'site'      => trim((string)($r['SITE_CODE'] ?? '')),
        'status'    => trim((string)($r['STATUS'] ?? '')),
        'changedOn' => (string)($r['CHG_ON_TXT'] ?? ''),
        'changedBy' => trim((string)($r['CHG_BY'] ?? '')),
        'openTask'  => eppTaxOpenTask(trim((string)$r['TAX_ENV'])),
        'pending'   => eppTaxEnvPending(trim((string)$r['TAX_ENV'])),
        'states'    => array_map(fn($s) => [
            'id'       => (string)$s['ID'],
            'from'     => $name($s['STATE_CODE_FR'], $s['FR_NAME']),
            'to'       => $name($s['STATE_CODE_TO'], $s['TO_NAME']),
            'taxClass' => $name($s['TAX_CLASS'], $s['CLASS_NAME']),
            'taxChap'  => $name($s['TAX_CHAP'], $s['CHAP_NAME']),
        ], $states ?: []),
        'seqs'      => array_map(fn($s) => [
            'id'         => (string)$s['ID'],
            'refSer'     => $name($s['REF_SER'], $s['REF_NAME']),
            'seqNo'      => (string)$s['SEQ_NO'],
            'taxCode'    => trim((string)$s['TAX_CODE']),
            'descr'      => trim((string)($s['CODE_NAME'] ?? '')),
            'codeStatus' => trim((string)($s['CODE_STATUS'] ?? '')),
            'rate'       => $s['RATE'] === null ? null : (float)$s['RATE'],
        ], $seqs ?: []),
    ];
}

/** Number columns as text without Oracle's ".5" style (0.5). */
function eppTaxNum($v): string
{
    if ($v === null || $v === '') {
        return '';
    }
    $s = (string)$v;
    return $s[0] === '.' ? '0' . $s : (substr($s, 0, 2) === '-.' ? '-0' . substr($s, 1) : $s);
}

/** Values of one section's fields from a row (numbers as text, dates as YYYY-MM-DD). */
function eppTaxValues(string $section, ?array $row): array
{
    $out = [];
    foreach (EPP_TAX_FIELDS[$section] as $f => [, $type]) {
        $v = $row[$f] ?? null;
        $out[$f] = $type === 'num' || $type === 'int' ? eppTaxNum($v) : trim((string)($v ?? ''));
        if ($type === 'multi') {
            $out[$f] = $out[$f] === '' ? [] : array_values(array_filter(array_map('trim', explode(',', $out[$f]))));
        }
    }
    return $out;
}

/**
 * One tax code with its base (+ sequence), set (+ rates) and where it is used; null when not found.
 * base / set are null when not set up yet.
 */
function eppTaxCodeGet(string $code): ?array
{
    $rows = multiRec(
        "SELECT TAX_CODE, DESCR, EFFECT, TAUTH_CODE, ACCT_CODE, CCTR_CODE, TAX_GROUP, TAX_TYPE, ROUND, TO_CHAR(ROUND_TO) AS ROUND_TO,
                PAY_TAX, PRINT_TAX, EDIT_OPTION, SERIES_EDIT, STATUS, TO_CHAR(CHG_ON, 'DD-Mon-YYYY HH24:MI') AS CHG_ON_TXT, CHG_BY
           FROM BCS_TAX_CODES WHERE TAX_CODE = :p_code",
        [':p_code' => $code]
    );
    if (empty($rows)) {
        return null;
    }
    $r = $rows[0];
    $base = multiRec(
        "SELECT APPLY_ON, TO_CHAR(APPLY_PERC) AS APPLY_PERC, APPLY_OPERATOR, STATUS FROM BCS_TAX_BASE WHERE TAX_BASE = :p_code",
        [':p_code' => $code]
    );
    $baseSeq = multiRec(
        "SELECT A.ID, A.TAX_CODE, C.DESCR, A.SEQ_NO FROM BCS_TAX_BASED_SEQ A LEFT JOIN BCS_TAX_CODES C ON C.TAX_CODE = A.TAX_CODE
          WHERE A.TAX_BASE = :p_code ORDER BY LPAD(A.SEQ_NO, 3, '0'), A.TAX_CODE",
        [':p_code' => $code]
    );
    $set = multiRec(
        "SELECT SLAB_BASE, TO_CHAR(RECO_PERC) AS RECO_PERC, ACCT_CODE_RECO, CCTR_CODE_RECO, HOLD_TAX, STATUS
           FROM BCS_TAX_SET WHERE TAX_SET = :p_code",
        [':p_code' => $code]
    );
    $rates = multiRec(
        "SELECT ID, TO_CHAR(EFF_FROM, 'DD-Mon-YYYY') AS EFF_FROM, TO_CHAR(EFF_TO, 'DD-Mon-YYYY') AS EFF_TO, TO_CHAR(RATE) AS RATE,
                RATE_SLAB, TAX_TYPE, TO_CHAR(MIN_SLAB) AS MIN_SLAB, TO_CHAR(MAX_SLAB) AS MAX_SLAB, STATUS
           FROM BCS_TAX_SET_RATE WHERE TAX_SET = :p_code ORDER BY EFF_FROM DESC, ID DESC",
        [':p_code' => $code]
    );
    $used = multiRec(
        "SELECT DISTINCT TAX_ENV FROM BCS_TAX_ENV_SEQ WHERE TAX_CODE = :p_code ORDER BY 1",
        [':p_code' => $code]
    );
    $rateTypes = array_column(eppTaxOptions()['rateTypes'], 'label', 'value');

    return [
        'code'      => trim((string)$r['TAX_CODE']),
        'descr'     => trim((string)$r['DESCR']),
        'status'    => trim((string)($r['STATUS'] ?? '')),
        'changedOn' => (string)($r['CHG_ON_TXT'] ?? ''),
        'changedBy' => trim((string)($r['CHG_BY'] ?? '')),
        'values'    => eppTaxValues('code', $r),
        'cctr'      => eppTaxCctrs(trim((string)($r['ACCT_CODE'] ?? ''))),
        'base'      => $base ? ['status' => trim((string)$base[0]['STATUS']), 'values' => eppTaxValues('base', $base[0])] : null,
        'baseSeq'   => array_map(fn($s) => [
            'id' => (string)$s['ID'], 'taxCode' => trim((string)$s['TAX_CODE']), 'descr' => trim((string)($s['DESCR'] ?? '')),
            'seqNo' => trim((string)$s['SEQ_NO']),
        ], $baseSeq ?: []),
        'set'       => $set ? [
            'status' => trim((string)$set[0]['STATUS']),
            'values' => eppTaxValues('set', $set[0]),
            'cctr'   => eppTaxCctrs(trim((string)($set[0]['ACCT_CODE_RECO'] ?? ''))),
        ] : null,
        'rates'     => array_map(fn($x) => [
            'id' => (string)$x['ID'], 'effFrom' => (string)$x['EFF_FROM'], 'effTo' => (string)($x['EFF_TO'] ?? ''),
            'rate' => eppTaxNum($x['RATE']), 'rateSlab' => trim((string)$x['RATE_SLAB']),
            'taxType' => $rateTypes[trim((string)$x['TAX_TYPE'])] ?? trim((string)$x['TAX_TYPE']),
            'minSlab' => eppTaxNum($x['MIN_SLAB']), 'maxSlab' => eppTaxNum($x['MAX_SLAB']), 'status' => trim((string)$x['STATUS']),
        ], $rates ?: []),
        'usedIn'    => array_map(fn($u) => trim((string)$u['TAX_ENV']), $used ?: []),
    ];
}

/* ---------------------------------------------------------------- saving */

/** Runs one statement in the open transaction; returns the rows changed. Throws (with the ORA code) on failure. */
function eppTaxExec(string $sql, array &$binds): int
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

/** Status after a change: an Active record stays Active, anything else becomes pending. */
function eppTaxNextStatus(?string $current): string
{
    return $current === 'A' ? 'A' : 'T';
}

/**
 * Checks and cleans the posted row of a section. Returns [values, errors].
 * $current: the saved values (a saved select value no longer in its list may stay).
 */
function eppTaxCheck(string $section, array $row, ?array $current = null): array
{
    $table = EPP_TAX_SECTION_TABLE[$section];
    $sizes = eppTaxSizes()[$table] ?? [];
    $options = eppTaxOptions();
    $v = [];
    $errors = [];

    foreach (EPP_TAX_FIELDS[$section] as $f => [$label, $type, $required, $optKey]) {
        $raw = $row[$f] ?? '';
        if ($type === 'multi') {
            $list = is_array($raw) ? $raw : explode(',', (string)$raw);
            $value = array_values(array_unique(array_filter(array_map(fn($x) => mb_strtoupper(trim((string)$x)), $list), 'strlen')));
        } else {
            $value = trim(preg_replace('/\s+/u', ' ', (string)$raw));
            $value = $type === 'date' ? $value : mb_strtoupper($value);
        }
        $v[$f] = $value;
        $name = mb_strtolower($label);

        if ($value === '' || $value === []) {
            if ($required) {
                $errors[$f] = ($type === 'select' || $type === 'group' ? "Please select the " : "Please enter the ") . "{$name}.";
            }
            continue;
        }
        if ($type === 'select' || $type === 'multi') {
            if (strpos((string)$optKey, 'cctr:') === 0) {
                $acctField = substr($optKey, 5);
                $allowed = array_column(eppTaxCctrs(mb_strtoupper(trim((string)($row[$acctField] ?? '')))), 'value');
            } else {
                $allowed = array_column($options[$optKey] ?? [], 'value');
            }
            $saved = $current[$f] ?? null;
            $bad = array_filter((array)$value, fn($x) => !in_array($x, $allowed, true) && !in_array($x, (array)$saved, true));
            if ($bad) {
                $errors[$f] = "Please select a valid {$name}.";
            } elseif ($type === 'multi' && !empty($sizes[$f]) && mb_strlen(implode(',', $value)) > $sizes[$f]) {
                $errors[$f] = "Too many {$name} values selected.";
            }
            continue;
        }
        if ($type === 'date') {
            $ok = preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)
                && checkdate((int)substr($value, 5, 2), (int)substr($value, 8, 2), (int)substr($value, 0, 4));
            if (!$ok) {
                $errors[$f] = "Please select a valid {$name}.";
            }
            continue;
        }
        $size = $sizes[$f] ?? null;
        if ($type === 'num' || $type === 'int') {
            if ($type === 'int' ? !ctype_digit($value) : !preg_match('/^\d+(\.\d+)?$/', $value)) {
                $errors[$f] = ucfirst($name) . ($type === 'int' ? " can have digits only." : " must be a number (e.g. 12.5).");
                continue;
            }
            if (is_array($size)) {
                [$prec, $scale] = $size;
                [$int, $dec] = array_pad(explode('.', $value), 2, '');
                $int = ltrim($int, '0');
                if ($prec > 0 && strlen($int) > $prec - $scale) {
                    $errors[$f] = ucfirst($name) . " is too large (at most " . ($prec - $scale) . " digits before the decimal point).";
                } elseif (strlen(rtrim($dec, '0')) > $scale) {
                    $errors[$f] = ucfirst($name) . ($scale ? " can have at most {$scale} decimals." : " can't have decimals.");
                }
            } elseif (is_int($size) && $size > 0 && mb_strlen($value) > $size) {
                $errors[$f] = ucfirst($name) . " can have at most {$size} digits.";
            }
            continue;
        }
        // key / text / group
        if (is_int($size) && $size > 0 && mb_strlen($value) > $size) {
            $errors[$f] = ucfirst($name) . " can be at most {$size} characters.";
        } elseif (($type === 'key' || $type === 'group') && !preg_match('/^[A-Z0-9][A-Z0-9 _.\/&-]*$/', $value)) {
            $errors[$f] = ucfirst($name) . " can have only letters, digits, spaces and - _ . / &";
        }
    }
    return [$v, $errors];
}

/** Stops with 400 and the field errors when there are any. */
function eppTaxFail(array $errors): void
{
    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }
}

/** Empty text -> null, for binding. */
function eppTaxBind($v)
{
    if (is_array($v)) {
        $v = implode(',', $v);
    }
    return $v === '' ? null : $v;
}

/** Status of a row of $table by its key column, or null when there is no row. */
function eppTaxStatusOf(string $table, string $keyCol, string $key): ?string
{
    $rows = multiRec("SELECT STATUS FROM {$table} WHERE {$keyCol} = :p_key", [':p_key' => $key]);
    return $rows ? trim((string)($rows[0]['STATUS'] ?? '')) : null;
}
