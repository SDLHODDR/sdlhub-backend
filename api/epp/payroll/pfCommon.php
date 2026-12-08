<?php
/*
 * EPP > Admin > Payroll > PF Calculation (old pf_contribution.php, "PF Orgnisation"): an
 * employee's PF ledger from April 2009.
 *
 *   BCS_PF_OPNBAL    yearly opening balances (an April row per year: employee PF_AMT, employer
 *                    EPF_AMT, pension EFPF_AMT, the year's interest on it *_INT, and manual
 *                    adjustments *_ADJ added to it). A pre-2009 joiner's first one is keyed in.
 *   BCS_PF_CNTRY     monthly contributions (with that month's interest % and interest amounts)
 *   BCS_PF_WITHDRAW  monthly withdrawals
 *
 * Calculate rebuilds the monthly rows from the confirmed payroll vouchers (AD codes PF, EPF,
 * EFPF), then recalculates. Recalculate works the interest up to "Period Upto", as the old page:
 *   - a month's contribution less its withdrawal earns interest for the rest of the year
 *     (April 11 months ... March none), at the year's rate (BCS_PF_INTPERC), rounded to rupees
 *   - each April, the opening balance earns a full year's interest; the next April's opening is
 *     opening + its interest + the year's contributions, withdrawals and interest (+ the
 *     adjustments keyed against that April); pension has no interest
 *   - after the last month, the opening's interest for the months so far is added and the
 *     balance is written as the opening of the month after "Period Upto"
 *
 * Changes to the old page (its calculation had bugs that changed the figures):
 *   - the closing balance is written for the month after Period Upto (the old one went to a
 *     blank period, from a session value that no longer existed, and piled up on every run)
 *   - a month with no contribution gets a zero row with no interest (the old one charged
 *     interest on the whole running balance there, counting it twice)
 *   - the interest rate is the employee's company's (the old lookup used a session value that
 *     was never set, so Calculate saved no rate)
 *   - withdrawals load into the month popup and are saved against the right month (the old
 *     popup always showed 0 and a new month's withdrawal was saved without its month)
 *   - the opening-adjustment popup changes only the adjustments (it showed the amounts and
 *     interest as editable but ignored them); pension shows its own figures, not the employer's
 *   - saving a popup doesn't recalculate (the old attempt ran without a Period Upto and did
 *     nothing); Recalculate does it
 *
 * Access: users with the page's screen (no authorization step).
 */

require_once __DIR__ . "/../vendor/vendorCommon.php";

const EPP_PF_PROC = 'pf_contribution.php';
const EPP_PF_START = '200904';          // the ledger starts April 2009
const EPP_PF_OPENING_DOJ = '2009-03-31'; // joined on / before: the first opening is keyed in

/** 'edit' (403 otherwise). */
function eppPfAccess(string $empCode): string
{
    return eppVndAccess($empCode, EPP_PF_PROC, 'pf_contribution', 'PF calculation', true);
}

/** A number from Oracle (".5" -> 0.5). */
function eppPfF($value): float
{
    return (float)trim((string)($value ?? '0'));
}

/** Months of interest left in the year for a month's contribution: Apr 11 ... Mar 0. */
function eppPfMonthsLeft(string $prd): int
{
    return (15 - (int)substr($prd, 4, 2)) % 12;
}

/** Months of the year so far, a month included: Apr 1 ... Mar 12. */
function eppPfMonthsSoFar(string $prd): int
{
    return ((int)substr($prd, 4, 2) + 8) % 12 + 1;
}

/** The month after a YYYYMM. */
function eppPfNextPrd(string $prd): string
{
    $y = (int)substr($prd, 0, 4);
    $m = (int)substr($prd, 4, 2) + 1;
    return $m > 12 ? sprintf('%04d01', $y + 1) : sprintf('%04d%02d', $y, $m);
}

