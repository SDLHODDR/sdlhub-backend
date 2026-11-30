<?php
/*
 * Income-tax rules for the IT Return preview (salaried resident individuals).
 * Pure functions: no database access, so they can be tested on their own.
 *
 * Rates are the ones in force for FY 2025-26 and FY 2026-27 (Finance Act 2025;
 * Budget 2026 made no change to slabs, rebate, standard deduction, surcharge or cess).
 * To add a year, add an entry to itrRulesByYear().
 */

/** Rules per financial year code ("25-26"). */
function itrRulesByYear(): array
{
    $new = [
        // [from, to (null = no upper limit), rate %]
        'slabs' => [
            [0, 400000, 0], [400000, 800000, 5], [800000, 1200000, 10],
            [1200000, 1600000, 15], [1600000, 2000000, 20], [2000000, 2400000, 25],
            [2400000, null, 30],
        ],
        'standard_deduction' => 75000,
        'rebate_limit' => 1200000,     // 87A: income up to this ...
        'rebate_max' => 60000,         // ... gets up to this much rebate
        'rebate_marginal_relief' => true,
        // [income above, rate %]; the new regime stops at 25%.
        'surcharge' => [[5000000, 10], [10000000, 15], [20000000, 25]],
    ];

    $old = [
        'slabs' => [[0, 250000, 0], [250000, 500000, 5], [500000, 1000000, 20], [1000000, null, 30]],
        // Basic exemption is higher for senior (60+) and super senior (80+) citizens.
        'slabs_senior' => [[0, 300000, 0], [300000, 500000, 5], [500000, 1000000, 20], [1000000, null, 30]],
        'slabs_super_senior' => [[0, 500000, 0], [500000, 1000000, 20], [1000000, null, 30]],
        'standard_deduction' => 50000,
        'rebate_limit' => 500000,
        'rebate_max' => 12500,
        'rebate_marginal_relief' => false,
        'surcharge' => [[5000000, 10], [10000000, 15], [20000000, 25], [50000000, 37]],
        'professional_tax_max' => 2500,          // section 16(iii)
        'self_occupied_interest_max' => 200000,  // section 24(b)
        'house_property_loss_max' => 200000,     // set-off against other income
    ];

    $common = ['cess' => 4];

    return [
        '25-26' => ['N' => $new + $common, 'O' => $old + $common],
        '26-27' => ['N' => $new + $common, 'O' => $old + $common],
    ];
}

/**
 * Rules for a year and regime. A year not configured uses the latest one,
 * with 'assumed' => true so the screen can say so.
 */
function itrRules(string $fyCode, string $regime): array
{
    $all = itrRulesByYear();
    $assumed = !isset($all[$fyCode]);
    if ($assumed) {
        $keys = array_keys($all);
        sort($keys);
        $fyCode = end($keys);
    }
    $rules = $all[$fyCode][$regime === 'O' ? 'O' : 'N'];
    $rules['fy'] = $fyCode;
    $rules['assumed'] = $assumed;
    return $rules;
}

/** "senior" (60-79) / "super_senior" (80+) / "" on the last day of the FY. */
function itrAgeCategory(?string $dob, string $fyEnd): string
{
    if (!$dob || !strtotime($dob)) return '';
    // A person born on 1 April is treated as reaching the age on 31 March.
    $age = (new DateTime($dob))->diff((new DateTime($fyEnd))->modify('+1 day'))->y;
    if ($age >= 80) return 'super_senior';
    if ($age >= 60) return 'senior';
    return '';
}

/** Tax on $income by slabs. */
function itrSlabTax(float $income, array $slabs): float
{
    $tax = 0.0;
    foreach ($slabs as [$from, $to, $rate]) {
        if ($income <= $from) break;
        $upper = $to === null ? $income : min($income, $to);
        $tax += ($upper - $from) * $rate / 100;
    }
    return $tax;
}

/** Rounds to the nearest 10 rupees (sections 288A / 288B). */
function itrRound10(float $amount): float
{
    return round($amount / 10) * 10;
}

/**
 * Full tax for a taxable income.
 * Returns tax, rebate, surcharge (after marginal relief), cess and total.
 */
