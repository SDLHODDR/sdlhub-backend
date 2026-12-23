<?php
/*
 * EPP > Accounts > Budget > Budget Groups (old budget_groups.php + budget_sv.php; the summaries in reports/account.php
 * budget_summary / budget_summary_det; no task): a budget, its groups, the accounts budgeted in a group, month by month.
 *
 *   BCS_BUDGETS          BUDGET_ID (made by the database), DESCR, EFFEC_FROM, EFFEC_TO, SITE_CODE (sites, comma list),
 *                        FIN_ENTITY (the first site's), STATUS ('N'), COPY_FROM, CHG_ON, CHG_BY
 *   BCS_BUDGET_GROUPS    GRP_ID (made by the database), BUDGET_ID, BTYPE_ID (BCS_BUDGET_TYPE), DISP_SER (the "#"
 *                        shown), GRP_DECR, DISP_SEQ (the order; a Sum Formula refers to groups by it), PARENT_GRP,
 *                        SUM_FORMULA (e.g. "10+20-30": the groups of those Display Seqs), SITE_CODE, CHG_ON, CHG_BY
 *   BCS_BUDGET_ACCT_DET  one row per line (account + cost centre + analysis) and month (PRD_CODE YYYYMM, BCS_PERIOD):
 *                        BUDGET_ID, GRP_ID, ACCT_CODE, CCTR_CODE, ANAL_CODE, PRD_CODE, BUDGET_AMT, ALLOC_AMT, CONS_AMT
 *                        (the actual, filled by budget_rebuild), CHECK_TYPE (A alert and allow | N allow | R restrict),
 *                        REF_SER (transaction types, comma list), SITE_CODE, CHG_ON, CHG_BY
 *   BCS_BUDGET_ACCT      per group + account: BUDGET_AMT (the lines' total), CHECK_TYPE, CONS_AMT
 *   Database procedures, as the old page: budget_copy(from, to) (a new budget's structure from another),
 *   budget_date_rebuild(id) (dates changed), budget_rebuild(id) (the actuals; the Re-Process button).
 *
 * Not carried over (old bugs): saving the month amounts lost the line's Transaction Check and Reference Types and set
 * its actuals to 0; a line could be added twice; the parent group list offered every budget's groups; changing the
 * description and the dates together skipped the date rebuild; a Sum Formula was run as SQL text; Summary Details
 * ignored the months asked (always the current year). Added: a line's codes are unique in the budget (the actuals are
 * matched by them); a group with lines or sub-groups, and a budget with actuals, can't be deleted.
 */

require_once __DIR__ . "/opBalCommon.php"; // eppObAcctCctrs, eppTs* (accounts, cost centres), eppAcSizes, eppItemAccess
require_once __DIR__ . "/../voucher/voucherCommon.php"; // eppVchAnalyses (an account's analysis codes)

const EPP_BDG_PROC = 'budget_groups.php';
const EPP_BDG_SCREEN = 'Budget Groups';
const EPP_BDG_CHECKS = ['A' => 'Alert and Allow', 'N' => 'No alert and Allow', 'R' => 'Restrict'];

function eppBdgAccess(string $empCode, bool $needEdit = false): string
{
    return eppItemAccess($empCode, EPP_BDG_PROC, EPP_BDG_SCREEN, null, $needEdit);
}

function eppBdgT($v): string
{
    return trim((string)($v ?? ''));
}

/** [{value, label}] from a V / D query. */
function eppBdgOptions(string $sql, array $binds = []): array
{
    return array_map(fn($r) => ['value' => trim((string)$r['V']), 'label' => trim((string)$r['D'])], multiRec($sql, $binds) ?: []);
}

function eppBdgFail(array $e): void
{
    if ($e) {
        apiResponse(false, reset($e), null, 400, $e);
    }
}

/** Text sizes: {descr, grpDescr, dispSer, formula}. */
function eppBdgSizes(): array
{
    $s = eppAcSizes(['BCS_BUDGETS', 'BCS_BUDGET_GROUPS']);
    $n = fn($t, $c, $d) => is_int($s[$t][$c] ?? null) && $s[$t][$c] > 0 ? $s[$t][$c] : $d;
    $seq = $s['BCS_BUDGET_GROUPS']['DISP_SEQ'] ?? null;
    return [
        'descr' => $n('BCS_BUDGETS', 'DESCR', 400), 'grpDescr' => $n('BCS_BUDGET_GROUPS', 'GRP_DECR', 400),
        'dispSer' => $n('BCS_BUDGET_GROUPS', 'DISP_SER', 100), 'formula' => $n('BCS_BUDGET_GROUPS', 'SUM_FORMULA', 200),
        'dispSeq' => is_array($seq) && $seq[0] > 0 ? $seq[0] - $seq[1] : 6,
    ];
}

/** The user's active sites: [{value, label}]. */
function eppBdgSites(string $empCode, array $keep = []): array
{
    $rows = multiRec(
        "SELECT TRIM(S.SITE_CODE) AS V, TRIM(S.SITE_CODE) AS D FROM BCS_SITE S
          WHERE S.STATUS = 'A' AND EXISTS (SELECT 1 FROM BCS_USER_SITE U WHERE TRIM(U.USER_ID) = :p_emp
                                              AND U.SITE_CODE = S.SITE_CODE AND NVL(U.STATUS, 'A') = 'A')
          ORDER BY 1",
        [':p_emp' => $empCode]
    ) ?: [];
    $out = array_map(fn($r) => ['value' => $r['V'], 'label' => eppBdgT($r['D'])], $rows);
    foreach ($keep as $k) {
        if ($k !== '' && !in_array($k, array_column($out, 'value'), true)) {
            $out[] = ['value' => $k, 'label' => $k, 'kept' => true];
        }
    }
    return $out;
}

function eppBdgTypes(): array
{
    return eppBdgOptions("SELECT TO_CHAR(BTYPE_ID) AS V, BTYPE_DESC AS D FROM BCS_BUDGET_TYPE ORDER BY 2");
}