/** "Mon-YYYY" of a YYYYMM. */
function eppPfMonth(string $prd): string
{
    $d = DateTime::createFromFormat('!Ym', $prd);
    return $d ? $d->format('M-Y') : $prd;
}

/** Active employees, and former ones, paid at the site: [{value, label}]. */
function eppPfEmployees(string $site): array
{
    return array_map(fn($r) => [
        'value' => trim((string)$r['V']),
        'label' => trim((string)$r['V']) . ' - ' . trim((string)$r['D']) . ($r['STATUS'] === 'A' ? '' : ' (Inactive)'),
    ], multiRec(
        "SELECT TRIM(EMP_CODE) AS V, TRIM(EMP_FNAME) || ' ' || TRIM(EMP_LNAME) AS D, TRIM(STATUS) AS STATUS
           FROM BCS_EMPLOYEE WHERE TRIM(PAY_SITE) = :p_site ORDER BY EMP_CODE",
        [':p_site' => $site]
    ) ?: []);
}

/** The employee: {code, name, site, doj (Y-m-d), dojPrd, pfNo, uanNo, company}; null when not found. */
function eppPfEmployee(string $code): ?array
{
    $r = $code === '' ? null : (multiRec(
        "SELECT TRIM(E.EMP_CODE) AS CODE, TRIM(E.EMP_FNAME) || ' ' || TRIM(E.EMP_LNAME) AS NAME, TRIM(E.PAY_SITE) AS SITE,
                TO_CHAR(E.DATE_JOIN, 'YYYY-MM-DD') AS DOJ, TO_CHAR(E.DATE_JOIN, 'YYYYMM') AS DOJ_PRD,
                E.PF_NO, E.UAN_NO, TRIM(S.FIN_ENTITY) AS FIN_ENTITY
           FROM BCS_EMPLOYEE E LEFT JOIN BCS_SITE S ON TRIM(S.SITE_CODE) = TRIM(E.PAY_SITE)
          WHERE TRIM(E.EMP_CODE) = :p_emp",
        [':p_emp' => $code]
    )[0] ?? null);
    return $r ? [
        'code'    => $r['CODE'],
        'name'    => trim((string)$r['NAME']),
        'site'    => (string)($r['SITE'] ?? ''),
        'doj'     => (string)($r['DOJ'] ?? ''),
        'dojPrd'  => (string)($r['DOJ_PRD'] ?? ''),
        'pfNo'    => trim((string)($r['PF_NO'] ?? '')),
        'uanNo'   => trim((string)($r['UAN_NO'] ?? '')),
        'company' => (string)($r['FIN_ENTITY'] ?? ''),
    ] : null;
}

/** The employee from a request value, at one of the user's sites; 400 / 404 otherwise. */
function eppPfRequireEmployee($raw, string $empCode): array
{
    $employee = eppPfEmployee(mb_strtoupper(trim((string)($raw ?? ''))));
    if (!$employee) {
        apiResponse(false, "Please select the employee.", null, 400);
    }
    if (!in_array($employee['site'], array_column(eppVndUserSites($empCode), 'value'), true)) {
        apiResponse(false, "This employee isn't paid at one of your sites.", null, 403);
    }
    return $employee;
}

/** Whether the employee's first opening balance is keyed in (joined by 31-Mar-2009). */
function eppPfHasOpening(array $employee): bool
{
    return $employee['doj'] !== '' && $employee['doj'] <= EPP_PF_OPENING_DOJ;
}

/** Where the ledger starts: April 2009, or the month of joining when later. */
function eppPfStart(array $employee): string
{
    return $employee['dojPrd'] !== '' && $employee['dojPrd'] > EPP_PF_START ? $employee['dojPrd'] : EPP_PF_START;
}