function itrComputeTax(float $taxableIncome, array $rules, string $ageCategory = ''): array
{
    $income = max(0, itrRound10($taxableIncome));

    $slabs = $rules['slabs'];
    if ($ageCategory === 'super_senior' && isset($rules['slabs_super_senior'])) $slabs = $rules['slabs_super_senior'];
    elseif ($ageCategory === 'senior' && isset($rules['slabs_senior'])) $slabs = $rules['slabs_senior'];

    $slabTax = itrSlabTax($income, $slabs);

    /* Rebate u/s 87A, and (new regime) marginal relief just above the rebate limit:
       the tax may not exceed the income above the limit. */
    $rebate = 0.0;
    if ($income <= $rules['rebate_limit']) {
        $rebate = min($slabTax, $rules['rebate_max']);
    } elseif (!empty($rules['rebate_marginal_relief'])) {
        $excess = $income - $rules['rebate_limit'];
        if ($slabTax > $excess) $rebate = $slabTax - $excess;
    }
    $taxAfterRebate = max(0, $slabTax - $rebate);

    /* Surcharge, with marginal relief: above each threshold, tax + surcharge may not
       exceed the tax + surcharge at the threshold plus the income above it. */
    $surcharge = 0.0;
    $surchargeRelief = 0.0;
    $rate = 0;
    $threshold = 0;
    foreach ($rules['surcharge'] as [$above, $pct]) {
        if ($income > $above) { $rate = $pct; $threshold = $above; }
    }
    if ($rate > 0) {
        $surcharge = $taxAfterRebate * $rate / 100;

        $prevRate = 0;
        foreach ($rules['surcharge'] as [$above, $pct]) {
            if ($above < $threshold) $prevRate = $pct;
        }
        $taxAtThreshold = itrSlabTax($threshold, $slabs);
        $capAtThreshold = $taxAtThreshold * (1 + $prevRate / 100) + ($income - $threshold);
        if ($taxAfterRebate + $surcharge > $capAtThreshold) {
            $surchargeRelief = $taxAfterRebate + $surcharge - $capAtThreshold;
            $surcharge -= $surchargeRelief;
        }
    }

    $cess = ($taxAfterRebate + $surcharge) * $rules['cess'] / 100;
    $total = itrRound10($taxAfterRebate + $surcharge + $cess);

    return [
        'taxable_income'   => $income,
        'slab_tax'         => round($slabTax),
        'rebate'           => round($rebate),
        'tax_after_rebate' => round($taxAfterRebate),
        'surcharge_rate'   => $rate,
        'surcharge'        => round($surcharge),
        'surcharge_relief' => round($surchargeRelief),
        'cess'             => round($cess),
        'total'            => $total,
    ];
}

/**
 * Income from house property (section 24).
 *   $rentReceived: annual rent (let-out property; 0 = self-occupied)
 * Old regime: self-occupied interest up to 2 lakh; a loss is set off up to 2 lakh.
 * New regime: no self-occupied interest; a let-out loss is not set off.
 */
function itrHouseProperty(float $rentReceived, float $municipalTax, float $interest, string $regime, array $rules): array
{
    $standard = 0.0;
    if ($rentReceived > 0) {
        $annualValue = max(0, $rentReceived - $municipalTax);
        $standard = round($annualValue * 0.30, 2);           // section 24(a)
        $income = $annualValue - $standard - $interest;
        $allowedInterest = $interest;
    } else {
        $annualValue = 0.0;
        $allowedInterest = $regime === 'O' ? min($interest, $rules['self_occupied_interest_max']) : 0.0;
        $income = -$allowedInterest;
    }

    if ($income < 0) {
        $income = $regime === 'O' ? max($income, -$rules['house_property_loss_max']) : 0.0;
    }

    if ($income == 0) $income = 0.0; // no "-0"

    return [
        'annual_value'       => round($annualValue, 2),
        'standard_deduction' => $standard,
        'interest_allowed'   => round($allowedInterest, 2),
        'income'             => round($income, 2),
    ];
}

/**
 * HRA exemption, section 10(13A), worked out for each rent period:
 * least of HRA received, rent paid - 10% of basic, and 50% (metro) / 40% of basic,
 * with basic and HRA taken for the months of that period.
 * $periods: [['from' => 'YYYY-MM-DD', 'to' => ..., 'rent' => total rent, 'metro' => bool], ...]
 */