/** Every budget (picker, table view, "copy from"). */
function eppBdgList(): array
{
    return array_map(fn($r) => [
        'id'         => (string)$r['ID'],
        'descr'      => eppBdgT($r['DESCR']),
        'from'       => eppBdgT($r['F']),
        'to'         => eppBdgT($r['T']),
        'sites'      => eppBdgT($r['SITE_CODE']),
        'groups'     => (int)$r['GRPS'],
        'changedOn'  => eppBdgT($r['CHG_TXT']),
        'changedBy'  => eppBdgT($r['BY_NAME']),
        'changedKey' => eppBdgT($r['CHG_KEY']),
    ], multiRec(
        "SELECT TO_CHAR(B.BUDGET_ID) AS ID, B.DESCR, TO_CHAR(B.EFFEC_FROM, 'YYYY-MM-DD') AS F, TO_CHAR(B.EFFEC_TO, 'YYYY-MM-DD') AS T,
                B.SITE_CODE, (SELECT COUNT(1) FROM BCS_BUDGET_GROUPS G WHERE G.BUDGET_ID = B.BUDGET_ID) AS GRPS,
                TO_CHAR(B.CHG_ON, 'DD-Mon-YYYY HH:MI AM') AS CHG_TXT, TO_CHAR(B.CHG_ON, 'YYYYMMDDHH24MISS') AS CHG_KEY,
                NVL(GET_EMP_NAME(B.CHG_BY), B.CHG_BY) AS BY_NAME
           FROM BCS_BUDGETS B
          ORDER BY B.SITE_CODE, B.BUDGET_ID"
    ) ?: []);
}

function eppBdgRow(string $id): ?array
{
    if (!ctype_digit($id)) {
        return null;
    }
    foreach (eppBdgList() as $b) {
        if ($b['id'] === $id) {
            return $b;
        }
    }
    return null;
}

/** The budget's months: [{value: YYYYMM, label: Mon-YYYY}]. */
function eppBdgPeriods(array $b): array
{
    return eppBdgOptions(
        "SELECT CODE AS V, TO_CHAR(TO_DATE(CODE, 'YYYYMM'), 'Mon-YYYY') AS D FROM BCS_PERIOD
          WHERE TO_DATE(CODE, 'YYYYMM') BETWEEN TRUNC(TO_DATE(:p_from, 'YYYY-MM-DD'), 'MM') AND TO_DATE(:p_to, 'YYYY-MM-DD')
          ORDER BY CODE",
        [':p_from' => $b['from'], ':p_to' => $b['to']]
    );
}

/** The budget's groups, by Display Seq: [{id, type, typeText, ser, descr, seq, parent, parentText, formula, lines, children, top}]. */
function eppBdgGroups(string $id): array
{
    $rows = multiRec(
        "SELECT TO_CHAR(G.GRP_ID) AS ID, TO_CHAR(G.BTYPE_ID) AS BTYPE_ID, T.BTYPE_DESC, G.DISP_SER, G.GRP_DECR,
                TO_CHAR(G.DISP_SEQ) AS DISP_SEQ, TO_CHAR(G.PARENT_GRP) AS PARENT_GRP, G.SUM_FORMULA,
                (SELECT COUNT(DISTINCT D.ACCT_CODE || '|' || D.CCTR_CODE || '|' || D.ANAL_CODE) FROM BCS_BUDGET_ACCT_DET D
                  WHERE D.BUDGET_ID = G.BUDGET_ID AND D.GRP_ID = G.GRP_ID) AS LINES,
                (SELECT COUNT(1) FROM BCS_BUDGET_GROUPS C WHERE C.PARENT_GRP = G.GRP_ID) AS KIDS
           FROM BCS_BUDGET_GROUPS G LEFT JOIN BCS_BUDGET_TYPE T ON T.BTYPE_ID = G.BTYPE_ID
          WHERE G.BUDGET_ID = TO_NUMBER(:p_id)
          ORDER BY G.DISP_SEQ, G.GRP_ID",
        [':p_id' => $id]
    ) ?: [];
    $names = array_column(array_map(fn($r) => [(string)$r['ID'], eppBdgT($r['GRP_DECR'])], $rows), 1, 0);
    return array_map(fn($r) => [
        'id'         => (string)$r['ID'],
        'type'       => (string)$r['BTYPE_ID'],
        'typeText'   => eppBdgT($r['BTYPE_DESC']),
        'ser'        => eppBdgT($r['DISP_SER']),
        'descr'      => eppBdgT($r['GRP_DECR']),
        'seq'        => eppBdgT($r['DISP_SEQ']),
        'parent'     => (string)$r['PARENT_GRP'],
        'parentText' => $names[(string)$r['PARENT_GRP']] ?? '',
        'formula'    => eppBdgT($r['SUM_FORMULA']),
        'lines'      => (int)$r['LINES'],
        'children'   => (int)$r['KIDS'],
    ], $rows);
}