/** Yearly interest rates {ACCT_PRD code: %}: the company's, else any company's for the year. */
function eppPfRates(string $company): array
{
    $rates = [];
    foreach (multiRec(
        "SELECT TRIM(CODE) AS CODE, MAX(INT_PERC) KEEP (DENSE_RANK FIRST ORDER BY CASE WHEN TRIM(FIN_ENTITY) = :p_fin THEN 0 ELSE 1 END) AS RATE
           FROM BCS_PF_INTPERC GROUP BY TRIM(CODE)",
        [':p_fin' => $company]
    ) ?: [] as $r) {
        $rates[$r['CODE']] = eppPfF($r['RATE']);
    }
    return $rates;
}

/** Periods from..to with their accounting year: [{code, year}]. */
function eppPfPeriods(string $from, string $to): array
{
    return array_map(fn($r) => ['code' => trim((string)$r['CODE']), 'year' => trim((string)$r['ACCT_PRD'])], multiRec(
        "SELECT TRIM(CODE) AS CODE, TRIM(ACCT_PRD) AS ACCT_PRD FROM BCS_PERIOD
          WHERE TRIM(CODE) BETWEEN :p_from AND :p_to ORDER BY CODE",
        [':p_from' => $from, ':p_to' => $to]
    ) ?: []);
}

/** Withdrawals {prd: {id, pf, epf}}. */
function eppPfWithdrawals(string $emp): array
{
    $out = [];
    foreach (multiRec("SELECT TO_CHAR(ID) AS ID, TRIM(PRD_CODE) AS PRD, PF_AMT, EPF_AMT FROM BCS_PF_WITHDRAW WHERE TRIM(EMP_CODE) = :p_emp", [':p_emp' => $emp]) ?: [] as $w) {
        $out[$w['PRD']] = ['id' => $w['ID'], 'pf' => eppPfF($w['PF_AMT']), 'epf' => eppPfF($w['EPF_AMT'])];
    }
    return $out;
}

/** "Period Upto" choices: from the ledger start up to last month, latest first. */
function eppPfUptoOptions(array $employee): array
{
    $last = date('Ym', strtotime('first day of last month'));
    return array_map(fn($p) => ['value' => $p['code'], 'label' => eppPfMonth($p['code'])], array_reverse(eppPfPeriods(eppPfStart($employee), $last)));
}

/**
 * The ledger as the old page listed it: opening rows ("Interest Updated on" the day before)
 * and months, before this month, without all-zero ones; totals restart at each opening.
 */
