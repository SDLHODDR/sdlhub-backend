<?php
/*
 * Leave authorization helpers, shared by lr_auth.php (one request), lr_auth_bulk.php
 * (several) and lr_auth_insights.php (the checks shown on the Leaves Authorization page).
 *
 * Requests are EPT_BCS_EMP_LEAVES_TEMP rows (T = pending, A = approved, R = rejected,
 * X = cancelled); the authorizer's task is the open EPT_USER_TASKS row (task 109) whose
 * TRAN_CODE is the request ID.
 *
 * Checks use the data there is (no notice-period or minimum-staffing rules exist):
 *   balance   - BAL_DAYS of the request's leave type, less the employee's pending requests
 *               of that type ahead of it (earlier first day), must cover the request
 *               (LWP has no balance);
 *   retro     - applied on or after the first leave day;
 *   coverage  - a teammate (same REPORT_TO) is on approved leave on any of the dates.
 * Each is returned with blocksBulk: balance stops a bulk approval; retro (applied late)
 * and coverage are only warnings. Applying on or after the day is normal for unplanned
 * leave, and blocking it kept most pending requests out of the bulk approval.
 * Notice given (working days) and teammates' pending requests are shown, not flagged.
 */

const LR_LEAVE_TASK_ID = 109;
// Leave types with no balance to check.
const LR_NO_BALANCE_TYPES = ['LWP'];

/**
 * The authorizer's open leave tasks, by request ID: [TRAN_CODE => user task ID].
 * Same visibility as getTable.php: assigned to them, or unassigned and in their profile.
 */