/** A group's lines: [{key, acct, acctText, cctr, cctrText, anal, analText, check, refSer[], amounts{prd}, actuals{prd}, total, actual}]. */
function eppBdgLines(string $id, string $gid): array
{
    $out = [];
    foreach (multiRec(
        "SELECT D.ACCT_CODE, A.DESCR AS ACCT_TXT, D.CCTR_CODE, C.DESCR AS CCTR_TXT, D.ANAL_CODE, N.DESCR AS ANAL_TXT, D.PRD_CODE,
                TO_CHAR(NVL(D.BUDGET_AMT, 0), 'FM9999999999990.00') AS AMT, TO_CHAR(NVL(D.CONS_AMT, 0), 'FM9999999999990.00') AS CONS,
                D.CHECK_TYPE, D.REF_SER
           FROM BCS_BUDGET_ACCT_DET D
           LEFT JOIN BCS_ACCOUNTS A ON TRIM(A.ACCT_CODE) = TRIM(D.ACCT_CODE)
           LEFT JOIN BCS_COSTCTR C ON TRIM(C.CCTR_CODE) = TRIM(D.CCTR_CODE)
           LEFT JOIN BCS_ANALYSIS N ON TRIM(N.ANAL_CODE) = TRIM(D.ANAL_CODE)
          WHERE D.BUDGET_ID = TO_NUMBER(:p_id) AND D.GRP_ID = TO_NUMBER(:p_gid)
          ORDER BY D.ACCT_CODE, D.CCTR_CODE, D.ANAL_CODE, D.PRD_CODE",
        [':p_id' => $id, ':p_gid' => $gid]
    ) ?: [] as $r) {
        [$a, $c, $n] = [eppBdgT($r['ACCT_CODE']), eppBdgT($r['CCTR_CODE']), eppBdgT($r['ANAL_CODE'])];
        $k = "{$a}|{$c}|{$n}";
        $out[$k] ??= [
            'key' => $k, 'acct' => $a, 'acctText' => eppBdgT($r['ACCT_TXT']), 'cctr' => $c, 'cctrText' => eppBdgT($r['CCTR_TXT']),
            'anal' => $n, 'analText' => eppBdgT($r['ANAL_TXT']), 'check' => eppBdgT($r['CHECK_TYPE']),
            'refSer' => array_values(array_filter(array_map('trim', explode(',', (string)$r['REF_SER'])), 'strlen')),
            'amounts' => [], 'actuals' => [], 'total' => 0.0, 'actual' => 0.0,
        ];
        $out[$k]['amounts'][eppBdgT($r['PRD_CODE'])] = $r['AMT'];
        $out[$k]['actuals'][eppBdgT($r['PRD_CODE'])] = $r['CONS'];
        $out[$k]['total'] += (float)$r['AMT'];
        $out[$k]['actual'] += (float)$r['CONS'];
    }
    return array_values(array_map(function ($l) {
        $l['total'] = number_format($l['total'], 2, '.', '');
        $l['actual'] = number_format($l['actual'], 2, '.', '');
        return $l;
    }, $out));
}

/** A line form's lists for an account: {cctrs, analyses}, with the line's own codes kept. */
function eppBdgAcctOptions(string $acct, string $cctr = '', string $anal = ''): array
{
    return $acct === '' ? ['cctrs' => [], 'analyses' => []]
        : ['cctrs' => eppObAcctCctrs($acct, [$cctr]), 'analyses' => eppVchAnalyses($acct, [$anal])];
}

/** The page: {canEdit, list, sites, types, checks, sizes[, budget, groups, periods[, group, lines, accounts, refs]]}. */
function eppBdgLoad(string $empCode, bool $canEdit, string $id = '', string $gid = ''): array
{
    $out = [
        'canEdit' => $canEdit, 'list' => eppBdgList(), 'types' => eppBdgTypes(), 'sizes' => eppBdgSizes(),
        'checks' => array_map(fn($k, $v) => ['value' => $k, 'label' => $v], array_keys(EPP_BDG_CHECKS), EPP_BDG_CHECKS),
    ];
    $b = null;
    if ($id !== '') {
        foreach ($out['list'] as $r) {
            if ($r['id'] === $id) {
                $b = $r;
            }
        }
        if (!$b) {
            apiResponse(false, "This budget wasn't found.", null, 404);
        }
    }
    $mine = $b ? array_filter(array_map('trim', explode(',', $b['sites'])), 'strlen') : [];
    $out['sites'] = eppBdgSites($empCode, $mine);
    if (!$b) {
        return $out;
    }
    $out['budget'] = $b + ['siteList' => array_values($mine)];
    $out['groups'] = eppBdgGroups($id);
    $out['periods'] = eppBdgPeriods($b);
    if ($gid !== '') {
        $g = null;
        foreach ($out['groups'] as $r) {
            if ($r['id'] === $gid) {
                $g = $r;
            }
        }
        if (!$g) {
            apiResponse(false, "This group isn't in the budget.", null, 404);
        }
        $out['group'] = $g;
        $out['lines'] = eppBdgLines($id, $gid);
        $out['accounts'] = eppTsAccounts(array_column($out['lines'], 'acct'));
        $out['refs'] = eppBdgOptions("SELECT TRIM(TRAN_REF) AS V, TRIM(TRAN_REF) || ' - ' || DESCR AS D FROM BCS_TRAN_REF WHERE STATUS = 'A' ORDER BY 1");
    }
    return $out;
}

function eppBdgBy(string $empCode): string
{
    return eppAcBy($empCode);
}

function eppBdgProc(string $name, string $id, ?string $id2 = null): void
{
    $b = [':p_a' => $id];
    if ($id2 !== null) {
        $b[':p_b'] = $id2;
    }
    eppTaskExec("BEGIN {$name}(:p_a" . ($id2 !== null ? ', :p_b' : '') . "); END;", $b);
}

