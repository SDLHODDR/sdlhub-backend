<?php
/*
 * EPP > Admin > Payroll > Upload Month AD File (old upload_adcode_data.php, BCS_EMP_MONTH_AD):
 * one AD code's amounts for a period, for many employees, from a CSV file (employee code,
 * amount). Upload shows the file checked; Process saves the good rows (each replaces the
 * employee's amount for that period + AD code), confirmed, as before.
 *
 * Changes to the old page:
 *   - the file is checked: unknown employees, bad amounts and repeated employees are listed
 *     and left out (the old page saved whatever was in the file; a repeated employee silently
 *     kept the last amount)
 *   - the first line is skipped only when it is a heading (its amount isn't a number); the old
 *     page always skipped it, losing the first employee of a file without headings
 *   - a code Excel stripped of its leading zeros (5831 for 05831) is matched when exactly one
 *     employee fits
 *   - Process re-checks the rows on the server and saves them in one transaction
 *
 * Access: users with the page's screen.
 */

require_once __DIR__ . "/../vendor/vendorCommon.php";

const EPP_MAD_PROC = 'upload_adcode_data.php';
const EPP_MAD_TABLE = 'BCS_EMP_MONTH_AD';
const EPP_MAD_MAX_ROWS = 5000;
const EPP_MAD_MAX_BYTES = 2 * 1024 * 1024;

/** 'edit' (403 otherwise; there is no task to view it from). */
function eppMadAccess(string $empCode): string
{
    return eppVndAccess($empCode, EPP_MAD_PROC, 'upload_adcode_data', 'month AD data', true);
}

/** Periods of the login year: [{value, label}]. */
function eppMadPeriods(): array
{
    $year = trim((string)($_SESSION['epp_context']['year'] ?? ''));
    if ($year === '') {
        return [];
    }
    return eppVndOpts(multiRec(
        "SELECT TRIM(CODE) AS V, TRIM(CODE) AS D FROM BCS_PERIOD WHERE TRIM(ACCT_PRD) = :p_year ORDER BY CODE",
        [':p_year' => $year]
    ) ?: [], true);
}

/** Active AD codes: [{value, label}]. */
function eppMadAdCodes(): array
{
    return eppVndOpts(multiRec("SELECT TRIM(AD_CODE) AS V, DESCR AS D FROM BCS_ALLW_DEDN WHERE STATUS = 'A' ORDER BY AD_CODE") ?: []);
}

/** The period and AD code from the request, checked: [period, adCode]; 400 with field errors otherwise. */
function eppMadPick(array $input): array
{
    $period = mb_strtoupper(trim((string)($input['period'] ?? '')));
    $adCode = mb_strtoupper(trim((string)($input['adCode'] ?? '')));
    $errors = [];
    if (!in_array($period, array_column(eppMadPeriods(), 'value'), true)) {
        $errors['period'] = "Please select the period code.";
    }
    if (!in_array($adCode, array_column(eppMadAdCodes(), 'value'), true)) {
        $errors['adCode'] = "Please select the ad code.";
    }
    eppVndStopOnErrors($errors);
    return [$period, $adCode];
}

/** An amount as typed ("1,200.50") -> "1200.50", or null when it isn't a number >= 0. */
function eppMadAmount($raw): ?string
{
    $value = str_replace([',', ' '], '', trim((string)($raw ?? '')));
    return preg_match('/^\d+(\.\d+)?$/', $value) ? $value : null;
}

/**
 * Checks rows [{code, amount}] (in file order): each gets {line, code, name, amount, ok, message,
 * current}. code is the employee's real code when matched; current is the amount it replaces.
 */
function eppMadCheck(array $rows, string $period, string $adCode): array
{
    // The employees named in the file, matched exactly or without leading zeros.
    $wanted = [];
    foreach ($rows as $r) {
        $c = mb_strtoupper(trim((string)$r['code']));
        if ($c !== '') {
            $wanted[$c] = true;
            $wanted[ltrim($c, '0') ?: '0'] = true;
        }
    }
    $exact = [];
    $loose = [];
    foreach (array_chunk(array_keys($wanted), 500) as $chunk) {
        $binds = [];
        foreach ($chunk as $i => $c) {
            $binds[":p_c{$i}"] = (string)$c;
        }
        $in = implode(', ', array_keys($binds));
        foreach (multiRec(
            "SELECT TRIM(EMP_CODE) AS CODE, TRIM(EMP_FNAME) || ' ' || TRIM(EMP_LNAME) AS NAME FROM BCS_EMPLOYEE
              WHERE TRIM(EMP_CODE) IN ({$in}) OR NVL(LTRIM(TRIM(EMP_CODE), '0'), '0') IN ({$in})",
            $binds
        ) ?: [] as $e) {
            $exact[$e['CODE']] = trim((string)$e['NAME']);
            $loose[ltrim($e['CODE'], '0') ?: '0'][$e['CODE']] = true;
        }
    }

    // Amounts already saved for the period + AD code.
    $current = [];
    foreach (multiRec(
        "SELECT TRIM(EMP_CODE) AS CODE, AMOUNT FROM " . EPP_MAD_TABLE . " WHERE TRIM(MONTH_CODE) = :p_prd AND TRIM(AD_CODE) = :p_ad",
        [':p_prd' => $period, ':p_ad' => $adCode]
    ) ?: [] as $c) {
        $current[$c['CODE']] = eppMadNum($c['AMOUNT']);
    }

    $seen = [];
    $out = [];
    foreach ($rows as $r) {
        $typed = mb_strtoupper(trim((string)$r['code']));
        $amount = eppMadAmount($r['amount']);
        $code = $typed;
        $message = '';
        if (!isset($exact[$typed])) {
            $matches = array_keys($loose[ltrim($typed, '0') ?: '0'] ?? []);
            $code = count($matches) === 1 ? $matches[0] : $typed;
        }
        if ($typed === '') {
            $message = "No employee code.";
        } elseif (!isset($exact[$code])) {
            $message = "Employee not found.";
        } elseif ($amount === null) {
            $message = "Amount isn't a number.";
        } elseif (isset($seen[$code])) {
            $message = "Repeated (line {$seen[$code]} is used).";
        }
        if ($message === '') {
            $seen[$code] = $r['line'];
        }
        $out[] = [
            'line'    => $r['line'],
            'code'    => $code,
            'typed'   => $typed,
            'name'    => $exact[$code] ?? '',
            'amount'  => $amount ?? trim((string)$r['amount']),
            'ok'      => $message === '',
            'message' => $message,
            'current' => $message === '' ? ($current[$code] ?? null) : null,
        ];
    }
    return $out;
}

/** Oracle gives .5 for 0.5. */
function eppMadNum($value): string
{
    $value = trim((string)($value ?? ''));
    return str_starts_with($value, '.') ? "0{$value}" : $value;
}
