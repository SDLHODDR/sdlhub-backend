<?php
/*
 * EPP > Accounts > Op. Balance: opening balances for the EPP year and site chosen in the header.
 *   GL Balance      (old gl_balances.php)        BCS_ACCT_BALANCE    an account / cost centre's Dr / Cr
 *   Sundry Balance  (old sundry_opening_bal.php) BCS_SUNDRY_BALANCE  a party's Dr / Cr / advance by account
 *   Receivables     (old receivables.php)        BCS_RECEIVABLES     a customer's open bills (REF_TYPE 'OPN')
 *   Payables        (old paybles.php)            BCS_MISC_PAYABLES   a party's open bills (REF_TYPE 'OPN')
 *
 * The balances are the period '000000' rows; period 'zzzzzz' holds the year's total, which postings
 * keep up to date. A change here moves that total by the same amount (when there is no total yet,
 * it is made from the year's rows). IDs come from the tables' triggers; open bill numbers from
 * UTILITY_PROC.GET_TRANID (RR receivables, PP payables).
 *
 * Changes to the old pages:
 *   - the year is always the EPP year chosen (GL Balance let one pick another year, and the row
 *     then left the list);
 *   - an account / cost centre (or party, account and cost centre) that already has a balance
 *     can't be added again: change it in the list. Changing one to another that has a balance is
 *     refused as well (the old pages created a second row instead);
 *   - Sundry Balance now keeps the year total right (the old page never updated it after the
 *     first save), and keys it by sundry type too;
 *   - Receivables saves the Due Date (the old form sent it as the Tran Date);
 *   - Payables lists the party's bills of its sundry type only (codes can repeat across types);
 *   - employees are shown by name only.
 */

require_once __DIR__ . "/tranSetupCommon.php";

const EPP_OB_SCREENS = [
    'gl'     => ['proc' => 'gl_balances.php', 'name' => 'GL Balance'],
    'sundry' => ['proc' => 'sundry_opening_bal.php', 'name' => 'Sundry Balance'],
    'rcv'    => ['proc' => 'receivables.php', 'name' => 'Receivables'],
    'pay'    => ['proc' => 'paybles.php', 'name' => 'Payables'],
];
const EPP_OB_OPEN = '000000';
const EPP_OB_TOTAL = 'zzzzzz';

/*
 * The parties of each sundry type: table, code, name, the site link (null = every site) and the
 * party's own account / cost centre (the default on the form).
 */
const EPP_OB_PARTIES = [
    'B' => ['table' => 'BCS_BANK', 'code' => 'BANK_CODE', 'name' => 'BANK_NAME', 'acct' => 'ACCT_CODE_BAL', 'cctr' => 'CCTR_CODE_BAL'],
    'C' => ['table' => 'BCS_CUSTOMER', 'code' => 'CUST_CODE', 'name' => 'CUST_NAME', 'acct' => 'ACCT_CODE_AR', 'cctr' => 'CCTR_CODE_AR'],
    'E' => ['table' => 'BCS_EMPLOYEE', 'code' => 'EMP_CODE', 'name' => null, 'acct' => 'ACCT_CODE_SAL', 'cctr' => 'CCTR_CODE_SAL'],
    'L' => ['table' => 'BCS_BANK', 'code' => 'BANK_CODE', 'name' => 'BANK_NAME', 'acct' => 'ACCT_CODE_BAL', 'cctr' => 'CCTR_CODE_BAL'],
    'O' => null,
    'P' => ['table' => 'BCS_SALES_PERS', 'code' => 'SALES_PERS', 'name' => 'SP_NAME', 'acct' => null, 'cctr' => null],
    'S' => ['table' => 'BCS_SUPPLIER', 'code' => 'SUPP_CODE', 'name' => 'SUPP_NAME', 'acct' => 'ACCT_CODE_AP', 'cctr' => 'CCTR_CODE_AP'],
    'T' => ['table' => 'BCS_TRANSPORTER', 'code' => 'TRAN_CODE', 'name' => 'TRAN_NAME', 'acct' => 'ACCT_CODE_AP', 'cctr' => 'CCTR_CODE_AP'],
    'X' => ['table' => 'BCS_TAX_AUTHORITY', 'code' => 'TAUTH_CODE', 'name' => 'TAUTH_NAME', 'acct' => 'ACCT_CODE_AP', 'cctr' => 'CCTR_CODE_AP'],
];

/** Stops unless the employee has the screen. */
function eppObAccess(string $empCode, string $screen): void
{
    eppItemAccess($empCode, EPP_OB_SCREENS[$screen]['proc'], EPP_OB_SCREENS[$screen]['name'], null, true);
}

