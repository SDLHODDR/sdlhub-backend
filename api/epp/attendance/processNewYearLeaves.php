<?php
/*
 * New Year Leaves: Process (old monthly_process_sv.php?newLve).
 * Request:  POST { site, group, year, emps: ["04873", ...],
 *                  values: { "04873": { "PL": {newLeaves: "25", encash: "5"}, ... }, ... } }
 * Response: { message }; field errors in errors, keyed "emp.code.newLeaves" / "emp.code.encash".
 *
 * In one transaction, for each chosen employee (locked), for each leave without a balance for
 * the year yet: the figures are worked out again here (see newYearLeavesCommon.php) and a
 * balance row 01-Jan .. 31-Dec is added when the available days are above 0 (as before). When days are
 * encashed, the encashment (basic MBAS of the end of last month / 30 x days, rounded) is added to the employee's
 * month A/D as ITDR for the current month, as before.
 * Changed from the old page: the figures are checked here too (encash day up to the max
 * encashable), and an employee who already has an ITDR entry for the month stops the process
 * (the old insert failed on it).
 */

require_once __DIR__ . "/newYearLeavesCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}
eppAttAccess($empCode, 'newyear');
[$site, $group, $year, $dept] = eppNyFilters($empCode, $data);

$chosen = array_values(array_unique(array_map(fn($x) => trim((string)$x), (array)($data['emps'] ?? []))));
if (!$chosen) {
    apiResponse(false, "Please select at least one employee.", null, 400, ['emps' => "Please select at least one employee."]);
}
$page = eppNyData($site, $group, $year, $dept);
$byEmp = [];
foreach ($page['employees'] as $e) {
    $byEmp[$e['code']] = $e;
}
foreach ($chosen as $emp) {
    if (!isset($byEmp[$emp])) {
        apiResponse(false, "Employee {$emp} isn't in this group. Please reload.", null, 400);
    }
    if ($byEmp[$emp]['done']) {
        apiResponse(false, "Employee {$emp} already has all the {$year} balances. Please reload.", null, 409);
    }
}
$leaves = [];
foreach ($page['leaves'] as $lv) {
    $leaves[$lv['code']] = $lv;
}
$values = is_array($data['values'] ?? null) ? $data['values'] : [];

// Check the entries and work out each leave.
$errors = [];
$plan = [];   // emp => [code => {prev, enc, avail}]
foreach ($chosen as $emp) {
    foreach ($byEmp[$emp]['rows'] as $row) {
        if ($row['done']) {
            continue;
        }
        $lc = $row['code'];
        $lv = $leaves[$lc];
        $in = is_array($values[$emp][$lc] ?? null) ? $values[$emp][$lc] : [];
        $newTxt = trim((string)($in['newLeaves'] ?? ''));
        $encTxt = trim((string)($in['encash'] ?? ''));
        $key = "{$emp}.{$lc}";
        if ($newTxt === '') {
            $newTxt = '0';
        }
        if (!preg_match('/^\d{1,4}(\.\d)?$/', $newTxt)) {
            $errors["{$key}.newLeaves"] = "{$emp} {$lc}: enter the new leaves as a number (one decimal).";
            continue;
        }
        if ($encTxt !== '' && !preg_match('/^\d{1,4}(\.\d)?$/', $encTxt)) {
            $errors["{$key}.encash"] = "{$emp} {$lc}: enter the encash days as a number (one decimal).";
            continue;
        }
        $prev = eppNyNum($row['prev']);
        $enc = eppNyNum($encTxt);
        if ($enc > 0 && $lv['encashable'] !== 'Y') {
            $errors["{$key}.encash"] = "{$emp} {$lc}: this leave can't be encashed.";
            continue;
        }
        $c = eppNyCalc($lv, $prev, (float)$newTxt, 0.0);
        if ($enc > $c['maxEnc'] + 0.00001) {
            $errors["{$key}.encash"] = "{$emp} {$lc}: at most " . eppNyText($c['maxEnc']) . " day(s) can be encashed.";
            continue;
        }
        $c = eppNyCalc($lv, $prev, (float)$newTxt, $enc);
        $plan[$emp][$lc] = ['prev' => $row['prev'], 'enc' => $enc, 'avail' => $c['avail']];
    }
}
if ($errors) {
    apiResponse(false, reset($errors), null, 400, $errors);
}

$start = sprintf('%04d-01-01', $year);
$end = sprintf('%04d-12-31', $year);
$by = mb_substr(mb_strtoupper($empCode), 0, 10);