/** Saves a budget (new when $id is ''); returns its id. */
function eppBdgSave(string $id, array $in, string $empCode): string
{
    $old = $id !== '' ? eppBdgRow($id) : null;
    if ($id !== '' && !$old) {
        apiResponse(false, "This budget wasn't found.", null, 404);
    }
    $e = [];
    $sizes = eppBdgSizes();
    $descr = eppTsText($e, 'descr', $in['descr'] ?? '', 'description', $sizes['descr'], true, false);
    $from = eppTsDate($in['from'] ?? '');
    $to = eppTsDate($in['to'] ?? '');
    if (!$from) {
        $e['from'] = "Please enter the date from.";
    }
    if (!$to) {
        $e['to'] = "Please enter the date to.";
    } elseif ($from && $to < $from) {
        $e['to'] = "The date to can't be before the date from.";
    }
    $sites = array_values(array_unique(array_filter(array_map('eppBdgT', (array)($in['sites'] ?? [])), 'strlen')));
    $mine = $old ? array_filter(array_map('trim', explode(',', $old['sites'])), 'strlen') : [];
    $allowed = array_column(array_filter(eppBdgSites($empCode, $mine), fn($o) => empty($o['kept']) || in_array($o['value'], $mine, true)), 'value');
    if (!$sites) {
        $e['sites'] = "Please select the site(s).";
    } elseif ($bad = array_diff($sites, $allowed)) {
        $e['sites'] = "Not one of your sites: " . implode(', ', $bad) . ".";
    }
    $copy = eppBdgT($in['copyFrom'] ?? '');
    if (!$old && $copy !== '' && !eppBdgRow($copy)) {
        $e['copyFrom'] = "This budget to copy wasn't found.";
    }
    eppBdgFail($e);
    $fin = eppBdgT(multiRec("SELECT TRIM(FIN_ENTITY) AS F FROM BCS_SITE WHERE SITE_CODE = :p_s", [':p_s' => $sites[0]])[0]['F'] ?? '');
    $by = eppBdgBy($empCode);
    $b = [':p_descr' => $descr, ':p_from' => $from, ':p_to' => $to, ':p_fin' => $fin, ':p_sites' => implode(',', $sites), ':p_by' => $by];
    if ($old) {
        $b[':p_id'] = $id;
        eppTaskExec(
            "UPDATE BCS_BUDGETS SET DESCR = :p_descr, EFFEC_FROM = TO_DATE(:p_from, 'YYYY-MM-DD'), EFFEC_TO = TO_DATE(:p_to, 'YYYY-MM-DD'),
                    FIN_ENTITY = :p_fin, SITE_CODE = :p_sites, CHG_ON = SYSDATE, CHG_BY = :p_by
              WHERE BUDGET_ID = TO_NUMBER(:p_id)",
            $b
        );
        if ($old['sites'] !== implode(',', $sites)) {
            $s = [':p_sites' => implode(',', $sites), ':p_id' => $id];
            eppTaskExec("UPDATE BCS_BUDGET_GROUPS SET SITE_CODE = :p_sites WHERE BUDGET_ID = TO_NUMBER(:p_id)", $s);
            $s = [':p_sites' => implode(',', $sites), ':p_id' => $id];
            eppTaskExec("UPDATE BCS_BUDGET_ACCT_DET SET SITE_CODE = :p_sites WHERE BUDGET_ID = TO_NUMBER(:p_id)", $s);
        }
        if ($old['from'] !== $from || $old['to'] !== $to) {
            eppBdgProc('budget_date_rebuild', $id);
        }
        return $id;
    }
    $b += [':p_copy' => $copy === '' ? null : $copy, ':p_new' => ''];
    eppTaskExec(
        "INSERT INTO BCS_BUDGETS (DESCR, EFFEC_FROM, EFFEC_TO, FIN_ENTITY, SITE_CODE, STATUS, COPY_FROM, CHG_ON, CHG_BY)
         VALUES (:p_descr, TO_DATE(:p_from, 'YYYY-MM-DD'), TO_DATE(:p_to, 'YYYY-MM-DD'), :p_fin, :p_sites, 'N', TO_NUMBER(:p_copy), SYSDATE, :p_by)
         RETURNING TO_CHAR(BUDGET_ID) INTO :p_new",
        $b,
        [':p_new']
    );
    $new = (string)$b[':p_new'];
    if ($copy !== '') {
        eppBdgProc('budget_copy', $copy, $new);
    }
    return $new;
}

/** Deletes a budget with its groups and lines; refused once it has actuals. */
function eppBdgDelete(string $id): void
{
    if (!eppBdgRow($id)) {
        apiResponse(false, "This budget wasn't found.", null, 404);
    }
    $cons = multiRec("SELECT COUNT(1) AS N FROM BCS_BUDGET_ACCT_DET WHERE BUDGET_ID = TO_NUMBER(:p_id) AND NVL(CONS_AMT, 0) <> 0", [':p_id' => $id]);
    if ((int)($cons[0]['N'] ?? 0) > 0) {
        apiResponse(false, "This budget has actuals booked against it, so it can't be deleted.", null, 400);
    }
    foreach (['BCS_BUDGET_ACCT_DET', 'BCS_BUDGET_ACCT', 'BCS_BUDGET_GROUPS', 'BCS_BUDGETS'] as $t) {
        $b = [':p_id' => $id];
        eppTaskExec("DELETE FROM {$t} WHERE BUDGET_ID = TO_NUMBER(:p_id)", $b);
    }
}

/** A Sum Formula's tokens: numbers (Display Seqs), + - * / ( ); null when it isn't one. */
function eppBdgTokens(string $f): ?array
{
    $f = preg_replace('/\s+/', '', $f);
    if ($f === '' || !preg_match('/^[0-9+\-*\/().]+$/', $f)) {
        return null;
    }
    preg_match_all('/\d+(?:\.\d+)?|[+\-*\/()]/', $f, $m);
    return implode('', $m[0]) === $f ? $m[0] : null;
}

/**
 * Evaluates the tokens, each number replaced by $value(number); null when malformed. Division by zero gives 0.
 * (Shunting-yard: + - * / and brackets; a leading - or + is a sign.)
 */
function eppBdgEval(array $tokens, callable $value): ?float
{
    $out = [];
    $ops = [];
    $prec = ['+' => 1, '-' => 1, '*' => 2, '/' => 2, 'u-' => 3, 'u+' => 3];
    $apply = function () use (&$out, &$ops): bool {
        $op = array_pop($ops);
        if ($op === 'u-' || $op === 'u+') {
            if (!$out) {
                return false;
            }
            $out[] = $op === 'u-' ? -array_pop($out) : array_pop($out);
            return true;
        }
        if (count($out) < 2) {
            return false;
        }
        $b = array_pop($out);
        $a = array_pop($out);
        $out[] = match ($op) { '+' => $a + $b, '-' => $a - $b, '*' => $a * $b, '/' => $b == 0 ? 0.0 : $a / $b };
        return true;
    };
    $prev = null;
    foreach ($tokens as $t) {
        if (is_numeric($t)) {
            $out[] = (float)$value($t);
        } elseif ($t === '(') {
            $ops[] = '(';
        } elseif ($t === ')') {
            while ($ops && end($ops) !== '(') {
                if (!$apply()) {
                    return null;
                }
            }
            if (!$ops) {
                return null;
            }
            array_pop($ops);
        } else {
            $op = ($prev === null || ($prev !== ')' && !is_numeric($prev))) && ($t === '-' || $t === '+') ? "u{$t}" : $t;
            while ($ops && end($ops) !== '(' && $prec[end($ops)] >= $prec[$op] && !str_starts_with($op, 'u')) {
                if (!$apply()) {
                    return null;
                }
            }
            $ops[] = $op;
        }
        $prev = $t;
    }
    while ($ops) {
        if (end($ops) === '(' || !$apply()) {
            return null;
        }
    }
    return count($out) === 1 ? (float)$out[0] : null;
}