/**
 * The EPP year and site chosen, with the company: {year, site, fin, curr, rate, yearStart,
 * openDate (the day before the year starts: the default tran date)}.
 */
function eppObContext(): array
{
    [$site, $fin, $curr] = eppAcSite();
    $year = trim((string)($_SESSION['epp_context']['year'] ?? ''));
    $period = $year === '' ? null : (multiRec(
        "SELECT TO_CHAR(FR_DATE, 'YYYY-MM-DD') AS F, TO_CHAR(FR_DATE - 1, 'YYYY-MM-DD') AS O FROM BCS_ACCT_PERIOD WHERE CODE = :p_year",
        [':p_year' => $year]
    )[0] ?? null);
    if (!$period || $fin === '') {
        apiResponse(false, "Please choose your EPP year and site first.", null, 400);
    }
    $rate = $curr === '' ? '' : trim((string)(multiRec(
        "SELECT TO_CHAR(STD_EXCHRT, 'FM9999999990.999999', 'NLS_NUMERIC_CHARACTERS=''.,''') AS R FROM BCS_CURRENCY WHERE CURR_CODE = :p_curr",
        [':p_curr' => $curr]
    )[0]['R'] ?? ''));
    return [
        'year' => $year, 'site' => $site, 'fin' => $fin, 'curr' => $curr, 'rate' => rtrim($rate, '.') ?: '1',
        'yearStart' => $period['F'], 'openDate' => $period['O'],
    ];
}

/** What the page shows of the context. */
function eppObContextOut(array $ctx): array
{
    return ['year' => $ctx['year'], 'site' => $ctx['site'], 'yearStart' => $ctx['yearStart'], 'openDate' => $ctx['openDate']];
}

/** SQL that reads a bound amount ("1234.50") as a number whatever the session's decimal sign. */
function eppObN(string $bind): string
{
    return "TO_NUMBER({$bind}, '999999999999999999D999', 'NLS_NUMERIC_CHARACTERS=''.,''')";
}

/** SQL that writes an amount column as text with 2 decimals ("-364.00"). */
function eppObAmtSql(string $col): string
{
    return "TO_CHAR(NVL({$col}, 0), 'FM99999999999999999990.00', 'NLS_NUMERIC_CHARACTERS=''.,''')";
}

/**
 * A checked amount ("" counts as 0): "1234.50", at most 2 decimals and $digits digits before
 * the point; negative only when $negative.
 */
function eppObAmt(array &$errors, string $field, $value, string $label, int $digits, bool $negative = false): string
{
    $text = str_replace(',', '', trim((string)$value));
    if ($text === '') {
        $text = '0';
    }
    if (!preg_match('/^(-?)(\d*)(?:\.(\d*))?$/', $text, $m) || ($m[2] === '' && ($m[3] ?? '') === '')) {
        $errors[$field] = "Please enter the {$label} as a number.";
        return '0.00';
    }
    if ($m[1] === '-' && !$negative) {
        $errors[$field] = ucfirst($label) . " can't be negative.";
    } elseif (strlen($m[3] ?? '') > 2) {
        $errors[$field] = ucfirst($label) . " can have at most 2 decimals.";
    } elseif (strlen(ltrim($m[2], '0')) > $digits) {
        $errors[$field] = ucfirst($label) . " is too large.";
    }
    $whole = ltrim($m[2], '0') ?: '0';
    $out = $whole . '.' . str_pad(substr($m[3] ?? '', 0, 2), 2, '0');
    return ($m[1] === '-' && $out !== '0.00' ? '-' : '') . $out;
}

/** A required "YYYY-MM-DD" date (optional when !$required); '' when empty. */
function eppObDate(array &$errors, string $field, $value, string $label, bool $required = true): string
{
    $date = eppTsDate($value);
    if ($date === false) {
        $errors[$field] = "Please enter a valid {$label}.";
        return '';
    }
    if ($date === '' && $required) {
        $errors[$field] = "Please enter the {$label}.";
    }
    return $date;
}

/** Active sundry types [{value, label}], without those in $skip. */
function eppObSundryTypes(array $skip = []): array
{
    return array_values(array_filter(
        array_map(fn($r) => ['value' => $r['V'], 'label' => trim((string)$r['D'])],
            multiRec("SELECT TRIM(SUNDRY_TYPE) AS V, DESCR AS D FROM BCS_SUNDRY_TYPE WHERE STATUS = 'A' ORDER BY DESCR") ?: []),
        fn($o) => !in_array($o['value'], $skip, true) && ($o['value'] === 'O' || array_key_exists($o['value'], EPP_OB_PARTIES))
    ));
}

