<?php
/*
 * EPP > Admin > Masters > Emp. Shifts Rota (old emp_shift_rota.php): the shift of each active
 * employee of the chosen payroll groups for up to 7 days (BCS_EMPLOYEE_SHIFTS: EMP_CODE,
 * ASON_DATE, SHFT_CODE). A day on leave (BCS_EMP_LEAVES) shows "Leave"; a day already marked
 * present (BCS_ATTD_REG STATUS 'P') is locked, as before.
 *
 * Access: users with the page's screen.
 */

require_once __DIR__ . "/../vendor/vendorCommon.php";

const EPP_ROTA_PROC = 'emp_shift_rota.php';
const EPP_ROTA_MAX_DAYS = 7;

/** 'edit' / 'view' (403 otherwise). */
function eppRotaAccess(string $empCode, bool $needEdit = false): string
{
    return eppVndAccess($empCode, EPP_ROTA_PROC, EPP_ROTA_PROC, 'the shift rota', $needEdit);
}

/** Payroll groups: [{value, label}]. */
function eppRotaGroups(): array
{
    return eppVndOpts(multiRec("SELECT TRIM(PGRP_CODE) AS V, PGRP_DESC AS D FROM BCS_PAYROLL_GROUPS ORDER BY PGRP_CODE") ?: []);
}

/** Shifts: [{value: code, label: "CODE (start-end)", time}] (one per code, as the old list). */
function eppRotaShifts(): array
{
    $out = [];
    foreach (multiRec("SELECT TRIM(SHFT_CODE) AS C, TRIM(START_TIME) AS S, TRIM(END_TIME) AS E FROM BCS_ATTD_SHIFT ORDER BY SHFT_CODE") ?: [] as $r) {
        if ($r['C'] === '' || isset($out[$r['C']])) {
            continue;
        }
        $time = "{$r['S']}-{$r['E']}";
        $out[$r['C']] = ['value' => $r['C'], 'label' => "{$r['C']} ({$time})", 'time' => $time];
    }
    return array_values($out);
}

/**
 * The checked request: [from, to (YYYY-MM-DD), groups[], dates[]]; field errors stop it (400).
 * From..To at most 7 days, as before.
 */
function eppRotaRange(array $in): array
{
    $errors = [];
    $from = eppVndValue($errors, 'from', 'From Date', $in['from'] ?? null, null, 'date', true);
    $to = eppVndValue($errors, 'to', 'To Date', $in['to'] ?? null, null, 'date', true);
    $valid = array_column(eppRotaGroups(), 'value');
    $groups = array_values(array_unique(array_filter(array_map(fn($g) => mb_strtoupper(trim((string)$g)), is_array($in['groups'] ?? null) ? $in['groups'] : []))));
    if (!$groups) {
        $errors['groups'] = "Please select the payroll group.";
    } elseif (array_diff($groups, $valid)) {
        $errors['groups'] = "Please select valid payroll groups.";
    }
    $dates = [];
    if (empty($errors['from']) && empty($errors['to']) && $from !== null && $to !== null) {
        if ($to < $from) {
            $errors['to'] = "To date can't be before the from date.";
        } else {
            for ($d = new DateTime($from); $d->format('Y-m-d') <= $to; $d->modify('+1 day')) {
                $dates[] = $d->format('Y-m-d');
                if (count($dates) > EPP_ROTA_MAX_DAYS) {
                    $errors['to'] = "The dates can cover at most " . EPP_ROTA_MAX_DAYS . " days.";
                    break;
                }
            }
        }
    }
    eppVndStopOnErrors($errors);
    return [$from, $to, $groups, $dates];
}

/** ":p_g0, :p_g1, ..." for the groups (binds added). */
function eppRotaInList(array $values, string $prefix, array &$binds): string
{
    $names = [];
    foreach (array_values($values) as $i => $v) {
        $binds[":{$prefix}{$i}"] = $v;
        $names[] = ":{$prefix}{$i}";
    }
    return implode(', ', $names);
}

/**
 * The rota: { from, to, dates, groups: [{code, label}], employees: [{code, name, group, previous,
 * days: {date: {shift, state: open | leave | locked}}}] }.
 */
