<?php
/*
 * Leave rules checked on the server when a leave is applied for (lr_save.php) and
 * when the form checks CL (lr_validate.php), so both give the same answer.
 * Needs the sql helpers (lr_head.php).
 */

// Leave types with no balance to check.
const LR_RULE_NO_BALANCE_TYPES = ['LWP'];
const LR_CL_MAX_PER_MONTH = 3;
const LR_CL_MAX_DAYS = 2;

/**
 * Days of a leave, as the form counts them: every calendar day from the first to the
 * last date, less half a day for Middle -> End or Beginning -> Middle.
 * 0 when the dates are wrong.
 */
function lrLeaveDays(string $fromIso, string $toIso, string $starts, string $ends): float
{
    $from = DateTime::createFromFormat('!Y-m-d', $fromIso);
    $to = DateTime::createFromFormat('!Y-m-d', $toIso);
    if (!$from || !$to || $from > $to) return 0.0;
    $days = (float)($from->diff($to)->days + 1);
    if (($starts === 'M' && $ends === 'E') || ($starts === 'B' && $ends === 'M')) {
        $days -= 0.5;
    }
    return $days;
}

/**
 * CL applications of an employee in the month of $fromIso (the request being made is
 * not counted). Each request in EPT_BCS_EMP_LEAVES_TEMP counts once, whatever its
 * length. EPT_BCS_EMP_LEAVES holds one row per day for those same requests once the HOD
 * approves them, so only its days that no request covers are added (leave entered in
 * EPP directly), one per day.
 */
function lrClApplicationsInMonth(string $empCode, string $fromIso, string $excludeId = ''): int
{
    $from = DateTime::createFromFormat('!Y-m-d', $fromIso);
    if (!$from) return 0;
    $row = singRec("
        SELECT
            (SELECT COUNT(*) FROM EPT_BCS_EMP_LEAVES_TEMP T
              WHERE T.EMP_CODE = :p_emp AND TRIM(T.LVE_CODE) = 'CL'
                AND T.STATUS NOT IN ('X', 'R')
                AND TO_CHAR(T.ID) <> :p_excl
                AND T.LVE_DATE_FR <= TO_DATE(:p_me, 'YYYY-MM-DD')
                AND T.LVE_DATE_TO >= TO_DATE(:p_ms, 'YYYY-MM-DD'))
          + (SELECT COUNT(DISTINCT TRUNC(L.LVE_DATE_FR)) FROM EPT_BCS_EMP_LEAVES L
              WHERE L.EMP_CODE = :p_emp AND TRIM(L.LVE_CODE) = 'CL'
                AND NVL(L.STATUS, 'A') NOT IN ('X', 'R')
                AND L.LVE_DATE_FR <= TO_DATE(:p_me, 'YYYY-MM-DD')
                AND L.LVE_DATE_TO >= TO_DATE(:p_ms, 'YYYY-MM-DD')
                AND NOT EXISTS (
                    SELECT 1 FROM EPT_BCS_EMP_LEAVES_TEMP T2
                     WHERE T2.EMP_CODE = L.EMP_CODE AND TRIM(T2.LVE_CODE) = 'CL'
                       AND T2.STATUS NOT IN ('X', 'R')
                       AND TRUNC(L.LVE_DATE_FR) BETWEEN T2.LVE_DATE_FR AND T2.LVE_DATE_TO)) CNT
        FROM DUAL
    ", [
        ':p_emp'  => $empCode,
        ':p_excl' => $excludeId === '' ? '-1' : $excludeId,
        ':p_ms'   => $from->format('Y-m-01'),
        ':p_me'   => $from->format('Y-m-t'),
    ]);
    return (int)($row['CNT'] ?? 0);
}

/**
 * Balance of a leave type on a date, less the employee's requests still pending
 * (STATUS T). Null when the employee has no balance row for that type and date.
 */
function lrAvailableBalance(string $empCode, string $leaveCode, string $onIso): ?float
{
    $row = singRec("
        SELECT BAL_DAYS FROM (
            SELECT BAL_DAYS FROM EPT_BCS_LEAVE_BALANCE
             WHERE EMP_CODE = :p_emp AND TRIM(LVE_CODE) = :p_type
               AND TO_DATE(:p_dt, 'YYYY-MM-DD') BETWEEN EFF_DATE AND UPTO_DATE + 1
             ORDER BY EFF_DATE DESC
        ) WHERE ROWNUM = 1
    ", [':p_emp' => $empCode, ':p_type' => $leaveCode, ':p_dt' => $onIso]);
    if (!$row) return null;
    return (float)$row['BAL_DAYS'] - lrPendingDays($empCode, $leaveCode);
}

/** Days of the leave type already applied and still waiting for approval. */
function lrPendingDays(string $empCode, string $leaveCode): float
{
    $pending = singRec("
        SELECT NVL(SUM(TOTAL_DAYS), 0) D FROM EPT_BCS_EMP_LEAVES_TEMP
         WHERE EMP_CODE = :p_emp AND TRIM(LVE_CODE) = :p_type AND STATUS = 'T'
    ", [':p_emp' => $empCode, ':p_type' => $leaveCode]);
    return (float)($pending['D'] ?? 0);
}