/** The type's parties at the site for a picker: [{value, label}] (employees by name only). */
function eppObParties(string $site, string $type): array
{
    $b = [':p_site' => $site];
    switch ($type) {
        case 'B':
            $sql = "SELECT DISTINCT TRIM(B.BANK_CODE) AS V, TRIM(B.BANK_NAME) AS N FROM BCS_BANK B
                      JOIN BCS_BANK_SITES S ON TRIM(S.BANK_CODE) = TRIM(B.BANK_CODE) WHERE S.SITE_CODE = :p_site";
            break;
        case 'C':
            $sql = "SELECT TRIM(C.CUST_CODE) AS V, TRIM(C.CUST_NAME) AS N FROM BCS_CUSTOMER C
                      JOIN BCS_SITE_CUSTOMER S ON S.CUST_CODE = C.CUST_CODE WHERE S.SITE_CODE = :p_site";
            break;
        case 'E':
            $rows = multiRec(
                "SELECT TRIM(EMP_CODE) AS V, TRIM(EMP_FNAME || ' ' || EMP_LNAME) AS N, STATUS FROM BCS_EMPLOYEE
                  WHERE PAY_SITE = :p_site OR WORK_SITE = :p_site ORDER BY 2, 1",
                $b
            ) ?: [];
            return array_map(fn($r) => [
                'value' => $r['V'],
                'label' => ($r['N'] ?: 'Employee') . (trim((string)$r['STATUS']) === 'A' ? '' : ' (Left)'),
            ], $rows);
        case 'L':
            $sql = "SELECT TRIM(BANK_CODE) AS V, TRIM(BANK_NAME) AS N FROM BCS_BANK WHERE STATUS = 'A' AND SITE_CODE = :p_site";
            break;
        case 'O':
            return [['value' => 'OTHER', 'label' => 'OTHER']];
        case 'P':
            $sql = "SELECT TRIM(P.SALES_PERS) AS V, TRIM(P.SP_NAME) AS N FROM BCS_SALES_PERS P
                      JOIN BCS_SITE_SALES_PERS S ON S.SALES_PERS = P.SALES_PERS WHERE S.SITE_CODE = :p_site AND P.ACTIVE = 'A'";
            break;
        case 'S':
            $sql = "SELECT TRIM(P.SUPP_CODE) AS V, TRIM(P.SUPP_NAME) AS N FROM BCS_SUPPLIER P
                      JOIN BCS_SITE_SUPPLIER S ON S.SUPP_CODE = P.SUPP_CODE WHERE S.SITE_CODE = :p_site AND NVL(P.BLACK_LIST, 'N') = 'N'";
            break;
        case 'T':
            $sql = "SELECT TRIM(TRAN_CODE) AS V, TRIM(TRAN_NAME) AS N FROM BCS_TRANSPORTER WHERE STATUS = 'A'";
            $b = [];
            break;
        case 'X':
            $sql = "SELECT TRIM(TAUTH_CODE) AS V, TRIM(TAUTH_NAME) AS N FROM BCS_TAX_AUTHORITY WHERE STATUS = 'A'";
            $b = [];
            break;
        default:
            return [];
    }
    return array_map(
        fn($r) => ['value' => $r['V'], 'label' => $r['V'] . ($r['N'] !== '' ? " - {$r['N']}" : '')],
        multiRec("{$sql} ORDER BY 2, 1", $b) ?: []
    );
}

/** The party's name as shown (employees by name only). */
function eppObPartyName(string $type, string $code): string
{
    foreach (eppObPartyLookup($type, $code) as $o) {
        return $o;
    }
    return $code;
}

/** [name] of the party, [] when it isn't one of the type. */
function eppObPartyLookup(string $type, string $code): array
{
    $p = EPP_OB_PARTIES[$type] ?? null;
    if ($type === 'O') {
        return $code === 'OTHER' ? ['OTHER'] : [];
    }
    if (!$p || $code === '') {
        return [];
    }
    $name = $p['name'] ?? "EMP_FNAME || ' ' || EMP_LNAME";
    $row = multiRec("SELECT TRIM({$name}) AS N FROM {$p['table']} WHERE TRIM({$p['code']}) = :p_c", [':p_c' => $code])[0] ?? null;
    if (!$row) {
        return [];
    }
    return [$type === 'E' ? ($row['N'] ?: 'Employee') : $code . ($row['N'] ? " - {$row['N']}" : '')];
}

