<?php
/*
 * EPP > System > Terms: one code table per page (old purchase_terms.php, ...), each a single
 * form with a code entered when adding. EPP_TERMS describes each page; the endpoints here
 * (getTermSetup / getTerm / saveTerm, ?kind=) serve them all.
 *
 *   table, key (code column), codeLabel, nameCol (shown with the code), proc (menu screen),
 *   task (task group raised on save, as the old page; '' = none), noun,
 *   fields: name => [label, type, required, options key]   (type text | textarea | select | number)
 *   insertExtra: columns set only when adding (fixed values; '@code' = the new code)
 *   cctr: account field => [cost centre field, record list key] (cost centres of the chosen account)
 *   autoKey: the key is the row's ID (not entered; the picker shows the name)
 *   loginSite: only the login site's rows (column SITE_CODE), as the old page
 * CHG_ON / CHG_BY are written only where the table has them.
 *   always: columns set on every save (fixed values, e.g. STATUS 'A' where the page has no status)
 *
 * Access: users with the page's screen; users holding its task may view (to authorize).
 */

require_once __DIR__ . "/../vendor/vendorCommon.php";

const EPP_TERM_YES_NO = ['Y' => 'YES', 'N' => 'NO'];
const EPP_TERM_STATUS = ['A' => 'ACTIVE', 'N' => 'IN-ACTIVE'];

const EPP_TERMS = [
    'purchase' => [
        'table' => 'BCS_PURCHASE_TERMS', 'key' => 'TERM_CODE', 'codeLabel' => 'Term Code', 'nameCol' => 'DESCR',
        'proc' => 'purchase_terms.php', 'task' => 'purc_terms', 'noun' => 'purchase terms',
        'fields' => [
            'TERM_TYPE' => ['Term Type', 'select', false, 'termTypes'],
            'DESCR'     => ['Description', 'textarea', true, null],
            'PRINT_YN'  => ['Print Default', 'select', true, 'yesNo'],
            'STATUS'    => ['Status', 'select', true, 'statuses'],
        ],
        'insertExtra' => [],
        'always' => [],
    ],
    'delivery' => [
        'table' => 'BCS_DELIVERY_TERMS', 'key' => 'DLV_TERM', 'codeLabel' => 'Delivery Term Code', 'nameCol' => 'DESCR',
        'proc' => 'delivery_terms.php', 'task' => '', 'noun' => 'delivery terms',
        'fields' => [
            'INSURED'  => ['Insured', 'select', true, 'yesNo'],
            'DESCR'    => ['Description', 'textarea', true, null],
            'INS_REQD' => ['Ins Required', 'select', true, 'yesNo'],
            'FRT_REQD' => ['FRT Required', 'select', true, 'yesNo'],
        ],
        'insertExtra' => [],
        'always' => ['STATUS' => 'A'],
    ],
    'credit' => [
        // CR_TYPE isn't on the form: kept as it is (the old save blanked it).
        'table' => 'BCS_CREDIT_TERMS', 'key' => 'CR_TERM', 'codeLabel' => 'Credit Term Code', 'nameCol' => 'DESCR',
        'proc' => 'credit_terms.php', 'task' => '', 'noun' => 'credit terms',
        'fields' => [
            'SH_DESCR' => ['Short Description', 'text', true, null],
            'DESCR'    => ['Description', 'textarea', true, null],
            'CR_DAYS'  => ['Credit Days', 'number', false, null],
        ],
        'insertExtra' => [],
        'always' => ['STATUS' => 'A'],
    ],
    'declaration' => [
        'table' => 'BCS_SITE_DECLARATION', 'key' => 'ID', 'codeLabel' => 'Declaration', 'nameCol' => 'DESCR',
        'proc' => 'site_declaration.php', 'task' => '', 'noun' => 'declarations',
        'fields' => [
            'TRAN_REF'      => ['Transaction Reference', 'select', true, 'tranRefs'],
            'SITE_CODE'     => ['Site Code', 'select', true, 'loginSite'],
            'DESCR'         => ['Description', 'textarea', true, null],
            'DEFAULT_PRINT' => ['Print Default', 'select', true, 'yesNo'],
        ],
        'insertExtra' => [],
        'always' => ['STATUS' => 'A'],
        'autoKey' => true,
        'loginSite' => true,
    ],
    'interest' => [
        // The old page picked rows by ID; the term (entered, unique) identifies them here.
        'table' => 'BCS_INTEREST_TERM', 'key' => 'INT_TERM', 'codeLabel' => 'Interest Term', 'nameCol' => 'DESCR',
        'proc' => 'interest_terms.php', 'task' => '', 'noun' => 'interest terms',
        'fields' => [
            'DESCR'         => ['Description', 'text', true, null],
            'CAL_BASE'      => ['Cal Base', 'select', true, 'calBases'],
            'CAL_PERIOD'    => ['Cal Period', 'select', true, 'calPeriods'],
            'ACCT_CODE_INT' => ['A/C Code Interest', 'select', false, 'accounts'],
            'CCTR_CODE_INT' => ['Cost Center Code Interest', 'select', false, 'cctrInt'],
            'INT_TYPE'      => ['Type', 'select', false, 'intTypes'],
            'INT_DAYS'      => ['Interest Days', 'number', false, null],
        ],
        'insertExtra' => ['SH_DESCR' => '@code'],
        'always' => ['STATUS' => 'A'],
        'cctr' => ['ACCT_CODE_INT' => ['CCTR_CODE_INT', 'cctrInt']],
    ],
];