/** Saves a group (new when $in['id'] is ''); returns its id. */
function eppBdgSaveGroup(array $bud, array $in, string $empCode): string
{
    $groups = eppBdgGroups($bud['id']);
    $gid = eppBdgT($in['id'] ?? '');
    $old = null;
    foreach ($groups as $g) {
        if ($g['id'] === $gid) {
            $old = $g;
        }
    }
    if ($gid !== '' && !$old) {
        apiResponse(false, "This group isn't in the budget. Please reload.", null, 404);
    }
    $e = [];
    $sizes = eppBdgSizes();
    $type = eppBdgT($in['type'] ?? '');
    if ($type === '' || !in_array($type, array_column(eppBdgTypes(), 'value'), true)) {
        $e['type'] = "Please select the type.";
    }
    $ser = eppTsText($e, 'ser', $in['ser'] ?? '', 'seq', $sizes['dispSer'], false, false);
    $descr = eppTsText($e, 'descr', $in['descr'] ?? '', 'description', $sizes['grpDescr'], true, false);
    $seq = eppBdgT($in['seq'] ?? '');
    $others = array_filter($groups, fn($g) => $g['id'] !== $gid);
    if ($seq === '') {
        $e['seq'] = "Please enter the display seq.";
    } elseif (!ctype_digit($seq) || strlen($seq) > $sizes['dispSeq']) {
        $e['seq'] = "The display seq must be a whole number of at most {$sizes['dispSeq']} digits.";
    } elseif (in_array((string)(int)$seq, array_map(fn($g) => (string)(int)$g['seq'], $others), true)) {
        $e['seq'] = "Display seq {$seq} is already used in this budget (a Sum Formula refers to groups by it).";
    }
    $parent = eppBdgT($in['parent'] ?? '');
    if ($parent !== '') {
        // Not itself or one of its own sub-groups.
        $below = $gid === '' ? [] : [$gid];
        for ($grew = true; $grew;) {
            $grew = false;
            foreach ($groups as $g) {
                if (in_array($g['parent'], $below, true) && !in_array($g['id'], $below, true)) {
                    $below[] = $g['id'];
                    $grew = true;
                }
            }
        }
        if (!in_array($parent, array_column($groups, 'id'), true) || in_array($parent, $below, true)) {
            $e['parent'] = "Please select another group of this budget (not this one or its sub-groups).";
        }
    }
    $formula = preg_replace('/\s+/', '', (string)($in['formula'] ?? ''));
    if ($formula !== '') {
        $tokens = eppBdgTokens($formula);
        $seqs = array_map(fn($g) => (string)(int)$g['seq'], $others);
        $missing = $tokens === null ? [] : array_diff(array_filter($tokens, 'is_numeric'), $seqs);
        if (mb_strlen($formula) > $sizes['formula']) {
            $e['formula'] = "The sum formula can be at most {$sizes['formula']} characters.";
        } elseif ($tokens === null || eppBdgEval($tokens, fn() => 1.0) === null) {
            $e['formula'] = "The sum formula can only have display seqs, + - * / and brackets, e.g. 10+20-30.";
        } elseif ($missing) {
            $e['formula'] = "No other group has display seq " . implode(', ', array_unique($missing)) . ".";
        } elseif ($old && $old['lines'] > 0) {
            $e['formula'] = "This group has accounts, so it can't be a sum formula group.";
        } elseif (eppBdgCycle($groups, (string)(int)$seq, $formula)) {
            $e['formula'] = "The sum formula refers back to this group.";
        }
    }
    eppBdgFail($e);
    $b = [':p_type' => $type, ':p_ser' => $ser === '' ? null : $ser, ':p_descr' => $descr, ':p_seq' => $seq,
          ':p_parent' => $parent === '' ? null : $parent, ':p_formula' => $formula === '' ? null : $formula,
          ':p_sites' => $bud['sites'], ':p_by' => eppBdgBy($empCode)];
    if ($old) {
        $b[':p_gid'] = $gid;
        eppTaskExec(
            "UPDATE BCS_BUDGET_GROUPS SET BTYPE_ID = TO_NUMBER(:p_type), DISP_SER = :p_ser, GRP_DECR = :p_descr, DISP_SEQ = TO_NUMBER(:p_seq),
                    PARENT_GRP = TO_NUMBER(:p_parent), SUM_FORMULA = :p_formula, SITE_CODE = :p_sites, CHG_ON = SYSDATE, CHG_BY = :p_by
              WHERE GRP_ID = TO_NUMBER(:p_gid)",
            $b
        );
        return $gid;
    }
    $b += [':p_id' => $bud['id'], ':p_new' => ''];
    eppTaskExec(
        "INSERT INTO BCS_BUDGET_GROUPS (BUDGET_ID, BTYPE_ID, DISP_SER, GRP_DECR, DISP_SEQ, PARENT_GRP, SUM_FORMULA, SITE_CODE, CHG_ON, CHG_BY)
         VALUES (TO_NUMBER(:p_id), TO_NUMBER(:p_type), :p_ser, :p_descr, TO_NUMBER(:p_seq), TO_NUMBER(:p_parent), :p_formula, :p_sites,
                 SYSDATE, :p_by)
         RETURNING TO_CHAR(GRP_ID) INTO :p_new",
        $b,
        [':p_new']
    );
    return (string)$b[':p_new'];
}

/** True when the group of Display Seq $seq, with $formula, would refer back to itself through the formulas. */
function eppBdgCycle(array $groups, string $seq, string $formula): bool
{
    $bySeq = [];
    foreach ($groups as $g) {
        $bySeq[(string)(int)$g['seq']] = $g['formula'];
    }
    $bySeq[$seq] = $formula;
    // Depth-first: a seq met again while still on the path is a loop; one fully walked ($done) isn't walked again.
    $onPath = [];
    $done = [];
    $walk = function (string $s) use (&$walk, &$onPath, &$done, $bySeq): bool {
        if (isset($onPath[$s])) {
            return true;
        }
        if (isset($done[$s])) {
            return false;
        }
        $onPath[$s] = true;
        foreach (array_filter(eppBdgTokens($bySeq[$s] ?? '') ?? [], 'is_numeric') as $n) {
            if ($walk((string)(int)$n)) {
                return true;
            }
        }
        unset($onPath[$s]);
        $done[$s] = true;
        return false;
    };
    return $walk($seq);
}