/** The party's own account and cost centre: {acct, cctr} ('' when none). */
function eppObPartyDefaults(string $type, string $code): array
{
    $p = EPP_OB_PARTIES[$type] ?? null;
    if (!$p || !$p['acct'] || $code === '') {
        return ['acct' => '', 'cctr' => ''];
    }
    $row = multiRec(
        "SELECT TRIM({$p['acct']}) AS A, TRIM({$p['cctr']}) AS C FROM {$p['table']} WHERE TRIM({$p['code']}) = :p_c",
        [':p_c' => $code]
    )[0] ?? [];
    return ['acct' => (string)($row['A'] ?? ''), 'cctr' => (string)($row['C'] ?? '')];
}

/** The cost centres set up for an account (BCS_ACCT_CCTR), active, with $keep: [{value, label}]. */
function eppObAcctCctrs(string $acct, array $keep = []): array
{
    $keep = array_values(array_filter(array_map('trim', $keep), 'strlen'));
    $b = [':p_acct' => $acct];
    foreach ($keep as $i => $k) {
        $b[":p_k{$i}"] = $k;
    }
    $listed = "C.STATUS = 'A' AND EXISTS (SELECT 1 FROM BCS_ACCT_CCTR M WHERE TRIM(M.ACCT_CODE) = :p_acct AND TRIM(M.CCTR_CODE) = TRIM(C.CCTR_CODE))";
    $rows = multiRec(
        "SELECT TRIM(C.CCTR_CODE) AS V, C.DESCR AS D, C.STATUS, CASE WHEN {$listed} THEN 1 ELSE 0 END AS LISTED FROM BCS_COSTCTR C
          WHERE ({$listed})"
            . ($keep ? " OR TRIM(C.CCTR_CODE) IN (" . implode(', ', array_filter(array_keys($b), fn($k) => $k !== ':p_acct')) . ")" : '') . "
          ORDER BY 1",
        $b
    ) ?: [];
    return array_map(function ($r) {
        $active = trim((string)$r['STATUS']) === 'A';
        $d = trim((string)$r['D']);
        return ['value' => $r['V'], 'label' => $r['V'] . ($d !== '' ? " - {$d}" : '') . ($active ? '' : ' (Inactive)')]
            + ($active ? [] : ['inactive' => true]) + ((string)$r['LISTED'] === '0' ? ['kept' => true] : []); // kept: see eppTsPickable
    }, $rows);
}

/** Active transaction series [{value, label}], with $keep (marked when inactive). */
function eppObTranSers(array $keep = []): array
{
    return eppTsActiveOrKept("SELECT TRIM(TRAN_REF) AS V, NULL AS D, STATUS FROM BCS_TRAN_REF", "STATUS = 'A'", "TRIM(TRAN_REF)", $keep);
}

/**
 * Checks the account and cost centre picked: [acct, cctr]. $cctrs = 'mapped' (the account's own
 * cost centres) or 'all'. $kept = what the row has now (allowed even when inactive since).
 */
function eppObAcctCctr(array &$errors, array $in, string $cctrs, bool $cctrRequired, array $kept = ['', '']): array
{
    $acct = eppItemText($in['acct'] ?? '');
    $cctr = eppItemText($in['cctr'] ?? '');
    if ($acct === '') {
        $errors['acct'] = "Please select the account.";
    } elseif (!eppTsPickable($acct, eppTsAccounts([$acct]), [$kept[0]])) {
        $errors['acct'] = "Please select an active account.";
    }
    if ($cctr === '') {
        if ($cctrRequired) {
            $errors['cctr'] = "Please select the cost centre.";
        }
    } elseif (!isset($errors['acct'])) {
        $options = $cctrs === 'all' ? eppTsCctrs([$cctr]) : eppObAcctCctrs($acct, [$cctr]);
        $keep = $acct === $kept[0] ? [$kept[1]] : [];
        if (!eppTsPickable($cctr, $options, $keep)) {
            $errors['cctr'] = $cctrs === 'all' ? "Please select an active cost centre." : "Please select a cost centre of this account.";
        }
    }
    return [$acct, $cctr];
}

/**
 * Moves the year total ('zzzzzz') of a balance key by the change of its opening row. $table is
 * BCS_ACCT_BALANCE or BCS_SUNDRY_BALANCE; $key the key columns => values (without the period);
 * $delta {DR_AMT, CR_AMT[, ADV_AMT]} as "123.45". With no total row yet, one is made from the
 * key's rows of the year (after the change).
 */