function eppPfGet(array $employee): array
{
    $emp = $employee['code'];
    $rows = multiRec(
        "SELECT * FROM (
            SELECT TO_CHAR(ID) AS ID, 0 AS INT_PERC, TRIM(PRD_CODE) AS PRD, PF_AMT + NVL(PF_AMT_ADJ, 0) AS PF_AMT,
                   EPF_AMT + NVL(EPF_AMT_ADJ, 0) AS EPF_AMT, EFPF_AMT + NVL(EFPF_AMT_ADJ, 0) AS EFPF_AMT, 1 AS FL
              FROM BCS_PF_OPNBAL WHERE TRIM(EMP_CODE) = :p_emp
            UNION ALL
            SELECT TO_CHAR(ID), INT_PERC, TRIM(PRD_CODE), PF_AMT, EPF_AMT, EFPF_AMT, 2
              FROM BCS_PF_CNTRY WHERE TRIM(EMP_CODE) = :p_emp
         ) ORDER BY PRD, FL",
        [':p_emp' => $emp]
    ) ?: [];
    $wdr = eppPfWithdrawals($emp);
    $thisMonth = date('Ym');

    $out = [];
    $tot = ['pf' => 0.0, 'epf' => 0.0, 'wpf' => 0.0, 'wepf' => 0.0, 'efpf' => 0.0];
    $lastMon = '';
    $monthRows = 0;
    foreach ($rows as $r) {
        $prd = (string)$r['PRD'];
        $opening = (int)$r['FL'] === 1;
        if (!$opening) {
            $monthRows++;
        }
        $pf = abs(eppPfF($r['PF_AMT']));
        $epf = abs(eppPfF($r['EPF_AMT']));
        $efpf = abs(eppPfF($r['EFPF_AMT']));
        $w = $wdr[$prd] ?? ['pf' => 0.0, 'epf' => 0.0];
        if ($prd < $thisMonth) {
            $lastMon = eppPfMonth($prd);
            if ($pf + $epf == 0) {
                continue;
            }
            $day = DateTime::createFromFormat('!Ym', $prd);
            $out[] = [
                'id'      => $r['ID'],
                'opening' => $opening,
                'prd'     => $prd,
                'label'   => $opening ? "Interest Updated on " . ($day ? $day->modify('-1 day')->format('d-M-Y') : $prd) : eppPfMonth($prd),
                'rate'    => eppPfF($r['INT_PERC']),
                'pf'      => $pf,
                'epf'     => $epf,
                'wpf'     => abs($w['pf']),
                'wepf'    => abs($w['epf']),
                'efpf'    => $efpf,
            ];
        }
        if ($opening) {
            $tot = ['pf' => $pf, 'epf' => $epf, 'wpf' => $tot['wpf'] + abs($w['pf']), 'wepf' => $tot['wepf'] + abs($w['epf']), 'efpf' => $efpf];
        } else {
            $tot['pf'] += $pf;
            $tot['epf'] += $epf;
            $tot['wpf'] += abs($w['pf']);
            $tot['wepf'] += abs($w['epf']);
            $tot['efpf'] += $efpf;
        }
    }

    // Period Upto defaults to the last month calculated (before this month), else last month.
    $months = array_values(array_filter(array_column($rows, 'PRD'), fn($p) => $p < $thisMonth));
    $upto = eppPfUptoOptions($employee);
    $default = $months ? max($months) : '';
    if (!in_array($default, array_column($upto, 'value'), true)) {
        $default = $upto[0]['value'] ?? '';
    }

    return [
        'employee'   => $employee,
        'hasOpening' => eppPfHasOpening($employee),
        'rows'       => $out,
        'totals'     => $tot,
        'lastMonth'  => $lastMon,
        'monthRows'  => $monthRows,
        'uptoOptions' => $upto,
        'upto'       => $default,
    ];
}

/**
 * Works the interest and yearly openings up to $upto (see the top). Inside the caller's
 * transaction.
 */