function eppBdgDeleteGroup(array $bud, string $gid): void
{
    foreach (eppBdgGroups($bud['id']) as $g) {
        if ($g['id'] !== $gid) {
            continue;
        }
        if ($g['lines'] > 0 || $g['children'] > 0) {
            apiResponse(false, "This group has " . ($g['lines'] > 0 ? 'accounts' : 'sub-groups') . ", so it can't be deleted.", null, 400);
        }
        $used = array_filter(eppBdgGroups($bud['id']), fn($o) => in_array((string)(int)$g['seq'], array_map(fn($n) => (string)(int)$n, array_filter(eppBdgTokens($o['formula']) ?? [], 'is_numeric')), true));
        if ($used) {
            apiResponse(false, "The sum formula of " . reset($used)['descr'] . " uses this group, so it can't be deleted.", null, 400);
        }
        $b = [':p_gid' => $gid];
        eppTaskExec("DELETE FROM BCS_BUDGET_GROUPS WHERE GRP_ID = TO_NUMBER(:p_gid)", $b);
        return;
    }
    apiResponse(false, "This group isn't in the budget. Please reload.", null, 404);
}

/** Sets the group + account total (BCS_BUDGET_ACCT) from its lines; removes it when the account has none left. */
function eppBdgSyncAcct(string $id, string $gid, string $acct, string $check, string $by): void
{
    $sum = multiRec(
        "SELECT COUNT(1) AS N, TO_CHAR(NVL(SUM(BUDGET_AMT), 0), 'FM9999999999990.00') AS AMT FROM BCS_BUDGET_ACCT_DET
          WHERE BUDGET_ID = TO_NUMBER(:p_id) AND GRP_ID = TO_NUMBER(:p_gid) AND ACCT_CODE = :p_acct",
        [':p_id' => $id, ':p_gid' => $gid, ':p_acct' => $acct]
    )[0] ?? ['N' => 0, 'AMT' => '0'];
    $k = [':p_id' => $id, ':p_gid' => $gid, ':p_acct' => $acct];
    if ((int)$sum['N'] === 0) {
        eppTaskExec("DELETE FROM BCS_BUDGET_ACCT WHERE BUDGET_ID = TO_NUMBER(:p_id) AND GRP_ID = TO_NUMBER(:p_gid) AND ACCT_CODE = :p_acct", $k);
        return;
    }
    $b = $k + [':p_amt' => $sum['AMT'], ':p_by' => $by];
    $n = eppTaskExec(
        "UPDATE BCS_BUDGET_ACCT SET BUDGET_AMT = TO_NUMBER(:p_amt), CHG_ON = SYSDATE, CHG_BY = :p_by
          WHERE BUDGET_ID = TO_NUMBER(:p_id) AND GRP_ID = TO_NUMBER(:p_gid) AND ACCT_CODE = :p_acct",
        $b
    );
    if ($n === 0) {
        $b = $k + [':p_amt' => $sum['AMT'], ':p_check' => $check, ':p_by' => $by];
        eppTaskExec(
            "INSERT INTO BCS_BUDGET_ACCT (BUDGET_ID, GRP_ID, ACCT_CODE, CHECK_TYPE, BUDGET_AMT, CONS_AMT, CHG_ON, CHG_BY)
             VALUES (TO_NUMBER(:p_id), TO_NUMBER(:p_gid), :p_acct, :p_check, TO_NUMBER(:p_amt), 0, SYSDATE, :p_by)",
            $b
        );
    }
}

/**
 * Saves a line of the group (new when $in['key'] is ''): its codes, Transaction Check, Reference Types and month amounts.
 * $in: key (acct|cctr|anal as saved), acct, cctr, anal, check, refSer[], amounts {YYYYMM: amount}.
 */