function eppObMoveTotal(string $table, array $key, array $delta, array $ctx, string $by): void
{
    $where = [];
    $b = [':p_prd' => EPP_OB_TOTAL];
    foreach ($key as $col => $v) {
        $where[] = "{$col} = :k_" . strtolower($col);
        $b[':k_' . strtolower($col)] = $v;
    }
    $whereSql = implode(' AND ', $where);
    $set = [];
    $ub = $b + [':p_by' => $by];
    foreach ($delta as $col => $v) {
        $bind = ':d_' . strtolower($col);
        $ub[$bind] = $v;
        $set[] = "{$col} = NVL({$col}, 0) + " . eppObN($bind);
        if ($col !== 'ADV_AMT') {
            $set[] = "{$col}_BASE = NVL({$col}_BASE, 0) + " . eppObN($bind);
        }
    }
    $done = eppTaskExec(
        "UPDATE {$table} SET " . implode(', ', $set) . ", CHG_ON = SYSDATE, CHG_BY = :p_by WHERE PRD_CODE = :p_prd AND {$whereSql}",
        $ub
    );
    if ($done > 0) {
        return;
    }
    $cols = array_keys($key);
    $sums = ['CR_AMT', 'DR_AMT', 'CR_AMT_BASE', 'DR_AMT_BASE'];
    if (array_key_exists('ADV_AMT', $delta)) {
        $sums[] = 'ADV_AMT';
    }
    $ib = $b + [':p_by' => $by, ':p_curr' => $ctx['curr']];
    eppTaskExec(
        "INSERT INTO {$table} (PRD_CODE, " . implode(', ', $cols) . ", " . implode(', ', $sums) . ", CURR_CODE_AC, CHG_ON, CHG_BY)
         SELECT :p_prd, " . implode(', ', array_map(fn($c) => ':k_' . strtolower($c), $cols)) . ", "
            . implode(', ', array_map(fn($c) => "NVL(SUM({$c}), 0)", $sums)) . ", :p_curr, SYSDATE, :p_by
           FROM {$table} WHERE PRD_CODE <> :p_prd AND {$whereSql}",
        $ib
    );
}

/** GL Balance: { context, accounts, cctrs, rows } for the EPP year and site. */
function eppGlBalView(array $ctx): array
{
    $rows = multiRec(
        "SELECT TO_CHAR(B.ID) AS ID, TRIM(B.ACCT_CODE) AS ACCT, A.DESCR AS ACCT_NAME, TRIM(B.CCTR_CODE) AS CCTR, C.DESCR AS CCTR_NAME,
                " . eppObAmtSql('B.DR_AMT') . " AS DR, " . eppObAmtSql('B.CR_AMT') . " AS CR
           FROM BCS_ACCT_BALANCE B
           LEFT JOIN BCS_ACCOUNTS A ON TRIM(A.ACCT_CODE) = TRIM(B.ACCT_CODE)
           LEFT JOIN BCS_COSTCTR C ON TRIM(C.CCTR_CODE) = TRIM(B.CCTR_CODE)
          WHERE B.SITE_CODE = :p_site AND B.ACCT_PRD = :p_year AND B.PRD_CODE = :p_prd
          ORDER BY B.ID DESC",
        [':p_site' => $ctx['site'], ':p_year' => $ctx['year'], ':p_prd' => EPP_OB_OPEN]
    ) ?: [];
    return [
        'context'  => eppObContextOut($ctx),
        'accounts' => eppTsAccounts(array_column($rows, 'ACCT')),
        'cctrs'    => eppTsCctrs(array_column($rows, 'CCTR')),
        'rows'     => array_map(fn($r) => [
            'id' => $r['ID'], 'acct' => $r['ACCT'], 'acctName' => trim((string)$r['ACCT_NAME']),
            'cctr' => $r['CCTR'], 'cctrName' => trim((string)$r['CCTR_NAME']), 'dr' => $r['DR'], 'cr' => $r['CR'],
        ], $rows),
    ];
}

/** Sundry Balance: a party's opening rows for the EPP year at the site. */
function eppSundryBalRows(array $ctx, string $type, string $code): array
{
    return array_map(fn($r) => [
        'id' => $r['ID'], 'acct' => $r['ACCT'], 'acctName' => trim((string)$r['ACCT_NAME']),
        'cctr' => $r['CCTR'], 'cctrName' => trim((string)$r['CCTR_NAME']), 'dr' => $r['DR'], 'cr' => $r['CR'], 'adv' => $r['ADV'],
    ], multiRec(
        "SELECT TO_CHAR(B.ID) AS ID, TRIM(B.ACCT_CODE) AS ACCT, A.DESCR AS ACCT_NAME, TRIM(B.CCTR_CODE) AS CCTR, C.DESCR AS CCTR_NAME,
                " . eppObAmtSql('B.DR_AMT') . " AS DR, " . eppObAmtSql('B.CR_AMT') . " AS CR, " . eppObAmtSql('B.ADV_AMT') . " AS ADV
           FROM BCS_SUNDRY_BALANCE B
           LEFT JOIN BCS_ACCOUNTS A ON TRIM(A.ACCT_CODE) = TRIM(B.ACCT_CODE)
           LEFT JOIN BCS_COSTCTR C ON TRIM(C.CCTR_CODE) = TRIM(B.CCTR_CODE)
          WHERE B.SITE_CODE = :p_site AND B.ACCT_PRD = :p_year AND B.PRD_CODE = :p_prd
            AND B.SUNDRY_TYPE = :p_type AND B.SUNDRY_CODE = :p_code
          ORDER BY B.ID",
        [':p_site' => $ctx['site'], ':p_year' => $ctx['year'], ':p_prd' => EPP_OB_OPEN, ':p_type' => $type, ':p_code' => $code]
    ) ?: []);
}