function lrOpenLeaveTasks(string $empCode): array
{
    $rows = multiRec("
        SELECT DISTINCT eut.ID, eut.TRAN_CODE
        FROM EPT_USER_TASKS eut
        INNER JOIN EPT_PROFILE_TASK ept ON eut.TASK_ID = ept.TASK_ID
        WHERE eut.TASK_ID = :p_task_id AND eut.STATUS = 'O'
          AND (eut.EMP_CODE_FOR = :p_emp_code
               OR (eut.EMP_CODE_FOR IS NULL
                   AND ept.PROFILE_ID IN (SELECT PROFILE_ID FROM EPT_EMP_PROFILE WHERE EMP_CODE = :p_emp_code2)))
    ", [':p_task_id' => LR_LEAVE_TASK_ID, ':p_emp_code' => $empCode, ':p_emp_code2' => $empCode]);

    $tasks = [];
    foreach ($rows ?: [] as $row) {
        if ((string)$row['TRAN_CODE'] !== '') {
            $tasks[(string)$row['TRAN_CODE']] = (string)$row['ID'];
        }
    }
    return $tasks;
}

/** IN-list of whole numbers for SQL (IDs are checked with ctype_digit first). */
function lrInList(array $ids): string
{
    $ids = array_values(array_filter(array_map('strval', $ids), 'ctype_digit'));
    return $ids ? implode(',', $ids) : '0';
}

/** Dates (Y-m-d => true) that are holidays or weekly offs for each holiday group. */
function lrHolidayDates(array $groups, string $fromIso, string $toIso): array
{
    $groups = array_values(array_filter(array_unique(array_map('trim', $groups))));
    if (!$groups) return [];
    $binds = [':p_fr' => $fromIso, ':p_to' => $toIso];
    $names = [];
    foreach ($groups as $i => $group) {
        $binds[":p_g$i"] = $group;
        $names[] = ":p_g$i";
    }
    $rows = multiRec("
        SELECT TRIM(HOL_GRP) HOL_GRP, TO_CHAR(HOL_DATE, 'YYYY-MM-DD') DT
        FROM EPT_BCS_HOLIDAYS
        WHERE STATUS = 'A' AND HOL_TYPE <> 'O'
          AND HOL_DATE BETWEEN TO_DATE(:p_fr, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD')
          AND TRIM(HOL_GRP) IN (" . implode(',', $names) . ")
    ", $binds);
    $dates = [];
    foreach ($rows ?: [] as $row) {
        $dates[$row['HOL_GRP']][$row['DT']] = true;
    }
    return $dates;
}

/** Working days strictly between two dates (neither end counted), skipping $offDays. */
function lrWorkingDaysBetween(string $fromIso, string $toIso, array $offDays): int
{
    $count = 0;
    $day = strtotime($fromIso . ' +1 day');
    $end = strtotime($toIso);
    while ($day < $end) {
        if (empty($offDays[date('Y-m-d', $day)])) $count++;
        $day = strtotime('+1 day', $day);
    }
    return $count;
}

/** Days (Y-m-d) from one date to another, both included. */
function lrDays(string $fromIso, string $toIso): array
{
    $days = [];
    for ($day = strtotime($fromIso); $day <= strtotime($toIso); $day = strtotime('+1 day', $day)) {
        $days[] = date('Y-m-d', $day);
    }
    return $days;
}

function lrName(array $row): string
{
    $name = implode(' ', array_filter([trim((string)($row['EMP_FNAME'] ?? '')), trim((string)($row['EMP_LNAME'] ?? ''))],
        static fn($part) => $part !== '' && $part !== '.'));
    return ucwords(strtolower($name));
}

/**
 * Checks for the pending requests with these IDs (only pending ones are returned).
 * $detail adds the employee's leave balances, recent approved leave ($historyDays before
 * the request) and the teammates on leave or pending on the dates (used by the popup).
 */
function lrInsights(array $ids, bool $detail = false, int $historyDays = 90): array
{
    $requests = multiRec("
        SELECT T.ID, T.EMP_CODE, TRIM(T.LVE_CODE) LVE_CODE, T.TOTAL_DAYS, T.REASON,
               T.LVE_START_ON, T.LVE_END_ON,
               TO_CHAR(T.LVE_DATE_FR, 'YYYY-MM-DD') FR_ISO, TO_CHAR(T.LVE_DATE_TO, 'YYYY-MM-DD') TO_ISO,
               TO_CHAR(T.CHG_ON, 'YYYY-MM-DD') APPLIED_ISO, TO_CHAR(T.CHG_ON, 'DD-Mon-YYYY HH:MI AM') APPLIED_ON,
               E.EMP_FNAME, E.EMP_LNAME, TRIM(E.REPORT_TO) REPORT_TO, TRIM(E.HOL_TBLNO) HOL_GRP,
               L.LVE_DESC
        FROM EPT_BCS_EMP_LEAVES_TEMP T
        LEFT JOIN EPT_BCS_EMPLOYEE E ON E.EMP_CODE = T.EMP_CODE
        LEFT JOIN EPT_BCS_LEAVES L ON TRIM(L.LVE_CODE) = TRIM(T.LVE_CODE)
        WHERE T.ID IN (" . lrInList($ids) . ") AND T.STATUS = 'T'
    ");
    if (!$requests) return [];

    // One holiday lookup for every employee involved, over all the dates needed.
    $minIso = min(array_merge(array_column($requests, 'APPLIED_ISO'), array_column($requests, 'FR_ISO')));
    $maxIso = max(array_column($requests, 'TO_ISO'));
    if ($detail) $minIso = min($minIso, date('Y-m-d', strtotime($minIso . " -$historyDays days -60 days")));
    $holidays = lrHolidayDates(array_column($requests, 'HOL_GRP'), $minIso, $maxIso);

    $result = [];
    foreach ($requests as $req) {
        $empCode = $req['EMP_CODE'];
        $type = $req['LVE_CODE'];
        $days = (float)$req['TOTAL_DAYS'];
        $offDays = $holidays[$req['HOL_GRP']] ?? [];

        // Balance of this leave type on the first leave day, less other pending requests.
        // Latest row. ROWNUM, not FETCH FIRST: the database is Oracle 11g.
        $balanceRow = singRec("
            SELECT AVAIL_DAYS, CONS_DAYS, BAL_DAYS FROM (
                SELECT AVAIL_DAYS, CONS_DAYS, BAL_DAYS FROM EPT_BCS_LEAVE_BALANCE
                WHERE EMP_CODE = :p_emp AND TRIM(LVE_CODE) = :p_type
                  AND TO_DATE(:p_fr, 'YYYY-MM-DD') BETWEEN EFF_DATE AND UPTO_DATE + 1
                ORDER BY EFF_DATE DESC
            ) WHERE ROWNUM = 1
        ", [':p_emp' => $empCode, ':p_type' => $type, ':p_fr' => $req['FR_ISO']]);
        // The employee's other pending requests of this type: all of them (shown), and those
        // ahead of this one (earlier first day, or same day and applied first). Only those
        // ahead are reserved, so an employee's requests are covered in date order; counting
        // all of them flagged every request once together they exceeded the balance, and
        // none of that employee's requests could be approved in bulk.
        $pendingRow = singRec("
            SELECT NVL(SUM(TOTAL_DAYS), 0) D,
                   NVL(SUM(CASE WHEN LVE_DATE_FR < TO_DATE(:p_fr, 'YYYY-MM-DD')
                                  OR (LVE_DATE_FR = TO_DATE(:p_fr2, 'YYYY-MM-DD') AND ID < :p_id2)
                                THEN TOTAL_DAYS ELSE 0 END), 0) E
            FROM EPT_BCS_EMP_LEAVES_TEMP
            WHERE EMP_CODE = :p_emp AND TRIM(LVE_CODE) = :p_type AND STATUS = 'T' AND ID <> :p_id
        ", [':p_emp' => $empCode, ':p_type' => $type, ':p_id' => $req['ID'], ':p_id2' => $req['ID'],
            ':p_fr' => $req['FR_ISO'], ':p_fr2' => $req['FR_ISO']]);
        $otherPending = (float)($pendingRow['D'] ?? 0);
        $earlierPending = (float)($pendingRow['E'] ?? 0);

        $checkBalance = !in_array($type, LR_NO_BALANCE_TYPES, true);
        $balance = $balanceRow ? (float)$balanceRow['BAL_DAYS'] : null;
        $availableNow = $balance === null ? null : $balance - $earlierPending;

        // Teammates (same manager) on approved leave / with a pending request on the dates.
        $team = [];
        $teamSize = 1;
        if ($req['REPORT_TO']) {
            $teamSize = (int)(singRec("
                SELECT COUNT(*) C FROM EPT_BCS_EMPLOYEE WHERE STATUS = 'A' AND TRIM(REPORT_TO) = :p_mgr
            ", [':p_mgr' => $req['REPORT_TO']])['C'] ?? 1);
            $team = multiRec("
                SELECT T.EMP_CODE, T.STATUS, TRIM(T.LVE_CODE) LVE_CODE,
                       TO_CHAR(T.LVE_DATE_FR, 'DD Mon') FR_TXT, TO_CHAR(T.LVE_DATE_TO, 'DD Mon') TO_TXT,
                       E.EMP_FNAME, E.EMP_LNAME
                FROM EPT_BCS_EMP_LEAVES_TEMP T
                INNER JOIN EPT_BCS_EMPLOYEE E ON E.EMP_CODE = T.EMP_CODE
                WHERE TRIM(E.REPORT_TO) = :p_mgr AND E.STATUS = 'A' AND T.EMP_CODE <> :p_emp
                  AND T.STATUS IN ('A', 'T')
                  AND T.LVE_DATE_FR <= TO_DATE(:p_to, 'YYYY-MM-DD')
                  AND T.LVE_DATE_TO >= TO_DATE(:p_fr, 'YYYY-MM-DD')
                ORDER BY T.LVE_DATE_FR
            ", [':p_mgr' => $req['REPORT_TO'], ':p_emp' => $empCode, ':p_fr' => $req['FR_ISO'], ':p_to' => $req['TO_ISO']]) ?: [];
        }
        $onLeave = array_values(array_filter($team, static fn($row) => $row['STATUS'] === 'A'));
        $pending = array_values(array_filter($team, static fn($row) => $row['STATUS'] === 'T'));
        $onLeaveCount = count(array_unique(array_column($onLeave, 'EMP_CODE')));

        $noticeDays = lrWorkingDaysBetween($req['APPLIED_ISO'], $req['FR_ISO'], $offDays);
        $retroactive = $req['APPLIED_ISO'] >= $req['FR_ISO'];
        $offInRange = count(array_filter(lrDays($req['FR_ISO'], $req['TO_ISO']), static fn($d) => !empty($offDays[$d])));

        $fmt = static fn($n) => rtrim(rtrim(number_format((float)$n, 1, '.', ''), '0'), '.');
        $exceptions = [];
        if ($checkBalance && ($availableNow === null || $availableNow < $days)) {
            $exceptions[] = [
                'type' => 'balance',
                'blocksBulk' => true,
                'text' => $availableNow === null
                    ? "Balance · no $type balance found"
                    : 'Balance · ' . $fmt($availableNow) . ' day' . ($availableNow == 1 ? '' : 's') . ' available, ' . $fmt($days) . ' requested',
            ];
        }
        if ($retroactive) {
            $exceptions[] = ['type' => 'retro', 'blocksBulk' => false, 'text' => 'Applied on ' . date('d M', strtotime($req['APPLIED_ISO'])) . ', on or after the leave date'];
        }
        if ($onLeaveCount > 0) {
            $exceptions[] = [
                'type' => 'coverage',
                'blocksBulk' => false,
                'text' => 'Coverage · ' . $onLeaveCount . ' teammate' . ($onLeaveCount === 1 ? '' : 's') . ' already on leave',
            ];
        }

        $item = [
            'id' => (string)$req['ID'],
            'empCode' => $empCode,
            'name' => lrName($req),
            'leaveCode' => $type,
            'leaveDesc' => ucwords(strtolower((string)($req['LVE_DESC'] ?? $type))),
            'fromIso' => $req['FR_ISO'],
            'toIso' => $req['TO_ISO'],
            'startOn' => $req['LVE_START_ON'],
            'endOn' => $req['LVE_END_ON'],
            'days' => $days,
            'reason' => (string)$req['REASON'],
            'appliedOn' => $req['APPLIED_ON'],
            'noticeDays' => $noticeDays,
            'retroactive' => $retroactive,
            'offDaysInRange' => $offInRange,
            'balance' => [
                'checked' => $checkBalance,
                'available' => $availableNow,
                'afterApproval' => $availableNow === null ? null : $availableNow - $days,
                'otherPending' => $otherPending,
                'earlierPending' => $earlierPending,
            ],
            'team' => [
                'size' => $teamSize,
                'onLeave' => $onLeaveCount,
                'pending' => count(array_unique(array_column($pending, 'EMP_CODE'))),
                // On duty if this request is approved: the team less this employee and those on leave.
                'availableIfApproved' => max(0, $teamSize - 1 - $onLeaveCount),
            ],
            'exceptions' => $exceptions,
        ];

        if ($detail) {
            $item['balances'] = lrBalances($empCode, $req['FR_ISO']);
            $item['history'] = lrHistory($empCode, $req['FR_ISO'], $historyDays, $offDays);
            $item['teamLeave'] = array_map(static fn($row) => [
                'name' => lrName($row),
                'status' => $row['STATUS'] === 'A' ? 'On leave' : 'Pending',
                'leaveCode' => $row['LVE_CODE'],
                'dates' => $row['FR_TXT'] === $row['TO_TXT'] ? $row['FR_TXT'] : $row['FR_TXT'] . ' – ' . $row['TO_TXT'],
            ], $team);
        }
        $result[] = $item;
    }
    return $result;
}

/** The employee's balances on a date: entitled, used, pending and available, per leave type. */
function lrBalances(string $empCode, string $onIso): array
{
    $rows = multiRec("
        SELECT TRIM(B.LVE_CODE) LVE_CODE, B.AVAIL_DAYS, B.CONS_DAYS, B.BAL_DAYS,
               (SELECT NVL(SUM(P.TOTAL_DAYS), 0) FROM EPT_BCS_EMP_LEAVES_TEMP P
                 WHERE P.EMP_CODE = B.EMP_CODE AND TRIM(P.LVE_CODE) = TRIM(B.LVE_CODE) AND P.STATUS = 'T') PENDING
        FROM EPT_BCS_LEAVE_BALANCE B
        WHERE B.EMP_CODE = :p_emp AND TO_DATE(:p_dt, 'YYYY-MM-DD') BETWEEN B.EFF_DATE AND B.UPTO_DATE + 1
        ORDER BY 1
    ", [':p_emp' => $empCode, ':p_dt' => $onIso]);
    return array_map(static fn($row) => [
        'type' => $row['LVE_CODE'],
        'entitled' => (float)$row['AVAIL_DAYS'],
        'used' => (float)$row['CONS_DAYS'],
        'pending' => (float)$row['PENDING'],
        'available' => (float)$row['BAL_DAYS'] - (float)$row['PENDING'],
    ], $rows ?: []);
}

/**
 * Leave taken in the $days before a date, with the notice given for each.
 * Read from the leave ledger (EPT_BCS_EMP_LEAVES, one row per day), the same as the
 * balances: so it also has the half days the system deducts for a late mark
 * (LVE_TYPE LT) and leave HR entered directly, which have no request in
 * EPT_BCS_EMP_LEAVES_TEMP. Days of one leave are joined back into one range when
 * only weekly offs / holidays lie between them.
 */
function lrHistory(string $empCode, string $beforeIso, int $days, array $offDays): array
{
    $rows = multiRec("
        SELECT TRIM(LVE_CODE) LVE_CODE, NO_DAYS, TRIM(LVE_TYPE) LVE_TYPE, REMARKS,
               TO_CHAR(LVE_DATE_FR, 'YYYY-MM-DD') FR_ISO, TO_CHAR(LVE_DATE_TO, 'YYYY-MM-DD') TO_ISO,
               TO_CHAR(NVL(APPL_DATE, CHG_ON), 'YYYY-MM-DD') APPLIED_ISO
        FROM EPT_BCS_EMP_LEAVES
        WHERE EMP_CODE = :p_emp AND STATUS = 'A'
          AND LVE_DATE_FR < TO_DATE(:p_dt, 'YYYY-MM-DD')
          AND LVE_DATE_FR >= TO_DATE(:p_dt2, 'YYYY-MM-DD') - :p_days
        ORDER BY LVE_DATE_FR, ID
    ", [':p_emp' => $empCode, ':p_dt' => $beforeIso, ':p_dt2' => $beforeIso, ':p_days' => $days]);

    // Join each day to the previous range of the same leave (same type, source, applied date
    // and remarks) when only off days lie between them.
    $groups = [];
    foreach ($rows ?: [] as $row) {
        $late = ($row['LVE_TYPE'] ?? '') === 'LT';
        $key = implode('|', [$row['LVE_CODE'], $late ? 'LT' : '', $row['APPLIED_ISO'], trim((string)$row['REMARKS'])]);
        $last = count($groups) - 1;
        if ($last >= 0 && !$late && $groups[$last]['key'] === $key
            && lrWorkingDaysBetween($groups[$last]['toIso'], $row['FR_ISO'], $offDays) === 0) {
            $groups[$last]['toIso'] = max($groups[$last]['toIso'], $row['TO_ISO']);
            $groups[$last]['days'] += (float)$row['NO_DAYS'];
            continue;
        }
        $groups[] = [
            'key' => $key, 'type' => $row['LVE_CODE'], 'days' => (float)$row['NO_DAYS'],
            'fromIso' => $row['FR_ISO'], 'toIso' => $row['TO_ISO'],
            'appliedIso' => $row['APPLIED_ISO'], 'lateMark' => $late,
        ];
    }

    // Latest first, as before.
    return array_map(static function ($g) use ($offDays) {
        if ($g['lateMark']) {
            $notice = 'Late mark (system)';
            $retro = false;
        } else {
            $retro = $g['appliedIso'] === null || $g['appliedIso'] >= $g['fromIso'];
            $n = $retro ? 0 : lrWorkingDaysBetween($g['appliedIso'], $g['fromIso'], $offDays);
            $notice = $retro ? 'Same day / after' : $n . ' working day' . ($n === 1 ? '' : 's');
        }
        return [
            'type' => $g['type'],
            'days' => round($g['days'], 2),
            'fromIso' => $g['fromIso'],
            'toIso' => $g['toIso'],
            'notice' => $notice,
            'retroactive' => $retro,
            'lateMark' => $g['lateMark'],
        ];
    }, array_reverse($groups));
}

/* -------------------------------------------------------------------------
 * Approve / reject one request (the steps lr_auth.php always ran).
 * Each runs inside the caller's startQry()/endQry(); every statement's result
 * is checked so one failed step rolls back the whole request.
 * ---------------------------------------------------------------------- */

/** Runs a statement; on failure marks the request failed. Returns executeQry's result. */
function lrExec(bool &$ok, string $sql, string $returnId = '', array $binds = [])
{
    global $qry_____result;
    $result = executeQry($sql, $returnId, '', $binds);
    if ($qry_____result == 1) $ok = false;
    return $result;
}

/* Personal e-mail of the employee who applied (EPT_HR_EMPLOYEE_INFO.COM_EMAIL). */
function lrRequesterEmail(array $leave): string
{
    $row = singRec("SELECT COM_EMAIL FROM EPT_HR_EMPLOYEE_INFO WHERE EMP_CODE = :emp_code", [':emp_code' => (string)$leave['EMP_CODE']]);
    return (string)($row['COM_EMAIL'] ?? '');
}

/** The first check that stops a bulk approval of this lrInsights() item, or null. */
function lrBulkBlock(array $item): ?array
{
    foreach ($item['exceptions'] as $exception) {
        if (!empty($exception['blocksBulk'])) return $exception;
    }
    return null;
}

/*
 * Mail to the employee that the leave was APPROVED / REJECTED (values HTML-escaped).
 * $remarks: the authorizer's reason, shown in the rejection mail.
 */
function lrMailDecision(bool &$ok, array $leave, string $decision, string $approverCode, string $chgBy, ?string $remarks = null): void
{
    global $qry_____result;
    $h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    $verb = $decision === 'APPROVED' ? 'approved' : 'rejected';

    $body = 'Hi ' . $h(ucwords(strtolower(getEmpInfoByCode($leave['EMP_CODE'])))) . '<br><br>'
        . $h(ucwords(strtolower(getEmpInfoByCode($approverCode)))) . ' has ' . $verb . ' your leave request, the details are as follows.<br><br>'
        . '<b>Leave from Date:</b> ' . $h($leave['LVE_DATE_FR']) . '<br>'
        . '<b>Leave to Date:</b> ' . $h($leave['LVE_DATE_TO']) . '<br>'
        . '<b>Total Days:</b> ' . $h($leave['TOTAL_DAYS']) . '<br>'
        . '<b>Leave Type:</b> ' . $h($leave['LVE_CODE']) . '<br>'
        . '<b>Reason:</b> ' . $h($leave['REASON']) . '<br>'
        . ($decision === 'REJECTED' ? '<b>Status:</b> <b>REJECTED</b><br>' : '')
        . ($decision === 'REJECTED' && trim((string)$remarks) !== ''
            ? '<b>Reason for Rejection:</b> ' . nl2br($h(trim((string)$remarks))) . '<br>' : '')
        . '<br>Regards,<br>Admin';

    queueEportalMail(
        ($decision === 'APPROVED' ? 'Leave APPROVED of ' : 'Leave Rejected of ') . getEmpInfoByCode($leave['EMP_CODE'])
            . ' from ' . $leave['LVE_DATE_FR'] . ' to ' . $leave['LVE_DATE_TO'],
        $body,
        lrRequesterEmail($leave),
        'attendance@sdlindia.com',
        'Leave',
        $chgBy
    );
    if ($qry_____result == 1) $ok = false;
}

/**
 * Header bell notification to the employee that the leave was approved or rejected,
 * with the approver's remarks.
 * The popup shows it in parts (parseLeaveDecision() in the frontend's notificationText.js):
 * keep the wording here and there the same.
 */
function lrNotifyDecision(bool &$ok, array $leave, bool $approved, string $approverCode, ?string $remarks): void
{
    $word = $approved ? 'approved' : 'rejected';
    // Plain text: singRec() HTML-escapes the values, undo that here.
    $plain = static fn($v) => trim(html_entity_decode((string)$v, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    $date = static function ($v) use ($plain) {
        $time = strtotime($plain($v));
        return $time ? date('d-M-Y', $time) : $plain($v);
    };
    $days = (float)$leave['TOTAL_DAYS'];

    $descr = 'Leave ' . $word . ': ' . $plain(getEmpInfoByCode($approverCode)) . ' has ' . $word . ' your '
        . $plain($leave['LVE_CODE']) . ' leave request from ' . $date($leave['LVE_DATE_FR']) . ' to ' . $date($leave['LVE_DATE_TO'])
        . ' (' . $days . ' day' . ($days > 1 ? 's' : '') . ').'
        // The leave stays 'N' (Pending from Admin) until Admin confirms it in EPP.
        . ($approved ? ' It is now pending from Admin.' : '')
        . (trim((string)$remarks) !== '' ? ($approved ? ' Remarks: ' : ' Reason for rejection: ') . trim((string)$remarks) : '');

    lrExec($ok, "
        INSERT INTO EPT_NOTIFICATION (ID, EMP_CODE, ASON_DATE, ATTN_TYPE, DESCR, VIEWED_ON)
        VALUES (NULL, :emp_code, SYSDATE, :attn_type, :descr, NULL)", '', [
        ':attn_type' => $approved ? 'LV_APPROVE' : 'LV_REJECT', // the column holds 10 characters
        ':emp_code' => trim((string)$leave['EMP_CODE']),
        ':descr'    => mb_strcut($descr, 0, 4000, 'UTF-8'),
    ]);
}

/**
 * Rejects a pending request and tells the employee why (mail and header notification).
 * $leave is its EPT_BCS_EMP_LEAVES_TEMP row.
 * Returns true when every step succeeded.
 */
function lrRejectRequest(array $leave, string $taskId, ?string $remarks, string $empCode): bool
{
    $ok = true;

    taskUpdate('C', $remarks, $taskId);
    lrExec($ok, "UPDATE EPT_BCS_EMP_LEAVES_TEMP SET STATUS = 'R' WHERE ID = :id", '', [':id' => (string)$leave['ID']]);

    lrMailDecision($ok, $leave, 'REJECTED', $empCode, $empCode, $remarks);
    lrNotifyDecision($ok, $leave, false, $empCode, $remarks);

    return $ok;
}

/**
 * The request's EPT_BCS_EMP_LEAVES_TEMP row, locked until the caller's endQry(), so
 * the HOD and an admin cannot decide the same request at the same time.
 * Empty when it does not exist.
 */
function lrLockRequest(string $requestId): array
{
    $row = singRec("SELECT * FROM EPT_BCS_EMP_LEAVES_TEMP WHERE ID = :id FOR UPDATE", [':id' => $requestId]);
    return $row ? plainRec($row) : [];
}

/**
 * Days per leave date: 1, or 0.5 on the first day of a leave starting in the middle of
 * the day and on the last day of one ending in the middle. When that does not add up to
 * the request's TOTAL_DAYS (older requests), the old split is used: full days, then a
 * half day at the end.
 */
function lrDaySplit(array $dates, array $leave): array
{
    $last = count($dates) - 1;
    $split = [];
    foreach ($dates as $i => $date) {
        $half = ($i === 0 && $leave['LVE_START_ON'] === 'M') || ($i === $last && $leave['LVE_END_ON'] === 'M');
        $split[] = $half ? 0.5 : 1.0;
    }
    $total = (float)$leave['TOTAL_DAYS'];
    if (abs(array_sum($split) - $total) < 0.001) return $split;

    $split = [];
    foreach ($dates as $date) {
        $no = $total > 0.5 ? 1.0 : 0.5;
        $total -= $no;
        $split[] = $no;
    }
    return $split;
}

/**
 * Approves a pending request: one EPT_bcs_emp_leaves row per day (stopping at a day
 * that already has leave), the balance updated, the task closed, the mail queued
 * and the employee told in the header notifications.
 * $approverCode is the HOD (or admin) approving; it is saved as the approver.
 * Returns true when every step succeeded.
 * Dates are bound as the same text the old SQL put in quotes, so Oracle converts them
 * exactly as before.
 */
function lrApproveRequest(array $leave, string $taskId, ?string $remarks, string $approverCode): bool
{
    $ok = true;

    $leaveEmpCode = trim((string)$leave['EMP_CODE']);
    $dateArr = getbtwn_twodate($leave['LVE_DATE_FR'], $leave['LVE_DATE_TO']);
    $daySplit = lrDaySplit($dateArr, $leave);
    $lvdate = null;
    $balanceKey = [
        ':emp_code' => trim((string)$leave['EMP_CODE']),
        ':lve_code' => trim((string)$leave['LVE_CODE']),
    ];

    foreach ($dateArr as $dayIndex => $lvdate) {
        $already_lv = singRec("SELECT ID FROM EPT_BCS_EMP_LEAVES WHERE LVE_DATE_FR = :lv_date AND LVE_DATE_TO = :lv_date AND EMP_CODE = :emp_code",
            [':lv_date' => $lvdate, ':emp_code' => $leaveEmpCode]);

        if (($already_lv['ID'] ?? '') == '') {
            $no_days = $daySplit[$dayIndex];

            $prd = singRec("SELECT CODE FROM EPT_BCS_PERIOD WHERE :lv_date BETWEEN FR_DATE AND TO_DATE", [':lv_date' => $lvdate]);

            lrExec($ok, "
                INSERT INTO EPT_BCS_EMP_LEAVES (EMP_CODE, LVE_DATE_FR, LVE_DATE_TO, LVE_CODE, EMP_CODE_APRV, APRV_DATE, LVE_TYPE, ENCH_AMT,
                    NO_DAYS, STATUS, STATUS_DATE, PRD_CODE, CHG_ON, CHG_BY, REMARKS, TRAN_ID_PAYR, NO_DAYS_ADV, APPL_DATE, AUTH_EMP,
                    AUTH_EMP_ALTERNATE, TRAN_ID, LEAVE_STARTS, LEAVE_ENDS, START_TIME, END_TIME)
                VALUES (:emp_code, :lv_date, :lv_date, :lve_code, :aprv_emp, SYSDATE, NULL, NULL,
                    :no_days, 'N', SYSDATE, :prd_code, SYSDATE, :aprv_emp, :reason, NULL, NULL, :appl_date, NULL,
                    NULL, :tran_id, :leave_starts, :leave_ends, NULL, NULL)
                RETURNING ID INTO :newId", 'newId', [
                ':emp_code'     => (string)$leave['EMP_CODE'],
                ':lv_date'      => $lvdate,
                ':lve_code'     => trim((string)$leave['LVE_CODE']),
                ':aprv_emp'     => $approverCode,
                ':no_days'      => (string)$no_days,
                ':prd_code'     => (string)($prd['CODE'] ?? ''),
                ':reason'       => (string)$leave['REASON'],
                ':appl_date'    => (string)$leave['CHG_ON'],
                ':tran_id'      => (string)$leave['ID'],
                ':leave_starts' => (string)$leave['LVE_START_ON'],
                ':leave_ends'   => (string)$leave['LVE_END_ON'],
            ]);

            lrExec($ok, "
                UPDATE EPT_BCS_LEAVE_BALANCE
                   SET CONS_DAYS = CONS_DAYS + :no_days,
                       BAL_DAYS = BAL_DAYS - :no_days
                 WHERE EMP_CODE = :emp_code AND LVE_CODE = :lve_code
                   AND :lv_date BETWEEN EFF_DATE AND UPTO_DATE + 1", '',
                $balanceKey + [':no_days' => (string)$no_days, ':lv_date' => $lvdate]);
        } else {
            // A day that already has leave: stop here (as before).
            break;
        }
    }

    lrExec($ok, "
        UPDATE EPT_BCS_LEAVE_BALANCE
           SET APPLY_COUNT = NVL(APPLY_COUNT, 0) + 1
         WHERE EMP_CODE = :emp_code AND LVE_CODE = :lve_code
           AND :lv_date BETWEEN EFF_DATE AND UPTO_DATE + 1", '',
        $balanceKey + [':lv_date' => (string)$lvdate]);

    taskUpdate('C', $remarks, $taskId);

    lrExec($ok, "UPDATE EPT_BCS_EMP_LEAVES_TEMP SET STATUS = 'A' WHERE ID = :id", '', [':id' => (string)$leave['ID']]);

    lrMailDecision($ok, $leave, 'APPROVED', $approverCode, (string)$leave['EMP_CODE']);
    lrNotifyDecision($ok, $leave, true, $approverCode, $remarks);

    return $ok;
}
