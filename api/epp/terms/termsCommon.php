<?php
/*
 * EPP single-form code tables: System > Terms (old purchase_terms.php, ...) and Admin > Masters
 * (old allow_dedctn.php, grade.php, leaves.php, loan_schemes.php). One code table per page, each a single
 * form with a code entered when adding. EPP_TERMS describes each page; the endpoints here
 * (getTermSetup / getTerm / saveTerm, ?kind=) serve them all.
 *
 *   table, key (code column), codeLabel, nameCol (shown with the code), proc (menu screen),
 *   task (task group raised on save, as the old page; '' = none), noun,
 *   fields: name => [label, type, required, options key]
 *           (type text | textarea | select | number | formula: saved as typed, not in capitals)
 *   requiredIf: field => [other field, value]: required when the other field has that value
 *   insertExtra: columns set only when adding (fixed values; '@code' = the new code)
 *   cctr: account field => [cost centre field, record list key] (cost centres of the chosen account)
 *   autoKey: the key is the row's ID (not entered; the picker shows the name)
 *   loginSite: only the login site's rows (column SITE_CODE), as the old page
 *   finEntity: only the login company's rows (column FIN_ENTITY; set on adding), as the old page
 *   codeList: options key the code is picked from when adding (instead of typed)
 *   nameSql: SQL for the picker's name, when it isn't a column of the table
 * CHG_ON / CHG_BY are written only where the table has them.
 *   always: columns set on every save (fixed values, e.g. STATUS 'A' where the page has no status)
 *
 * Access: users with the page's screen; users holding its task may view (to authorize).
 */

require_once __DIR__ . "/../vendor/vendorCommon.php";

const EPP_TERM_YES_NO = ['Y' => 'YES', 'N' => 'NO'];
const EPP_TERM_STATUS = ['A' => 'ACTIVE', 'N' => 'IN-ACTIVE'];