/** A party picked on a form: [type, code], with field errors when it isn't one of the site's. */
function eppObParty(array &$errors, array $in, array $ctx, array $skip = []): array
{
    $type = strtoupper(trim((string)($in['type'] ?? '')));
    $code = trim((string)($in['code'] ?? ''));
    if (!eppTsIn($type, eppObSundryTypes($skip))) {
        $errors['type'] = "Please select the sundry type.";
    } elseif ($code === '') {
        $errors['code'] = "Please select the sundry name.";
    } elseif (!eppTsIn($code, eppObParties($ctx['site'], $type))) {
        $errors['code'] = "Please select a party of this sundry type at {$ctx['site']}.";
    }
    return [$type, $code];
}

/** $a - $b for amounts like "1234.50" (up to 3 decimals, as stored), exactly: "-12.300". */
function eppObSub($a, $b): string
{
    $milli = function ($v): int {
        $v = trim((string)$v);
        $neg = str_starts_with($v, '-');
        [$w, $f] = array_pad(explode('.', ltrim($v, '-'), 2), 2, '');
        $m = (int)($w ?: '0') * 1000 + (int)str_pad(substr($f, 0, 3), 3, '0');
        return $neg ? -$m : $m;
    };
    $d = $milli($a) - $milli($b);
    return ($d < 0 ? '-' : '') . intdiv(abs($d), 1000) . '.' . str_pad((string)(abs($d) % 1000), 3, '0', STR_PAD_LEFT);
}

/** SQL for a stored amount with all its decimals ("1234.505"), for exact differences. */
function eppObExactSql(string $col): string
{
    return "TO_CHAR(NVL({$col}, 0), 'FM99999999999999999990.000', 'NLS_NUMERIC_CHARACTERS=''.,''')";
}

/*
 * Receivables / Payables: the tables of the open bills. Receivables are customers' (REF_NO = the
 * bill no); payables any other sundry type's (REF_NO = the bill's own number, BILL_NO the
 * party's).
 */
const EPP_OB_BILLS = [
    'rcv' => ['table' => 'BCS_RECEIVABLES', 'party' => 'CUST_CODE', 'bill' => 'REF_NO', 'billDate' => 'REF_DATE', 'statDate' => 'STAT_DATE', 'idType' => 'RR'],
    'pay' => ['table' => 'BCS_MISC_PAYABLES', 'party' => 'SUNDRY_CODE', 'bill' => 'BILL_NO', 'billDate' => 'BILL_DATE', 'statDate' => 'STATUS_DATE', 'idType' => 'PP'],
];

/** A party's opening bills at the site (all years, as before), newest first. */
function eppObBillRows(string $kind, array $ctx, string $type, string $code): array
{
    $t = EPP_OB_BILLS[$kind];
    $b = [':p_site' => $ctx['site'], ':p_code' => $code];
    $typeSql = '';
    if ($kind === 'pay') {
        $typeSql = ' AND B.SUNDRY_TYPE = :p_type';
        $b[':p_type'] = $type;
    }
    return array_map(fn($r) => [
        'tranId' => $r['TRAN_ID'], 'tranDate' => $r['TD'], 'dueDate' => (string)$r['DD'], 'tranSer' => $r['SER'],
        'acct' => $r['ACCT'], 'acctName' => trim((string)$r['ACCT_NAME']), 'cctr' => (string)$r['CCTR'],
        'billNo' => (string)$r['BILL'], 'billDate' => (string)$r['BD'], 'tot' => $r['TOT'], 'adj' => $r['ADJ'],
    ], multiRec(
        "SELECT B.TRAN_ID, TO_CHAR(B.TRAN_DATE, 'YYYY-MM-DD') AS TD, TO_CHAR(B.DUE_DATE, 'YYYY-MM-DD') AS DD, TRIM(B.TRAN_SER) AS SER,
                TRIM(B.ACCT_CODE) AS ACCT, A.DESCR AS ACCT_NAME, TRIM(B.CCTR_CODE) AS CCTR, B.{$t['bill']} AS BILL,
                TO_CHAR(B.{$t['billDate']}, 'YYYY-MM-DD') AS BD, " . eppObAmtSql('B.TOT_AMT') . " AS TOT, " . eppObAmtSql('B.ADJ_AMT') . " AS ADJ
           FROM {$t['table']} B
           LEFT JOIN BCS_ACCOUNTS A ON TRIM(A.ACCT_CODE) = TRIM(B.ACCT_CODE)
          WHERE B.SITE_CODE = :p_site AND B.{$t['party']} = :p_code AND B.REF_TYPE = 'OPN'{$typeSql}
          ORDER BY B.ID DESC",
        $b
    ) ?: []);
}