function eppPfRecalc(array $employee, string $upto, string $by): void
{
    $emp = $employee['code'];
    $rates = eppPfRates($employee['company']);
    $periods = array_values(array_filter(eppPfPeriods(eppPfStart($employee), $upto), fn($p) => isset($rates[$p['year']])));
    if (!$periods) {
        apiResponse(false, "There is no PF interest rate for the years up to " . eppPfMonth($upto) . ".", null, 400);
    }
    $first = $periods[0]['code'];

    $months = [];
    foreach (multiRec(
        "SELECT TO_CHAR(ID) AS ID, TRIM(PRD_CODE) AS PRD, INT_PERC, PF_AMT, EPF_AMT, EFPF_AMT FROM BCS_PF_CNTRY WHERE TRIM(EMP_CODE) = :p_emp",
        [':p_emp' => $emp]
    ) ?: [] as $m) {
        $months[$m['PRD']] = $m;
    }
    $wdr = eppPfWithdrawals($emp);

    // Openings after the first month are worked out again; their adjustments are kept.
    $adj = [];
    foreach (multiRec(
        "SELECT TRIM(PRD_CODE) AS PRD, NVL(PF_AMT_ADJ, 0) AS PF, NVL(EPF_AMT_ADJ, 0) AS EPF, NVL(EFPF_AMT_ADJ, 0) AS EFPF
           FROM BCS_PF_OPNBAL WHERE TRIM(EMP_CODE) = :p_emp AND TRIM(PRD_CODE) > :p_first",
        [':p_emp' => $emp, ':p_first' => $first]
    ) ?: [] as $a) {
        $adj[$a['PRD']] = ['pf' => eppPfF($a['PF']), 'epf' => eppPfF($a['EPF']), 'efpf' => eppPfF($a['EFPF'])];
    }
    $b = [':p_emp' => $emp, ':p_first' => $first];
    eppTaskExec("DELETE FROM BCS_PF_OPNBAL WHERE TRIM(EMP_CODE) = :p_emp AND TRIM(PRD_CODE) > :p_first", $b);

    // The opening of the first month's year (April), when there is one.
    $yearStart = (string)(multiRec(
        "SELECT TO_CHAR(FR_DATE, 'YYYYMM') AS PRD FROM BCS_ACCT_PERIOD WHERE TO_DATE(:p_prd, 'YYYYMM') BETWEEN FR_DATE AND TO_DATE",
        [':p_prd' => $first]
    )[0]['PRD'] ?? $first);
    $o = multiRec(
        "SELECT TO_CHAR(ID) AS ID, PF_AMT + NVL(PF_AMT_ADJ, 0) AS PF, EPF_AMT + NVL(EPF_AMT_ADJ, 0) AS EPF, EFPF_AMT + NVL(EFPF_AMT_ADJ, 0) AS EFPF
           FROM BCS_PF_OPNBAL WHERE TRIM(EMP_CODE) = :p_emp AND TRIM(PRD_CODE) = :p_prd",
        [':p_emp' => $emp, ':p_prd' => $yearStart]
    )[0] ?? null;
    $open = ['id' => $o['ID'] ?? '', 'pf' => eppPfF($o['PF'] ?? 0), 'epf' => eppPfF($o['EPF'] ?? 0), 'efpf' => eppPfF($o['EFPF'] ?? 0)];

    $setOpeningInterest = function (string $id, float $pf, float $epf) {
        if ($id === '') {
            return;
        }
        $ib = [':p_pf' => (string)$pf, ':p_epf' => (string)$epf, ':p_id' => $id];
        eppTaskExec("UPDATE BCS_PF_OPNBAL SET PF_INT = TO_NUMBER(:p_pf), EPF_INT = TO_NUMBER(:p_epf) WHERE ID = :p_id", $ib);
    };
    $insertOpening = function (string $prd, float $pf, float $epf, float $efpf, array $a) use ($emp): string {
        $ob = [
            ':p_emp' => $emp, ':p_prd' => $prd, ':p_pf' => (string)$pf, ':p_epf' => (string)$epf, ':p_efpf' => (string)$efpf,
            ':p_apf' => (string)$a['pf'], ':p_aepf' => (string)$a['epf'], ':p_aefpf' => (string)$a['efpf'], ':p_new' => '',
        ];
        eppTaskExec(
            "INSERT INTO BCS_PF_OPNBAL (EMP_CODE, PRD_CODE, PF_AMT, PF_INT, EPF_AMT, EPF_INT, EFPF_AMT, EFPF_INT, PF_AMT_ADJ, EPF_AMT_ADJ, EFPF_AMT_ADJ)
             VALUES (:p_emp, :p_prd, TO_NUMBER(:p_pf), 0, TO_NUMBER(:p_epf), 0, TO_NUMBER(:p_efpf), 0,
                     TO_NUMBER(:p_apf), TO_NUMBER(:p_aepf), TO_NUMBER(:p_aefpf))
             RETURNING TO_CHAR(ID) INTO :p_new",
            $ob,
            [':p_new']
        );
        return (string)$ob[':p_new'];
    };

    $year = ['pf' => 0.0, 'epf' => 0.0, 'efpf' => 0.0];
    $lastRate = 0.0;
    $last = $first;
    $noAdj = ['pf' => 0.0, 'epf' => 0.0, 'efpf' => 0.0];
    foreach ($periods as $i => $p) {
        $prd = $p['code'];
        if ($i > 0 && substr($prd, 4, 2) === '04') {
            // New year: last year's interest on its opening, and this year's opening.
            $intPf = round($open['pf'] * $lastRate / 100);
            $intEpf = round($open['epf'] * $lastRate / 100);
            $setOpeningInterest($open['id'], $intPf, $intEpf);
            $pf = round($open['pf'] + $intPf + $year['pf']);
            $epf = round($open['epf'] + $intEpf + $year['epf']);
            $efpf = round($open['efpf'] + $year['efpf']);
            $a = $adj[$prd] ?? $noAdj;
            $open = ['id' => $insertOpening($prd, $pf, $epf, $efpf, $a), 'pf' => $pf + $a['pf'], 'epf' => $epf + $a['epf'], 'efpf' => $efpf + $a['efpf']];
            $year = ['pf' => 0.0, 'epf' => 0.0, 'efpf' => 0.0];
        }

        $m = $months[$prd] ?? null;
        $rate = ($m && trim((string)$m['INT_PERC']) !== '') ? eppPfF($m['INT_PERC']) : $rates[$p['year']];
        if (!$m) {
            $nb = [':p_emp' => $emp, ':p_prd' => $prd, ':p_rate' => (string)$rate, ':p_by' => $by, ':p_new' => ''];
            eppTaskExec(
                "INSERT INTO BCS_PF_CNTRY (EMP_CODE, PRD_CODE, INT_PERC, PF_AMT, PF_INT, EPF_AMT, EPF_INT, EFPF_AMT, EFPF_INT, CHG_ON, CHG_BY)
                 VALUES (:p_emp, :p_prd, TO_NUMBER(:p_rate), 0, 0, 0, 0, 0, 0, SYSDATE, :p_by)
                 RETURNING TO_CHAR(ID) INTO :p_new",
                $nb,
                [':p_new']
            );
            $m = ['ID' => (string)$nb[':p_new'], 'PF_AMT' => 0, 'EPF_AMT' => 0, 'EFPF_AMT' => 0];
        }
        $w = $wdr[$prd] ?? ['pf' => 0.0, 'epf' => 0.0];
        $pf = eppPfF($m['PF_AMT']) - $w['pf'];
        $epf = eppPfF($m['EPF_AMT']) - $w['epf'];
        $left = eppPfMonthsLeft($prd);
        $intPf = round($pf * $rate / 1200 * $left);
        $intEpf = round($epf * $rate / 1200 * $left);
        $ub = [':p_pf' => (string)$intPf, ':p_epf' => (string)$intEpf, ':p_id' => $m['ID']];
        eppTaskExec("UPDATE BCS_PF_CNTRY SET PF_INT = TO_NUMBER(:p_pf), EPF_INT = TO_NUMBER(:p_epf), EFPF_INT = 0 WHERE ID = :p_id", $ub);

        $year['pf'] += $pf + $intPf;
        $year['epf'] += $epf + $intEpf;
        $year['efpf'] += eppPfF($m['EFPF_AMT']);
        $lastRate = $rate;
        $last = $prd;
    }

    // The balance after Period Upto: the opening's interest for the months so far, and the
    // opening of the next month.
    if ($open['pf'] + $open['epf'] + $year['pf'] + $year['epf'] != 0) {
        $so = eppPfMonthsSoFar($last);
        $intPf = round($open['pf'] * $lastRate / 1200 * $so);
        $intEpf = round($open['epf'] * $lastRate / 1200 * $so);
        $setOpeningInterest($open['id'], $intPf, $intEpf);
        $next = eppPfNextPrd($last);
        $insertOpening(
            $next,
            round($open['pf'] + $intPf + $year['pf']),
            round($open['epf'] + $intEpf + $year['epf']),
            round($open['efpf'] + $year['efpf']),
            $adj[$next] ?? $noAdj
        );
    }
}