// Keys (the request's kind) must be lowercase: the endpoints lowercase the kind they get.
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
    'adcode' => [
        // Admin > Masters > AD Code. The payroll columns the old form didn't show (PROP_ON,
        // BASE_FORMULA, ...) are set only when adding, as the old insert; an update keeps them
        // (the old update blanked them).
        'table' => 'BCS_ALLW_DEDN', 'key' => 'AD_CODE', 'codeLabel' => 'Ad Code', 'nameCol' => 'DESCR',
        'proc' => 'allow_dedctn.php', 'task' => '', 'noun' => 'AD codes',
        'fields' => [
            'DESCR'         => ['Description', 'text', true, null],
            'SEQ_NO'        => ['Sequence No', 'number', false, null],
            'RND_OFF'       => ['Round Off', 'select', true, 'roundOffs'],
            'RND_TO'        => ['Round To', 'number', false, null],
            'AD_TYPE'       => ['Type', 'select', true, 'adTypes'],
            'PAYABLE'       => ['Calculation Type', 'select', true, 'payables'],
            'SLAB_OPTION'   => ['Slab', 'select', true, 'slabOptions'],
            'COST_COMPANY'  => ['Company Cost', 'select', true, 'yesNo'],
            'RES_FORMULA'   => ['Result Formula', 'formula', false, null],
            'POST_YN'       => ['Posting', 'select', true, 'yesNo'],
            'ACCT_CODE_SAL' => ['A/c', 'select', false, 'accounts'],
            'CCTR_CODE_SAL' => ['Cost Centers', 'select', false, 'cctrSal'],
        ],
        'requiredIf' => ['ACCT_CODE_SAL' => ['POST_YN', 'Y'], 'CCTR_CODE_SAL' => ['POST_YN', 'Y']],
        'insertExtra' => ['SH_DESCR' => '@code', 'PROP_YN' => 'N', 'BAL_OPT' => '0', 'IT_PROJ' => 'N', 'DROP_YN' => 'N', 'SPLIT_YN' => 'N'],
        'always' => ['STATUS' => 'A'],
        'cctr' => ['ACCT_CODE_SAL' => ['CCTR_CODE_SAL', 'cctrSal']],
    ],
    'grade' => [
        // Admin > Masters > Grade. ACCT_CODE_EXP / CCTR_CODE_EXP / FIN_ENTITY aren't on the form
        // and are kept (the old update blanked them).
        'table' => 'BCS_GRADE', 'key' => 'GRADE_CODE', 'codeLabel' => 'Grade Code', 'nameCol' => 'DESCR',
        'proc' => 'grade.php', 'task' => '', 'noun' => 'grades',
        'fields' => [
            'CADRE_CODE' => ['Cadre Code', 'select', true, 'cadres'],
            'DESCR'      => ['Description', 'text', true, null],
            'NOTICE_PRD' => ['Notice Period', 'number', false, null],
        ],
        'insertExtra' => ['SH_DESCR' => '@code'],
        'always' => ['STATUS' => 'A'],
    ],
    'leave' => [
        // Admin > Masters > Leave: a leave's rules for the login company. ABS_MTH isn't on the
        // form and is kept (the old update blanked it).
        'table' => 'BCS_FINENT_LEAVES', 'key' => 'LVE_CODE', 'codeLabel' => 'Leave Code', 'nameCol' => 'LVE_CODE',
        'nameSql' => "(SELECT MAX(L.LVE_DESC) FROM BCS_LEAVES L WHERE TRIM(L.LVE_CODE) = TRIM(BCS_FINENT_LEAVES.LVE_CODE))",
        'proc' => 'leaves.php', 'task' => '', 'noun' => 'leaves',
        'fields' => [
            'MAX_DAYS'          => ['Days', 'number', true, null],
            'PAYABLE'           => ['Payable', 'select', false, 'yesNo'],
            'EARN_NEW'          => ['New Year C/F', 'select', false, 'yesNo'],
            'BAL_OPT'           => ['Balance', 'select', false, 'yesNo'],
            'LVE_CODE_CONVERT'  => ['Convert To', 'select', false, 'leaves'],
            'ENCASHABLE'        => ['Encashable', 'select', false, 'yesNo'],
            'MIN_ENCHBAL'       => ['Minimum Encashable Balance', 'number', false, null],
            'AD_CODE_ENCH'      => ['A/c Encashable', 'select', false, 'adCodes'],
            'MIN_ALLOWED'       => ['Minimum Allow', 'number', false, null],
            'MAX_ALLOWED'       => ['Maximum Allow', 'number', false, null],
            'MAX_ALLOWED_DAYS'  => ['Maximum Time', 'number', false, null],
            'AVAIL'             => ['Available On', 'select', false, 'availOn'],
            'AVAIL_LT'          => ['Available After Months', 'number', false, null],
            'ACCUMULATE'        => ['Accumulate', 'select', false, 'yesNo'],
            'ACCUMULATE_MONTHS' => ['Accumulate Days', 'number', false, null],
        ],
        'insertExtra' => [],
        'always' => ['STATUS' => 'A'],
        'finEntity' => true,
        'codeList' => 'leaves',
    ],
    'loanscheme' => [
        // Admin > Masters > Loan Schemes. Kept Active on every save: the old update set STATUS 'T'
        // with its task commented out, which took the scheme off the Loans page for good.
        // SOURCE_CODE / ELIG_CHECK aren't on the form and are kept (the old update blanked them).
        'table' => 'BCS_LOAN_SCHEME', 'key' => 'SCHEME_NO', 'codeLabel' => 'Scheme No', 'nameCol' => 'DESCR',
        'proc' => 'loan_schemes.php', 'task' => '', 'noun' => 'loan schemes',
        'fields' => [
            'DESCR'           => ['Description', 'text', true, null],
            'SCHEME_TYPE'     => ['Type', 'text', true, null],
            'INTEREST'        => ['Interest(%)', 'number', true, null],
            'TERM'            => ['Loan Terms', 'number', false, null],
            'AD_CODE_DED'     => ['Ad Code Loan', 'select', true, 'adCodes'],
            'AD_CODE_INT'     => ['Ad Code Interest', 'select', false, 'adCodes'],
            'INT_TERM'        => ['Interest Terms', 'select', false, 'intTerms'],
            'ACCT_CODE_LOAN'  => ['Loan A/c', 'select', false, 'accounts'],
            'CCTR_CODE_LOAN'  => ['Loan Cost Center', 'select', false, 'cctrLoan'],
            'ACCT_CODE_PAY'   => ['Payable Account', 'select', false, 'accounts'],
            'CCTR_CODE_PAY'   => ['Payable Cost Center', 'select', false, 'cctrPay'],
            'ACCT_CODE_PCHGS' => ['Process Charges A/c', 'select', false, 'accounts'],
            'CCTR_CODE_PCHGS' => ['Process Charges Cost Center', 'select', false, 'cctrPchgs'],
            'ADJUSTABLE'      => ['Adjustable', 'select', false, 'yesNo'],
            'ADJ_PERC'        => ['Adjustable Percentage', 'number', false, null],
        ],
        'insertExtra' => ['MIN_AMT' => '0', 'MAX_AMT' => '0'],
        'always' => ['STATUS' => 'A'],
        'cctr' => [
            'ACCT_CODE_LOAN'  => ['CCTR_CODE_LOAN', 'cctrLoan'],
            'ACCT_CODE_PAY'   => ['CCTR_CODE_PAY', 'cctrPay'],
            'ACCT_CODE_PCHGS' => ['CCTR_CODE_PCHGS', 'cctrPchgs'],
        ],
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
    $keys = array_diff(array_filter(array_merge(array_column($cfg['fields'], 3), [$cfg['codeList'] ?? null])), $cctrKeys);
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
            'roundOffs' => eppVndFixed(['R' => 'ROUND', 'N' => 'NONE']),
            'adTypes'   => eppVndFixed(['S' => 'SYSTEM', 'C' => 'CALCULATED']),
            'payables'  => eppVndFixed(['A' => 'Allowance', 'D' => 'Deduction', 'N' => 'Non-Payable', 'P' => 'Perk']),
            'cadres'    => eppVndOpts(multiRec("SELECT TRIM(CADRE_CODE) AS V, DESCR AS D FROM BCS_CADRE WHERE STATUS = 'A' ORDER BY CADRE_CODE")),
            'leaves'    => eppVndOpts(multiRec("SELECT TRIM(LVE_CODE) AS V, LVE_DESC AS D FROM BCS_LEAVES ORDER BY LVE_CODE")),
            'adCodes'   => eppVndOpts(multiRec("SELECT TRIM(AD_CODE) AS V, UPPER(DESCR) AS D FROM BCS_ALLW_DEDN WHERE STATUS = 'A' ORDER BY AD_CODE")),
            'intTerms'  => eppVndOpts(multiRec("SELECT TRIM(INT_TERM) AS V, DESCR AS D FROM BCS_INTEREST_TERM ORDER BY INT_TERM")),
            'availOn'   => eppVndFixed(['J' => 'Joining', 'P' => 'Probation', 'C' => 'Confirmation']),
            'slabOptions' => eppVndFixed(['N' => 'Not Applicable', 'D' => 'Direct Slab', 'C' => 'Cumulative Slab']),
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

/** The login company (FIN_ENTITY of the login site); '' when no site is chosen. */
function eppTermCompany(): string
{
    $site = trim(eppTaskSite());
    $row = $site === '' ? [] : multiRec("SELECT FIN_ENTITY FROM BCS_SITE WHERE TRIM(SITE_CODE) = :p_site", [':p_site' => $site]);
    return trim((string)($row[0]['FIN_ENTITY'] ?? ''));
}

/** WHERE condition (and binds) limiting the page to its rows: the login site's / company's. */
function eppTermScope(array $cfg, array &$binds): string
{
    if (!empty($cfg['finEntity'])) {
        $company = eppTermCompany();
        if ($company === '') {
            apiResponse(false, "Please select the EPP site first.", null, 400);
        }
        $binds[':p_scope_fin'] = $company;
        return 'TRIM(FIN_ENTITY) = :p_scope_fin';
    }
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
    ['table' => $t, 'key' => $k] = $cfg;
    $n = $cfg['nameSql'] ?? $cfg['nameCol'];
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
           FROM {$t} WHERE TRIM({$k}) = :p_code AND {$where}",
        $binds
    )[0] ?? null;
    if (!$row) {
        return null;
    }
    $code = trim((string)$row['CODE_']);
    $basic = [$k => $code];
    foreach ($cfg['fields'] as $c => [, $type]) {
        $value = trim((string)($row[$c] ?? ''));
        // Oracle gives .5 for 0.5; a leading 0 so it saves back as a number.
        $basic[$c] = $type === 'number' && str_starts_with($value, '.') ? "0{$value}" : $value;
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

/**
 * Every row of the page for its table view, in picker order: [{code, status, changedOn, changedBy, values: {FIELD: value}}].
 * Values as the form shows them (numbers like .5 with a leading 0).
 */
function eppTermRows(array $cfg): array
{
    ['table' => $t, 'key' => $k] = $cfg;
    $cols = array_unique(array_merge(array_keys($cfg['fields']), ['STATUS']));
    $audit = eppTermHasCol($cfg, 'CHG_ON') ? "TO_CHAR(CHG_ON, 'DD-Mon-YYYY') AS CHG_ON_TXT, CHG_BY, " : '';
    $binds = [];
    $where = eppTermScope($cfg, $binds);
    $rows = multiRec(
        "SELECT TO_CHAR({$k}) AS CODE_, {$audit}" . implode(', ', $cols) . " FROM {$t} WHERE {$where} ORDER BY {$k}",
        $binds
    );
    return array_map(function ($r) use ($cfg) {
        $values = [];
        foreach ($cfg['fields'] as $c => [, $type]) {
            $value = trim((string)($r[$c] ?? ''));
            $values[$c] = $type === 'number' && str_starts_with($value, '.') ? "0{$value}" : $value;
        }
        return [
            'code'      => trim((string)$r['CODE_']),
            'status'    => trim((string)$r['STATUS']),
            'changedOn' => (string)($r['CHG_ON_TXT'] ?? ''),
            'changedBy' => trim((string)($r['CHG_BY'] ?? '')),
            'values'    => $values,
        ];
    }, $rows ?: []);
}