/** The page's lists for a party: { defaults, rows, accounts, tranSers } (inactive ones the rows use are kept). */
function eppObBillView(string $kind, array $ctx, string $type, string $code): array
{
    $rows = eppObBillRows($kind, $ctx, $type, $code);
    return [
        'defaults' => eppObPartyDefaults($type, $code),
        'rows'     => $rows,
        'accounts' => eppTsAccounts(array_column($rows, 'acct')),
        'tranSers' => eppObTranSers(array_column($rows, 'tranSer')),
    ];
}

/**
 * Saves an opening bill (old receivables_sv.php / paybles_sv.php): { tranId ("" = new), type
 * (payables), code, tranDate, dueDate, tranSer, acct, cctr, tot, adj, billNo, billDate }.
 * Returns [tranId, changed?].
 */
function eppObSaveBill(string $kind, array $ctx, array $in): array
{
    $t = EPP_OB_BILLS[$kind];
    $errors = [];
    if ($kind === 'rcv') {
        $type = 'C';
        $code = trim((string)($in['code'] ?? ''));
        if ($code === '') {
            $errors['code'] = "Please select the customer.";
        } elseif (!eppTsIn($code, eppObParties($ctx['site'], 'C'))) {
            $errors['code'] = "Please select a customer of {$ctx['site']}.";
        }
    } else {
        [$type, $code] = eppObParty($errors, $in, $ctx, ['C']);
    }
    eppTsErrors($errors);

    $tranId = trim((string)($in['tranId'] ?? ''));
    $old = null;
    if ($tranId !== '') {
        $b = [':p_id' => $tranId, ':p_site' => $ctx['site'], ':p_code' => $code];
        $old = multiRec(
            "SELECT TRIM(ACCT_CODE) AS ACCT, TRIM(CCTR_CODE) AS CCTR, TRIM(TRAN_SER) AS SER FROM {$t['table']}
              WHERE TRAN_ID = :p_id AND SITE_CODE = :p_site AND {$t['party']} = :p_code AND REF_TYPE = 'OPN'"
                . ($kind === 'pay' ? " AND SUNDRY_TYPE = :p_type" : ''),
            $kind === 'pay' ? $b + [':p_type' => $type] : $b
        )[0] ?? null;
        if (!$old) {
            apiResponse(false, "This bill isn't there any more. Please reload the page.", null, 404);
        }
    }

    $tranDate = eppObDate($errors, 'tranDate', $in['tranDate'] ?? '', 'tran date');
    $dueDate = eppObDate($errors, 'dueDate', $in['dueDate'] ?? '', 'due date');
    $billDate = eppObDate($errors, 'billDate', $in['billDate'] ?? '', 'bill date', false);
    $ser = eppItemText($in['tranSer'] ?? '');
    if ($ser === '') {
        $errors['tranSer'] = "Please select the tran series.";
    } elseif (!eppTsPickable($ser, eppObTranSers([$ser]), [$old['SER'] ?? ''])) {
        $errors['tranSer'] = "Please select an active tran series.";
    }
    [$acct, $cctr] = eppObAcctCctr($errors, $in, 'mapped', $kind === 'rcv', $old ? [$old['ACCT'], $old['CCTR']] : ['', '']);
    $tot = eppObAmt($errors, 'tot', $in['tot'] ?? '', 'total amount', 11, true);
    $adj = eppObAmt($errors, 'adj', $in['adj'] ?? '', 'adjust amount', 11, true);
    $billNo = eppTsText($errors, 'billNo', $in['billNo'] ?? '', 'bill no', $kind === 'rcv' ? 15 : 30, $kind === 'rcv');
    eppTsErrors($errors);

    $n = fn($x) => eppObN($x);
    $d = fn($x) => "TO_DATE({$x}, 'YYYY-MM-DD')";
    $b = [
        ':p_ser' => $ser, ':p_td' => $tranDate, ':p_dd' => $dueDate, ':p_bill' => $billNo !== '' ? $billNo : null,
        ':p_bd' => $billDate !== '' ? $billDate : null, ':p_curr' => $ctx['curr'], ':p_rate' => $ctx['rate'], ':p_code' => $code,
        ':p_acct' => $acct, ':p_cctr' => $cctr !== '' ? $cctr : null, ':p_tot' => $tot, ':p_adj' => $adj,
    ];
    // Payables: the reference date is the bill date, or the tran date without one (as before).
    $refDate = $kind === 'pay' ? ", REF_DATE = NVL({$d(':p_bd')}, {$d(':p_td')})" : '';
    if ($old) {
        unset($b[':p_code']); // the bill is found by its number
        $b[':p_id'] = $tranId;
        eppTaskExec(
            "UPDATE {$t['table']} SET TRAN_SER = :p_ser, TRAN_DATE = {$d(':p_td')}, DUE_DATE = {$d(':p_dd')}, {$t['bill']} = :p_bill,
                    {$t['billDate']} = {$d(':p_bd')}{$refDate}, CURR_CODE = :p_curr, EXCH_RATE = {$n(':p_rate')},
                    ACCT_CODE = :p_acct, CCTR_CODE = :p_cctr, TOT_AMT = {$n(':p_tot')}, ADJ_AMT = {$n(':p_adj')}, CHG_ON = SYSDATE
              WHERE TRAN_ID = :p_id",
            $b
        );
        return [$tranId, true];
    }

    $tranId = trim((string)(multiRec(
        "SELECT UTILITY_PROC.GET_TRANID(:p_site, :p_year, :p_kind) AS TRAN_ID FROM DUAL",
        [':p_site' => $ctx['site'], ':p_year' => $ctx['year'], ':p_kind' => $t['idType']]
    )[0]['TRAN_ID'] ?? ''));
    if ($tranId === '') {
        throw new RuntimeException("eppObSaveBill: no {$t['idType']} number for {$ctx['site']} / {$ctx['year']}");
    }
    $b += [':p_id' => $tranId, ':p_fin' => $ctx['fin'], ':p_site' => $ctx['site']];
    if ($kind === 'rcv') {
        // As before: the credit term and item series of the invoice when the bill no is one.
        eppTaskExec(
            "INSERT INTO BCS_RECEIVABLES (TRAN_ID, TRAN_SER, TRAN_DATE, REF_NO, REF_DATE, CURR_CODE, EXCH_RATE, CUST_CODE, ACCT_CODE,
                                          CCTR_CODE, DUE_DATE, FIN_ENTITY, SITE_CODE, TOT_AMT, ADJ_AMT, STATUS, STAT_DATE, REF_TYPE,
                                          CR_TERM, ITEM_SER, CHG_ON)
             SELECT :p_id, :p_ser, {$d(':p_td')}, :p_bill, {$d(':p_bd')}, :p_curr, {$n(':p_rate')}, :p_code, :p_acct,
                    :p_cctr, {$d(':p_dd')}, :p_fin, :p_site, {$n(':p_tot')}, {$n(':p_adj')}, 'A', SYSDATE, 'OPN',
                    (SELECT MAX(I.CR_TERM) FROM BCS_SO_INVOICE I WHERE I.INVOICE_ID = :p_bill),
                    (SELECT MAX(I.ITEM_SER) FROM BCS_SO_INVOICE I WHERE I.INVOICE_ID = :p_bill), SYSDATE
               FROM DUAL",
            $b
        );
    } else {
        $b[':p_type'] = $type;
        eppTaskExec(
            "INSERT INTO BCS_MISC_PAYABLES (TRAN_ID, TRAN_SER, TRAN_DATE, REF_NO, REF_DATE, BILL_NO, BILL_DATE, CURR_CODE, EXCH_RATE,
                                            SUNDRY_CODE, ACCT_CODE, CCTR_CODE, DUE_DATE, SITE_CODE, FIN_ENTITY, TOT_AMT, ADJ_AMT,
                                            STATUS, STATUS_DATE, SUNDRY_TYPE, REF_TYPE, CHG_ON)
             VALUES (:p_id, :p_ser, {$d(':p_td')}, :p_id, NVL({$d(':p_bd')}, {$d(':p_td')}), :p_bill, {$d(':p_bd')}, :p_curr, {$n(':p_rate')},
                     :p_code, :p_acct, :p_cctr, {$d(':p_dd')}, :p_site, :p_fin, {$n(':p_tot')}, {$n(':p_adj')},
                     'A', SYSDATE, :p_type, 'OPN', SYSDATE)",
            $b
        );
    }
    return [$tranId, false];
}