/** The page's config; 400 for an unknown kind. */
function eppTermConfig(string $kind): array
{
    $cfg = EPP_TERMS[$kind] ?? null;
    if (!$cfg) {
        apiResponse(false, "Invalid request.", null, 400);
    }
    return $cfg;
}

/** 'edit' / 'view' for the page (403 otherwise). */
function eppTermAccess(array $cfg, string $empCode, bool $needEdit = false): string
{
    return eppVndAccess($empCode, $cfg['proc'], $cfg['task'] !== '' ? $cfg['task'] : $cfg['proc'], $cfg['noun'], $needEdit);
}

/** The select lists the page's fields use. */
function eppTermOptions(array $cfg): array
{
    $cctrKeys = array_column($cfg['cctr'] ?? [], 1);
    $keys = array_diff(array_filter(array_column($cfg['fields'], 3)), $cctrKeys);
    $out = [];
    foreach (array_unique($keys) as $key) {
        $out[$key] = match ($key) {
            'yesNo'     => eppVndFixed(EPP_TERM_YES_NO),
            'statuses'  => eppVndFixed(EPP_TERM_STATUS),
            'termTypes' => eppVndOpts(multiRec("SELECT DISTINCT TRAN_REF AS V, TRAN_DESC AS D FROM BCS_TRAN_SEQ ORDER BY TRAN_REF")),
            'accounts'  => eppVndOpts(multiRec("SELECT ACCT_CODE AS V, DESCR AS D FROM BCS_ACCOUNTS WHERE STATUS = 'A' ORDER BY ACCT_CODE")),
            'calBases'  => eppVndFixed(['R' => 'Reducing Balance', 'C' => 'Compound Interest', 'E' => 'EMI']),
            'calPeriods' => eppVndFixed(['D' => 'Daily', 'M' => 'Monthly', 'Q' => 'Quarterly', 'H' => 'Half Yearly', 'Y' => 'Yearly']),
            'intTypes'  => eppVndFixed(['S' => 'Simple Interest', 'C' => 'Compound Interest']),
            'tranRefs'  => eppVndOpts(multiRec("SELECT TRAN_REF AS V, DESCR AS D FROM BCS_TRAN_REF WHERE STATUS = 'A' ORDER BY TRAN_REF")),
            'loginSite' => eppVndOpts(multiRec(
                "SELECT TRIM(SITE_CODE) AS V, NVL(SH_DESCR, DESCR) AS D FROM BCS_SITE WHERE TRIM(SITE_CODE) = :p_site AND STATUS = 'A'",
                [':p_site' => trim(eppTaskSite())]
            )),
            default     => [],
        };
    }
    return $out;
}