function itrHraExemption(array $periods, float $annualBasic, float $annualHra, string $fyStart, string $fyEnd): float
{
    $total = 0.0;
    foreach ($periods as $p) {
        if ($p['rent'] <= 0) continue;

        $from = max($p['from'] ?: $fyStart, $fyStart);
        $to = min($p['to'] ?: $fyEnd, $fyEnd);
        // The row is already tagged to this FY; dates that are missing, reversed or
        // outside the year (old data) are taken as the whole year.
        if ($from > $to) {
            $from = $fyStart;
            $to = $fyEnd;
        }

        $months = min(12, itrMonthsBetween($from, $to));
        if ($months <= 0) continue;

        $basic = $annualBasic * $months / 12;
        $hra = $annualHra * $months / 12;
        $rent = (float)$p['rent'];
        $total += max(0, min($hra, $rent - 0.10 * $basic, ($p['metro'] ? 0.50 : 0.40) * $basic));
    }
    return round($total, 2);
}

/** Whole months covered by a date range, rounding part months to the nearest. */
function itrMonthsBetween(string $from, string $to): int
{
    $days = (new DateTime($from))->diff((new DateTime($to))->modify('+1 day'))->days;
    return (int)round($days / (365 / 12));
}

/**
 * Chapter VI-A and section 10 deductions (old regime only), with the legal limits.
 * $sections: [['section_name' => ..., 'records' => [[head_id, description, limit, entered_amount, ...], ...]], ...]
 * Returns sections in the preview format, each with 'total' after the limits.
 */
function itrApplyDeductionLimits(array $sections): array
{
    // Heads that share one limit. The higher limit applies when the senior-citizen head is used.
    $groups = [
        'self_80d'    => ['heads' => [21, 93], 'limit' => fn($a) => ($a[93] ?? 0) > 0 ? 50000 : 25000],
        'parents_80d' => ['heads' => [8, 94],  'limit' => fn($a) => ($a[94] ?? 0) > 0 ? 50000 : 25000],
        '80ddb'       => ['heads' => [23, 24], 'limit' => fn($a) => ($a[24] ?? 0) > 0 ? 100000 : 40000],
    ];
    // 80DD is a fixed deduction, whatever was spent.
    $fixed80dd = fn($a) => ($a[44] ?? 0) > 0 ? 125000 : (($a[43] ?? 0) > 0 ? 75000 : 0);
    $noLimitHeads = [13]; // 80E: no upper limit by law

    $result = [];
    foreach ($sections as $section) {
        $name = $section['section_name'];
        $amounts = [];
        foreach ($section['records'] as $r) $amounts[(int)$r['head_id']] = (float)$r['entered_amount'];

        $is80C = stripos($name, '80C,') !== false || strtoupper(trim($name)) === 'SECTION 80C, 80CCC, 80CCD';

        $records = [];
        $total = 0.0;
        $groupUsed = [];
        foreach ($section['records'] as $r) {
            $head = (int)$r['head_id'];
            $amount = (float)$r['entered_amount'];
            $limit = (float)$r['limit'];
            $final = $amount;

            if ($is80C) {
                $limit = 150000; // combined limit, applied to the section total below
            } elseif (in_array($head, $noLimitHeads, true)) {
                $limit = 0;
            } elseif ($head === 43 || $head === 44) {
                $limit = $fixed80dd($amounts);
                $final = isset($groupUsed['80dd']) ? 0 : $limit;
                $groupUsed['80dd'] = true;
            } else {
                $inGroup = null;
                foreach ($groups as $key => $g) {
                    if (in_array($head, $g['heads'], true)) $inGroup = $key;
                }
                if ($inGroup) {
                    $limit = ($groups[$inGroup]['limit'])($amounts);
                    $left = $limit - ($groupUsed[$inGroup] ?? 0);
                    $final = max(0, min($amount, $left));
                    $groupUsed[$inGroup] = ($groupUsed[$inGroup] ?? 0) + $final;
                } elseif ($limit > 0) {
                    $final = min($amount, $limit);
                }
            }

            $r['limit'] = $limit;
            $r['final_amount'] = $final;
            $records[] = $r;
            $total += $final;
        }

        $entered = array_sum(array_column($section['records'], 'entered_amount'));
        if ($is80C) $total = min($total, 150000);

        $result[] = [
            'section_name'  => $name,
            'total_entered' => round($entered, 2),
            'total'         => round($total, 2),
            'records'       => $records,
        ];
    }
    return $result;
}