/**
 * Rebuilds the monthly rows from the confirmed payroll vouchers (PF, EPF, EFPF) since the first
 * opening (or April 2009), with the year's rate and the month's interest. Inside the caller's
 * transaction.
 */
function eppPfRebuild(array $employee, string $by): void
{
    $emp = $employee['code'];
    $b = [':p_emp' => $emp];
    eppTaskExec("DELETE FROM BCS_PF_CNTRY WHERE TRIM(EMP_CODE) = :p_emp", $b);

    $opn = (string)(multiRec("SELECT MIN(TRIM(PRD_CODE)) AS PRD FROM BCS_PF_OPNBAL WHERE TRIM(EMP_CODE) = :p_emp", [':p_emp' => $emp])[0]['PRD'] ?? '');
    $rates = eppPfRates($employee['company']);
    $data = [];
    foreach (multiRec(
        "SELECT TRIM(D.AD_CODE) AS AD, TRIM(V.PRD_CODE) AS PRD, P.ACCT_PRD, SUM(D.AMOUNT) AS AMOUNT
           FROM BCS_PAYROLL_VOUCHER_DET D
           JOIN BCS_PAYROLL_VOUCHER V ON V.TRAN_ID = D.TRAN_ID
           LEFT JOIN BCS_PERIOD P ON TRIM(P.CODE) = TRIM(V.PRD_CODE)
          WHERE V.CONFIRMED = 'Y' AND V.EFF_DATE BETWEEN DATE '2009-04-01' AND SYSDATE
            AND TRIM(V.PRD_CODE) >= NVL(:p_opn, TRIM(V.PRD_CODE))
            AND TRIM(V.EMP_CODE) = :p_emp AND TRIM(D.AD_CODE) IN ('PF', 'EPF', 'EFPF')
          GROUP BY TRIM(D.AD_CODE), TRIM(V.PRD_CODE), P.ACCT_PRD
          ORDER BY 2, 1",
        [':p_emp' => $emp, ':p_opn' => $opn === '' ? null : $opn]
    ) ?: [] as $r) {
        $data[$r['PRD']]['year'] = trim((string)$r['ACCT_PRD']);
        $data[$r['PRD']][$r['AD']] = abs(eppPfF($r['AMOUNT']));
    }
    foreach ($data as $prd => $d) {
        $rate = $rates[$d['year']] ?? 0.0;
        $left = eppPfMonthsLeft((string)$prd);
        $pf = $d['PF'] ?? 0.0;
        $epf = $d['EPF'] ?? 0.0;
        $ib = [
            ':p_emp' => $emp, ':p_prd' => (string)$prd, ':p_rate' => (string)$rate,
            ':p_pf' => (string)$pf, ':p_pfi' => (string)round($pf * $rate / 1200 * $left),
            ':p_epf' => (string)$epf, ':p_epfi' => (string)round($epf * $rate / 1200 * $left),
            ':p_efpf' => (string)($d['EFPF'] ?? 0.0), ':p_by' => $by,
        ];
        eppTaskExec(
            "INSERT INTO BCS_PF_CNTRY (EMP_CODE, PRD_CODE, INT_PERC, PF_AMT, PF_INT, EPF_AMT, EPF_INT, EFPF_AMT, EFPF_INT, CHG_ON, CHG_BY)
             VALUES (:p_emp, :p_prd, TO_NUMBER(:p_rate), TO_NUMBER(:p_pf), TO_NUMBER(:p_pfi), TO_NUMBER(:p_epf), TO_NUMBER(:p_epfi),
                     TO_NUMBER(:p_efpf), 0, SYSDATE, :p_by)",
            $ib
        );
    }
}

/** A signed amount ("-120.50") or null when blank; adds an error when it isn't a number. */
function eppPfAmount(array &$errors, string $field, string $label, $raw, bool $signed = false): ?string
{
    $value = str_replace(',', '', trim((string)($raw ?? '')));
    if ($value === '') {
        return null;
    }
    if (!preg_match($signed ? '/^-?\d{1,12}(\.\d{1,2})?$/' : '/^\d{1,12}(\.\d{1,2})?$/', $value)) {
        $errors[$field] = "{$label} must be a number" . ($signed ? '' : ' (0 or more)') . " with at most 2 decimals.";
    }
    return $value;
}