function eppBdgSaveLine(array $bud, array $grp, array $in, string $empCode): void
{
    if ($grp['formula'] !== '') {
        apiResponse(false, "This group is a sum formula group, so it has no accounts.", null, 400);
    }
    $lines = eppBdgLines($bud['id'], $grp['id']);
    $key = eppBdgT($in['key'] ?? '');
    $old = null;
    foreach ($lines as $l) {
        if ($l['key'] === $key) {
            $old = $l;
        }
    }
    if ($key !== '' && !$old) {
        apiResponse(false, "This line is no longer in the group. Please reload.", null, 404);
    }
    $e = [];
    $acct = eppBdgT($in['acct'] ?? '');
    $cctr = eppBdgT($in['cctr'] ?? '');
    $anal = eppBdgT($in['anal'] ?? '');
    if ($acct === '') {
        $e['acct'] = "Please select the account.";
    } elseif (!eppTsPickable($acct, eppTsAccounts([$acct]), $old ? [$old['acct']] : [])) {
        $e['acct'] = "Please select an active account.";
    } else {
        $opts = eppBdgAcctOptions($acct, $cctr, $anal);
        if ($cctr === '') {
            $e['cctr'] = "Please select the cost center.";
        } elseif (!eppTsPickable($cctr, $opts['cctrs'], $old && $old['acct'] === $acct ? [$old['cctr']] : [])) {
            $e['cctr'] = "Please select a cost center of this account.";
        }
        if ($anal !== '' && !eppTsPickable($anal, $opts['analyses'], $old && $old['acct'] === $acct ? [$old['anal']] : [])) {
            $e['anal'] = "Please select an analysis code of this account.";
        }
    }
    $check = eppBdgT($in['check'] ?? '') ?: 'R';
    if (!isset(EPP_BDG_CHECKS[$check])) {
        $e['check'] = "Please select the transaction check.";
    }
    $refs = array_values(array_unique(array_filter(array_map('eppBdgT', (array)($in['refSer'] ?? [])), 'strlen')));
    $known = array_column(eppBdgOptions("SELECT TRIM(TRAN_REF) AS V, DESCR AS D FROM BCS_TRAN_REF"), 'value');
    if ($bad = array_diff($refs, $known)) {
        $e['refSer'] = "Unknown reference type: " . implode(', ', $bad) . ".";
    }
    $periods = array_column(eppBdgPeriods($bud), 'value');
    $amounts = [];
    $badAmt = [];
    foreach ($periods as $p) {
        $v = trim((string)(($in['amounts'] ?? [])[$p] ?? ''));
        if ($v === '') {
            $v = '0';
        }
        if (!preg_match('/^-?\d{1,12}(\.\d{1,2})?$/', $v)) {
            $badAmt[] = $p;
        }
        $amounts[$p] = $v;
    }
    if ($badAmt) {
        $e['amounts'] = "Please enter amounts with at most 2 decimals (" . count($badAmt) . " month(s)).";
        $e += array_combine(array_map(fn($p) => "amt_{$p}", $badAmt), array_fill(0, count($badAmt), 'Not an amount.'));
    }
    $newKey = "{$acct}|{$cctr}|{$anal}";
    if (!$e && $newKey !== $key) {
        $dup = multiRec(
            "SELECT G.GRP_DECR FROM BCS_BUDGET_ACCT_DET D JOIN BCS_BUDGET_GROUPS G ON G.GRP_ID = D.GRP_ID
              WHERE D.BUDGET_ID = TO_NUMBER(:p_id) AND D.ACCT_CODE = :p_acct AND D.CCTR_CODE = :p_cctr
                AND NVL(D.ANAL_CODE, '~') = NVL(:p_anal, '~') AND ROWNUM = 1",
            [':p_id' => $bud['id'], ':p_acct' => $acct, ':p_cctr' => $cctr, ':p_anal' => $anal === '' ? null : $anal]
        );
        if ($dup) {
            $e['acct'] = "This account, cost center and analysis code are already budgeted in group " . eppBdgT($dup[0]['GRP_DECR']) . ".";
        }
    }
    eppBdgFail($e);
    $by = eppBdgBy($empCode);
    $base = [':p_id' => $bud['id'], ':p_gid' => $grp['id']];
    if ($old && $newKey !== $key) {
        $b = $base + [':p_acct' => $acct, ':p_cctr' => $cctr, ':p_anal' => $anal === '' ? null : $anal,
                      ':p_oacct' => $old['acct'], ':p_occtr' => $old['cctr'], ':p_oanal' => $old['anal'] === '' ? null : $old['anal']];
        eppTaskExec(
            "UPDATE BCS_BUDGET_ACCT_DET SET ACCT_CODE = :p_acct, CCTR_CODE = :p_cctr, ANAL_CODE = :p_anal
              WHERE BUDGET_ID = TO_NUMBER(:p_id) AND GRP_ID = TO_NUMBER(:p_gid) AND ACCT_CODE = :p_oacct AND CCTR_CODE = :p_occtr
                AND NVL(ANAL_CODE, '~') = NVL(:p_oanal, '~')",
            $b
        );
    }
    foreach ($amounts as $p => $v) {
        $b = $base + [':p_acct' => $acct, ':p_cctr' => $cctr, ':p_anal' => $anal === '' ? null : $anal, ':p_prd' => $p, ':p_amt' => $v,
                      ':p_check' => $check, ':p_refs' => $refs ? implode(',', $refs) : null, ':p_by' => $by];
        $n = eppTaskExec(
            "UPDATE BCS_BUDGET_ACCT_DET SET BUDGET_AMT = TO_NUMBER(:p_amt), ALLOC_AMT = TO_NUMBER(:p_amt), CHECK_TYPE = :p_check,
                    REF_SER = :p_refs, CHG_ON = SYSDATE, CHG_BY = :p_by
              WHERE BUDGET_ID = TO_NUMBER(:p_id) AND GRP_ID = TO_NUMBER(:p_gid) AND ACCT_CODE = :p_acct AND CCTR_CODE = :p_cctr
                AND NVL(ANAL_CODE, '~') = NVL(:p_anal, '~') AND PRD_CODE = :p_prd",
            $b
        );
        if ($n === 0) {
            $b[':p_sites'] = $bud['sites'];
            eppTaskExec(
                "INSERT INTO BCS_BUDGET_ACCT_DET (BUDGET_ID, GRP_ID, ACCT_CODE, CCTR_CODE, ANAL_CODE, PRD_CODE, BUDGET_AMT, ALLOC_AMT, CONS_AMT,
                                                  CHECK_TYPE, REF_SER, SITE_CODE, CHG_ON, CHG_BY)
                 VALUES (TO_NUMBER(:p_id), TO_NUMBER(:p_gid), :p_acct, :p_cctr, :p_anal, :p_prd, TO_NUMBER(:p_amt), TO_NUMBER(:p_amt), 0,
                         :p_check, :p_refs, :p_sites, SYSDATE, :p_by)",
                $b
            );
        }
    }
    eppBdgSyncAcct($bud['id'], $grp['id'], $acct, $check, $by);
    if ($old && $old['acct'] !== $acct) {
        eppBdgSyncAcct($bud['id'], $grp['id'], $old['acct'], $check, $by);
    }
    eppBdgProc('budget_rebuild', $bud['id']);
}

/** Deletes a line of the group (every month); refused once it has actuals. */
function eppBdgDeleteLine(array $bud, array $grp, string $key, string $empCode): void
{
    foreach (eppBdgLines($bud['id'], $grp['id']) as $l) {
        if ($l['key'] !== $key) {
            continue;
        }
        if ((float)$l['actual'] != 0) {
            apiResponse(false, "This line has actuals booked against it, so it can't be deleted.", null, 400);
        }
        $b = [':p_id' => $bud['id'], ':p_gid' => $grp['id'], ':p_acct' => $l['acct'], ':p_cctr' => $l['cctr'],
              ':p_anal' => $l['anal'] === '' ? null : $l['anal']];
        eppTaskExec(
            "DELETE FROM BCS_BUDGET_ACCT_DET WHERE BUDGET_ID = TO_NUMBER(:p_id) AND GRP_ID = TO_NUMBER(:p_gid) AND ACCT_CODE = :p_acct
                AND CCTR_CODE = :p_cctr AND NVL(ANAL_CODE, '~') = NVL(:p_anal, '~')",
            $b
        );
        eppBdgSyncAcct($bud['id'], $grp['id'], $l['acct'], $l['check'], eppBdgBy($empCode));
        eppBdgProc('budget_rebuild', $bud['id']);
        return;
    }
    apiResponse(false, "This line is no longer in the group. Please reload.", null, 404);
}