try {
    $period = multiRec(
        "SELECT CODE, TO_CHAR(FR_DATE, 'YYYY-MM-DD') AS FR, TO_CHAR(TO_DATE, 'YYYY-MM-DD') AS TOD
           FROM BCS_PERIOD WHERE TRUNC(SYSDATE) BETWEEN FR_DATE AND TO_DATE AND ROWNUM = 1"
    );
    $added = 0;
    $encashed = 0;
    foreach ($chosen as $emp) {
        $lb = [':p_emp' => $emp];
        eppItemExec("UPDATE BCS_EMPLOYEE SET EMP_CODE = EMP_CODE WHERE EMP_CODE = :p_emp", $lb);
        $have = multiRec(
            "SELECT DISTINCT TRIM(LVE_CODE) AS LC FROM BCS_LEAVE_BALANCE
              WHERE EMP_CODE = :p_emp
                AND (TO_DATE(:p_st, 'YYYY-MM-DD') BETWEEN EFF_DATE AND UPTO_DATE OR TO_DATE(:p_en, 'YYYY-MM-DD') BETWEEN EFF_DATE AND UPTO_DATE)",
            [':p_emp' => $emp, ':p_st' => $start, ':p_en' => $end]
        ) ?: [];
        $taken = array_intersect(array_keys($plan[$emp] ?? []), array_column($have, 'LC'));
        if ($taken) {
            eppAttFail("Employee {$emp} already has the {$year} " . implode(', ', $taken) . " balance. Please reload.", [], 409);
        }

        $encDays = 0.0;
        foreach ($plan[$emp] ?? [] as $lc => $p) {
            if ($p['avail'] <= 0) {
                continue;   // as before: nothing added (and nothing encashed) for this leave
            }
            $ib = [
                ':p_emp' => $emp, ':p_lc' => $lc, ':p_st' => $start, ':p_en' => $end,
                ':p_av' => eppNyText($p['avail']), ':p_enc' => eppNyText($p['enc']),
                ':p_prev' => $p['prev'], ':p_ench' => $p['enc'] > 0 ? 'Y' : 'N',
                ':p_prd' => (string)$year, ':p_by' => $by,
            ];
            eppItemExec(
                "INSERT INTO BCS_LEAVE_BALANCE (ID, EMP_CODE, LVE_CODE, EFF_DATE, UPTO_DATE, EXP_DATE, AVAIL_DAYS, CONS_DAYS, BAL_DAYS,
                                                ENCH_DAYS, PREV_BAL, ENCASHABLE, ACCT_PRD, CONV_DAYS, CHG_ON, CHG_BY, STATUS, APPLY_COUNT)
                 VALUES (NULL, :p_emp, :p_lc, TO_DATE(:p_st, 'YYYY-MM-DD'), TO_DATE(:p_en, 'YYYY-MM-DD'), TO_DATE(:p_en, 'YYYY-MM-DD'),
                         " . eppItemNumSql(':p_av') . ", 0, " . eppItemNumSql(':p_av') . ", " . eppItemNumSql(':p_enc') . ",
                         " . eppItemNumSql(':p_prev') . ", :p_ench, :p_prd, 0, SYSDATE, :p_by, 'A', 0)",
                $ib
            );
            $added++;
            $encDays += $p['enc'];
        }

        if ($encDays > 0) {
            if (empty($period)) {
                eppAttFail("There is no payroll period for today, so the encashment can't be added.", [], 409);
            }
            $basic = multiRec(
                "SELECT AMOUNT FROM BCS_EMPLOYEE_AD
                  WHERE EMP_CODE = :p_emp AND AD_CODE = 'MBAS'
                    AND TRUNC(LAST_DAY(ADD_MONTHS(SYSDATE, -1))) BETWEEN EFF_DATE AND EXP_DATE AND ROWNUM = 1",
                [':p_emp' => $emp]
            );
            $amt = (string)round(eppNyNum($basic[0]['AMOUNT'] ?? 0) / 30 * $encDays);
            $dup = multiRec(
                "SELECT 1 AS X FROM BCS_EMP_MONTH_AD
                  WHERE EMP_CODE = :p_emp AND MONTH_CODE = :p_m AND AD_CODE = 'ITDR' AND EFF_DATE = TO_DATE(:p_fr, 'YYYY-MM-DD')",
                [':p_emp' => $emp, ':p_m' => (string)$period[0]['CODE'], ':p_fr' => $period[0]['FR']]
            );
            if (!empty($dup)) {
                eppAttFail("Employee {$emp} already has an ITDR entry for {$period[0]['CODE']}; the encashment can't be added.", [], 409);
            }
            $ab = [
                ':p_emp' => $emp, ':p_amt' => $amt, ':p_m' => (string)$period[0]['CODE'],
                ':p_fr' => $period[0]['FR'], ':p_to' => $period[0]['TOD'], ':p_by' => $by,
            ];
            eppItemExec(
                "INSERT INTO BCS_EMP_MONTH_AD (EMP_CODE, AD_CODE, AMOUNT, MONTH_CODE, EFF_DATE, EXP_DATE, TYPE, CHG_ON, CHG_BY, STATUS, CONFIRMED)
                 VALUES (:p_emp, 'ITDR', " . eppItemNumSql(':p_amt') . ", :p_m, TO_DATE(:p_fr, 'YYYY-MM-DD'), TO_DATE(:p_to, 'YYYY-MM-DD'),
                         'F', SYSDATE, :p_by, 'Y', 'Y')",
                $ab
            );
            $encashed++;
        }
    }
    oci_commit($sql___func___con);
    apiResponse(true, "Processed: " . count($chosen) . " employee(s), {$added} balance row(s) added" . ($encashed ? ", {$encashed} encashment(s) added to ITDR" : "") . ".");
} catch (Throwable $e) {
    oci_rollback($sql___func___con);
    error_log("processNewYearLeaves: " . $e->getMessage());
    apiResponse(false, "Unable to process. Nothing was changed.", null, 500);
}