function eppRotaGet(string $from, string $to, array $groups, array $dates): array
{
    $binds = [];
    $in = eppRotaInList($groups, 'p_g', $binds);
    $emps = multiRec(
        "SELECT TRIM(E.EMP_CODE) AS EMP_CODE, INITCAP(TRIM(E.EMP_FNAME || ' ' || E.EMP_LNAME)) AS NAME,
                TRIM(E.PROC_GROUP) AS PROC_GROUP, TRIM(E.WORK_SHIFT) AS WORK_SHIFT
           FROM BCS_EMPLOYEE E
          WHERE E.STATUS = 'A' AND TRIM(E.PROC_GROUP) IN ({$in})
          ORDER BY E.PROC_GROUP, E.EMP_CODE",
        $binds
    ) ?: [];
    $range = [':p_from' => $from, ':p_to' => $to];
    $empSql = "SELECT TRIM(EMP_CODE) FROM BCS_EMPLOYEE WHERE STATUS = 'A' AND TRIM(PROC_GROUP) IN ({$in})";

    // Shifts of the days, and of the day before (the previous shift).
    $shifts = [];
    foreach (multiRec(
        "SELECT TRIM(EMP_CODE) AS EMP_CODE, TO_CHAR(ASON_DATE, 'YYYY-MM-DD') AS D, TRIM(SHFT_CODE) AS SHFT_CODE
           FROM BCS_EMPLOYEE_SHIFTS
          WHERE TRIM(EMP_CODE) IN ({$empSql})
            AND TRUNC(ASON_DATE) BETWEEN TO_DATE(:p_from, 'YYYY-MM-DD') - 1 AND TO_DATE(:p_to, 'YYYY-MM-DD')",
        $binds + $range
    ) ?: [] as $r) {
        $shifts[$r['EMP_CODE']][$r['D']] = $r['SHFT_CODE'];
    }
    // Leaves covering the days (the old page caught one-day leaves only).
    $leaves = [];
    foreach (multiRec(
        "SELECT TRIM(EMP_CODE) AS EMP_CODE, TO_CHAR(TRUNC(LVE_DATE_FR), 'YYYY-MM-DD') AS F, TO_CHAR(TRUNC(NVL(LVE_DATE_TO, LVE_DATE_FR)), 'YYYY-MM-DD') AS T
           FROM BCS_EMP_LEAVES
          WHERE TRIM(EMP_CODE) IN ({$empSql})
            AND TRUNC(LVE_DATE_FR) <= TO_DATE(:p_to, 'YYYY-MM-DD')
            AND TRUNC(NVL(LVE_DATE_TO, LVE_DATE_FR)) >= TO_DATE(:p_from, 'YYYY-MM-DD')",
        $binds + $range
    ) ?: [] as $r) {
        foreach ($dates as $d) {
            if ($d >= $r['F'] && $d <= $r['T']) {
                $leaves[$r['EMP_CODE']][$d] = true;
            }
        }
    }
    // Days already marked present.
    $present = [];
    foreach (multiRec(
        "SELECT TRIM(EMP_CODE) AS EMP_CODE, TO_CHAR(ATTD_DATE, 'YYYY-MM-DD') AS D
           FROM BCS_ATTD_REG
          WHERE TRIM(EMP_CODE) IN ({$empSql}) AND TRIM(STATUS) = 'P'
            AND TRUNC(ATTD_DATE) BETWEEN TO_DATE(:p_from, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD')",
        $binds + $range
    ) ?: [] as $r) {
        $present[$r['EMP_CODE']][$r['D']] = true;
    }

    $before = (new DateTime($from))->modify('-1 day')->format('Y-m-d');
    $groupLabels = array_column(eppRotaGroups(), 'label', 'value');
    $out = [];
    foreach ($emps as $e) {
        $code = $e['EMP_CODE'];
        $days = [];
        foreach ($dates as $d) {
            $days[$d] = [
                'shift' => $shifts[$code][$d] ?? '',
                'state' => isset($leaves[$code][$d]) ? 'leave' : (isset($present[$code][$d]) ? 'locked' : 'open'),
            ];
        }
        $out[] = [
            'code'     => $code,
            'name'     => trim((string)$e['NAME']),
            'group'    => $e['PROC_GROUP'],
            'previous' => ($shifts[$code][$before] ?? '') ?: (string)$e['WORK_SHIFT'],
            'days'     => $days,
        ];
    }
    return [
        'from'      => $from,
        'to'        => $to,
        'dates'     => $dates,
        'groups'    => array_map(fn($g) => ['code' => $g, 'label' => $groupLabels[$g] ?? $g], $groups),
        'employees' => $out,
    ];
}