/** Whether the table has the column. */
function eppTermHasCol(array $cfg, string $col): bool
{
    return isset(eppVndSizes([$cfg['table']])[$cfg['table']][$col]);
}

/** WHERE condition (and binds) limiting the page to its rows: the login site's, for loginSite pages. */
function eppTermScope(array $cfg, array &$binds): string
{
    if (empty($cfg['loginSite'])) {
        return '1 = 1';
    }
    // Trimmed: CHAR codes are blank-padded, and a bound value isn't (the old page compared literals).
    $binds[':p_scope_site'] = trim(eppTaskSite());
    return 'TRIM(SITE_CODE) = :p_scope_site';
}

/** Codes for the picker: [{code, label, status}]. */
function eppTermList(array $cfg): array
{
    ['table' => $t, 'key' => $k, 'nameCol' => $n] = $cfg;
    $auto = !empty($cfg['autoKey']);
    $binds = [];
    $where = eppTermScope($cfg, $binds);
    return array_map(function ($r) use ($auto) {
        $name = trim(preg_replace('/\s+/u', ' ', (string)$r['N']));
        if (mb_strlen($name) > 80) {
            $name = mb_substr($name, 0, 77) . '...';
        }
        $code = trim((string)$r['K']);
        return ['code' => $code, 'label' => $auto ? $name : "{$code} - {$name}", 'status' => trim((string)$r['S'])];
    }, multiRec("SELECT TO_CHAR({$k}) AS K, {$n} AS N, STATUS AS S FROM {$t} WHERE {$where} ORDER BY {$k}", $binds) ?: []);
}

/** One code; null when not found (or not the page's). basic: the form values (with the code). */
function eppTermGet(array $cfg, string $kind, string $code): ?array
{
    ['table' => $t, 'key' => $k] = $cfg;
    if (!empty($cfg['autoKey']) && !ctype_digit($code)) {
        return null;
    }
    $cols = array_unique(array_merge(array_keys($cfg['fields']), ['STATUS']));
    $audit = eppTermHasCol($cfg, 'CHG_ON') ? "TO_CHAR(CHG_ON, 'DD-Mon-YYYY') AS CHG_ON_TXT, CHG_BY, " : '';
    $binds = [':p_code' => $code];
    $where = eppTermScope($cfg, $binds);
    $row = multiRec(
        "SELECT TO_CHAR({$k}) AS CODE_, {$audit}" . implode(', ', $cols) . "
           FROM {$t} WHERE {$k} = :p_code AND {$where}",
        $binds
    )[0] ?? null;
    if (!$row) {
        return null;
    }
    $code = trim((string)$row['CODE_']);
    $basic = [$k => $code];
    foreach (array_keys($cfg['fields']) as $c) {
        $basic[$c] = trim((string)($row[$c] ?? ''));
    }
    $term = [
        'code'      => $code,
        'kind'      => $kind,
        'status'    => trim((string)$row['STATUS']),
        'changedOn' => (string)($row['CHG_ON_TXT'] ?? ''),
        'changedBy' => trim((string)($row['CHG_BY'] ?? '')),
        'openTask'  => $cfg['task'] !== '' ? eppVndOpenTask($cfg['task'], $code) : '',
        'basic'     => $basic,
    ];
    foreach ($cfg['cctr'] ?? [] as $acct => [, $listKey]) {
        $term[$listKey] = eppVndCctrs($basic[$acct] ?? '');
    }
    return $term;
}