/**
 * The Summary: per group (by Display Seq), budget and actual per month and in all, rounded.
 * {periods [{value,label}], rows [{ser, descr, top, formula, months {prd: [budget, actual]}, total [budget, actual]}]}.
 * A sum formula group's month is its formula over the groups' months; its total, its formula over their totals.
 */
function eppBdgSummary(array $bud, string $from, string $to): array
{
    $periods = array_values(array_filter(eppBdgPeriods($bud), fn($p) => $p['value'] >= $from && $p['value'] <= $to));
    $groups = eppBdgGroups($bud['id']);
    $amt = [];
    foreach (multiRec(
        "SELECT TO_CHAR(GRP_ID) AS G, PRD_CODE, NVL(SUM(BUDGET_AMT), 0) AS B, NVL(SUM(CONS_AMT), 0) AS C FROM BCS_BUDGET_ACCT_DET
          WHERE BUDGET_ID = TO_NUMBER(:p_id) AND PRD_CODE BETWEEN :p_from AND :p_to GROUP BY GRP_ID, PRD_CODE",
        [':p_id' => $bud['id'], ':p_from' => $from, ':p_to' => $to]
    ) ?: [] as $r) {
        $amt[(string)$r['G']][eppBdgT($r['PRD_CODE'])] = [(float)$r['B'], (float)$r['C']];
    }
    $bySeq = [];
    foreach ($groups as $g) {
        $bySeq[(string)(int)$g['seq']][] = $g;
    }
    // A group's [budget, actual] for a month ('' = all the months), through the formulas. Each value is worked out
    // once ($memo); a formula loop in old data counts as 0 ($busy).
    $memo = [];
    $busy = [];
    $val = function (array $g, string $prd, int $i) use (&$val, &$bySeq, &$amt, &$memo, &$busy, $periods): float {
        $k = "{$g['id']}|{$prd}|{$i}";
        if (isset($memo[$k])) {
            return $memo[$k];
        }
        if (isset($busy[$k])) {
            return 0.0;
        }
        $busy[$k] = true;
        if ($g['formula'] !== '') {
            $tokens = eppBdgTokens($g['formula']) ?? [];
            $v = (float)eppBdgEval($tokens, function ($n) use ($val, $bySeq, $prd, $i) {
                $sum = 0.0;
                foreach ($bySeq[(string)(int)$n] ?? [] as $o) {
                    $sum += $val($o, $prd, $i);
                }
                return $sum;
            });
        } elseif ($prd !== '') {
            $v = $amt[$g['id']][$prd][$i] ?? 0.0;
        } else {
            $v = 0.0;
            foreach ($periods as $p) {
                $v += $amt[$g['id']][$p['value']][$i] ?? 0.0;
            }
        }
        unset($busy[$k]);
        return $memo[$k] = $v;
    };
    $rows = [];
    foreach ($groups as $g) {
        $months = [];
        foreach ($periods as $p) {
            $months[$p['value']] = [round($val($g, $p['value'], 0)), round($val($g, $p['value'], 1))];
        }
        $rows[] = ['ser' => $g['ser'], 'descr' => $g['descr'], 'top' => $g['parent'] === '', 'formula' => $g['formula'] !== '',
                   'months' => $months, 'total' => [round($val($g, '', 0)), round($val($g, '', 1))]];
    }
    return ['periods' => $periods, 'rows' => $rows];
}

/**
 * Summary Details: the actuals per group and line, per month. {periods, groups [{descr, total, lines [{acct, cctr,
 * anal, months {prd: amount|null}, total}]}], totals {prd}, total}. As the old report, an Opening... / Closing... group
 * shows no total of its own.
 */
function eppBdgSummaryDetail(array $bud, string $from, string $to): array
{
    $periods = array_values(array_filter(eppBdgPeriods($bud), fn($p) => $p['value'] >= $from && $p['value'] <= $to));
    $codes = array_column($periods, 'value');
    $out = ['periods' => $periods, 'groups' => [], 'totals' => array_fill_keys($codes, 0.0), 'total' => 0.0];
    foreach (eppBdgGroups($bud['id']) as $g) {
        if ($g['formula'] !== '' || $g['lines'] === 0) {
            continue;
        }
        $grp = ['descr' => $g['descr'], 'total' => 0.0, 'lines' => []];
        foreach (eppBdgLines($bud['id'], $g['id']) as $l) {
            $months = [];
            $t = 0.0;
            foreach ($codes as $c) {
                $has = array_key_exists($c, $l['actuals']);
                $v = $has ? round((float)$l['actuals'][$c]) : null;
                $months[$c] = $v;
                $t += (float)$v;
                $out['totals'][$c] += (float)$v;
            }
            $out['total'] += $t;
            $grp['total'] += $t;
            $grp['lines'][] = [
                'acct' => $l['acct'] . ($l['acctText'] !== '' ? ' - ' . $l['acctText'] : ''),
                'cctr' => $l['cctr'] . ($l['cctrText'] !== '' ? ' - ' . $l['cctrText'] : ''),
                'anal' => $l['anal'] === '' ? '' : $l['anal'] . ($l['analText'] !== '' ? ' - ' . $l['analText'] : ''),
                'months' => $months, 'total' => $t,
            ];
        }
        if (stripos($g['descr'], 'Opening') === 0 || stripos($g['descr'], 'Closing') === 0) {
            $grp['total'] = null;
        }
        $out['groups'][] = $grp;
    }
    return $out;
}
