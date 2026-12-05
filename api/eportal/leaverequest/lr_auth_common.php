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
 *   balance   - BAL_DAYS of the request's leave type, less the employee's other pending
 *               requests of that type, must cover the request (LWP has no balance);
 *   retro     - applied on or after the first leave day;
 *   coverage  - a teammate (same REPORT_TO) is on approved leave on any of the dates.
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
        $otherPending = (float)(singRec("
            SELECT NVL(SUM(TOTAL_DAYS), 0) D FROM EPT_BCS_EMP_LEAVES_TEMP
            WHERE EMP_CODE = :p_emp AND TRIM(LVE_CODE) = :p_type AND STATUS = 'T' AND ID <> :p_id
        ", [':p_emp' => $empCode, ':p_type' => $type, ':p_id' => $req['ID']])['D'] ?? 0);

        $checkBalance = !in_array($type, LR_NO_BALANCE_TYPES, true);
        $balance = $balanceRow ? (float)$balanceRow['BAL_DAYS'] : null;
        $availableNow = $balance === null ? null : $balance - $otherPending;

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
                'text' => $availableNow === null
                    ? "Balance · no $type balance found"
                    : 'Balance · ' . $fmt($availableNow) . ' day' . ($availableNow == 1 ? '' : 's') . ' available, ' . $fmt($days) . ' requested',
            ];
        }
        if ($retroactive) {
            $exceptions[] = ['type' => 'retro', 'text' => 'Applied on ' . date('d M', strtotime($req['APPLIED_ISO'])) . ', on or after the leave date'];
        }
        if ($onLeaveCount > 0) {
            $exceptions[] = [
                'type' => 'coverage',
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
            $item['history'] = lrHistory($empCode, $req['FR_ISO'], $historyDays, $offDays, (string)$req['ID']);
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

/** Approved leave in the $days before a date, with the notice given for each. */
function lrHistory(string $empCode, string $beforeIso, int $days, array $offDays, string $excludeId): array
{
    $rows = multiRec("
        SELECT TRIM(LVE_CODE) LVE_CODE, TOTAL_DAYS,
               TO_CHAR(LVE_DATE_FR, 'YYYY-MM-DD') FR_ISO, TO_CHAR(LVE_DATE_TO, 'YYYY-MM-DD') TO_ISO,
               TO_CHAR(CHG_ON, 'YYYY-MM-DD') APPLIED_ISO
        FROM EPT_BCS_EMP_LEAVES_TEMP
        WHERE EMP_CODE = :p_emp AND STATUS = 'A' AND ID <> :p_id
          AND LVE_DATE_FR < TO_DATE(:p_dt, 'YYYY-MM-DD')
          AND LVE_DATE_FR >= TO_DATE(:p_dt2, 'YYYY-MM-DD') - :p_days
        ORDER BY LVE_DATE_FR DESC
    ", [':p_emp' => $empCode, ':p_id' => $excludeId, ':p_dt' => $beforeIso, ':p_dt2' => $beforeIso, ':p_days' => $days]);
    return array_map(static function ($row) use ($offDays) {
        $notice = lrWorkingDaysBetween($row['APPLIED_ISO'], $row['FR_ISO'], $offDays);
        return [
            'type' => $row['LVE_CODE'],
            'days' => (float)$row['TOTAL_DAYS'],
            'fromIso' => $row['FR_ISO'],
            'toIso' => $row['TO_ISO'],
            'notice' => $row['APPLIED_ISO'] >= $row['FR_ISO'] ? 'Same day / after' : $notice . ' working day' . ($notice === 1 ? '' : 's'),
            'retroactive' => $row['APPLIED_ISO'] >= $row['FR_ISO'],
        ];
    }, $rows ?: []);
}

/* -------------------------------------------------------------------------
 * Approve / reject one request (the steps lr_auth.php always ran).
 * Each runs inside the caller's startQry()/endQry(); every statement's result
 * is checked so one failed step rolls back the whole request.
 * ---------------------------------------------------------------------- */

/** Runs a statement; on failure marks the request failed. Returns executeQry's result. */
function lrExec(bool &$ok, string $sql, string $returnId = '')
{
    global $qry_____result;
    $result = executeQry($sql, $returnId);
    if ($qry_____result == 1) $ok = false;
    return $result;
}

/**
 * Rejects a pending request. $leave is its EPT_BCS_EMP_LEAVES_TEMP row.
 * Returns true when every step succeeded.
 */
function lrRejectRequest(array $leave, string $taskId, ?string $remarks, string $empCode): bool
{
    $ok = true;
    $empmail_self = singRec("select com_email from ept_hr_employee_info where emp_code='" . $leave['EMP_CODE'] . "' ");

    taskUpdate('C', $remarks, $taskId);
    lrExec($ok, "update EPT_BCS_EMP_LEAVES_TEMP set status='R' where id='" . $leave['ID'] . "'");

    $mailBody = 'Hi ' . ucwords(strtolower(getEmpInfoByCode($leave['EMP_CODE']))) . ucwords(strtolower(getEmpInfoByCode($leave['ID']))) . '<br><br>' . ucwords(strtolower(getEmpInfoByCode($empCode))) . ' has rejected your leave request, the details are as follows.
        <br>
        <br>
            <b>  Leave from  Date:</b> ' . $leave['LVE_DATE_FR'] . '<br>
            <b>  Leave to Date: </b> ' . $leave['LVE_DATE_TO'] . ' <br>
            <b>  Total Days: </b> ' . $leave['TOTAL_DAYS'] . ' <br>
            <b>  Leave Type:</b> ' . $leave['LVE_CODE'] . ' <br>
            <b>  Reason:</b> ' . $leave['REASON'] . ' <br>
            <b>  Status:</b> <b>REJECTED</b> <br><br>
        <br> Regards,<br> Admin';

    $maild = lrExec($ok, "INSERT INTO EPT_bcs_mailbox_epp(ID,SUBJECT,MAIL_BODY,ATTACHMENT,STATUS,CHG_ON,CHG_BY,MAIL_DESCR) values(null,'Leave Rejected of " . getEmpInfoByCode($leave['EMP_CODE']) . " from  " . $leave['LVE_DATE_FR'] . " to " . $leave['LVE_DATE_TO'] . "', '" . trim($mailBody) . "',null,'N',SYSDATE,'" . $empCode . "','Leave') returning ID into :mid", 'mid');

    lrExec($ok, "INSERT INTO EPT_bcs_mailbox_epp_details(ID,MAIL_ID,EMAIL_TO,EMAIL_CC,EMAIL_BCC) values(null,'" . $maild . "', '" . strtolower($empmail_self['COM_EMAIL'] ?? '') . " ','attendance@sdlindia.com',null)");

    return $ok;
}

/**
 * Approves a pending request: one EPT_bcs_emp_leaves row per day (stopping at a day
 * that already has leave), the balance updated, the task closed and the mail queued.
 * $leaveEmpCode is the request's employee (what lr_auth.php received as EMP_CODE).
 * Returns true when every step succeeded.
 */
function lrApproveRequest(array $leave, string $taskId, ?string $remarks, string $leaveEmpCode): bool
{
    $ok = true;
    $empmail_self = singRec("select com_email from ept_hr_employee_info where emp_code='" . $leave['EMP_CODE'] . "' ");

    $consume_days = $leave['TOTAL_DAYS'];
    $dateArr = getbtwn_twodate($leave['LVE_DATE_FR'], $leave['LVE_DATE_TO']);
    $lvdate = null;

    foreach ($dateArr as $lvdate) {
        $already_lv = singRec("select ID from EPT_bcs_emp_leaves where LVE_DATE_FR='".$lvdate."' and LVE_DATE_TO='".$lvdate."' and emp_code='".$leaveEmpCode."' ");

        if (($already_lv['ID'] ?? '') == '') {
            $no_days = (($consume_days > 0.5) ? 1 : 0.5);
            $consume_days = $consume_days - $no_days;

            $prd = singRec("select CODE from EPT_BCS_PERIOD where '" . $lvdate . "' between FR_DATE and TO_DATE");

            lrExec($ok, "insert into EPT_bcs_emp_leaves(EMP_CODE,LVE_DATE_FR,LVE_DATE_TO,LVE_CODE, EMP_CODE_APRV,APRV_DATE,LVE_TYPE,ENCH_AMT,NO_DAYS,STATUS,STATUS_DATE, PRD_CODE,CHG_ON,CHG_BY,REMARKS,TRAN_ID_PAYR,NO_DAYS_ADV,APPL_DATE,AUTH_EMP, AUTH_EMP_ALTERNATE,TRAN_ID,LEAVE_STARTS,LEAVE_ENDS,START_TIME,END_TIME)
                values
                (
                '" . $leave['EMP_CODE'] . "',
                '" . $lvdate . "',
                '" . $lvdate . "',
                '" . trim($leave['LVE_CODE']) . "',
                '" . $leaveEmpCode . "',
                SYSDATE,
                null,
                null,
                '" . $no_days . "',
                'N',
                SYSDATE,
                '" . ($prd['CODE'] ?? '') . "',
                SYSDATE,
                '" . $leaveEmpCode . "',
                '" . $leave['REASON'] . "',
                null,
                null,
                '" . $leave['CHG_ON'] . "',
                null,
                null,
                '" . $leave['ID'] . "',
                '" . $leave['LVE_START_ON'] . "',
                '" . $leave['LVE_END_ON'] . "',
                null,
                null
                ) returning  ID into :newId ", 'newId');

            lrExec($ok, "update EPT_bcs_leave_balance set
						cons_days=cons_days+'" . $no_days . "',
						bal_days=bal_days-'" . $no_days . "'
						where emp_code='" . trim($leave['EMP_CODE']) . "'
						and lve_code='" . trim($leave['LVE_CODE']) . "'
						and '" . $lvdate . "' between eff_date and upto_date+1");
        } else {
            // A day that already has leave: stop here (as before).
            break;
        }
    }

    lrExec($ok, "update EPT_bcs_leave_balance set
								APPLY_COUNT=nvl(APPLY_COUNT,0)+1
								where emp_code='" . trim($leave['EMP_CODE']) . "'
								and lve_code='" . trim($leave['LVE_CODE']) . "'
								and '" . $lvdate . "' between eff_date and upto_date+1");

    taskUpdate('C', $remarks, $taskId);

    lrExec($ok, "update EPT_BCS_EMP_LEAVES_TEMP set status='A' where id='" . $leave['ID'] . "'");

    $mailBody = 'Hi ' . ucwords(strtolower(getEmpInfoByCode($leave['EMP_CODE']))) . ucwords(strtolower(getEmpInfoByCode($leave['ID']))) . '<br><br>' . ucwords(strtolower(getEmpInfoByCode($_SESSION['emp_code'] ?? ''))) . ' has approved your leave request, the details are as follows.
        <br>
            <br><br>
                <b>  Leave from  Date:</b> ' . $leave['LVE_DATE_FR'] . '<br>
                <b>  Leave to Date: </b> ' . $leave['LVE_DATE_TO'] . ' <br>
                <b>  Total Days: </b> ' . $leave['TOTAL_DAYS'] . ' <br>
                <b>  Leave Type:</b> ' . $leave['LVE_CODE'] . ' <br>
                <b>  Reason:</b> ' . $leave['REASON'] . ' <br>
            <br><br> Regards,<br> Admin';

    $maild = lrExec($ok, "INSERT INTO EPT_bcs_mailbox_epp(ID,SUBJECT,MAIL_BODY,ATTACHMENT,STATUS, CHG_ON,CHG_BY,MAIL_DESCR) values(null,'Leave APPROVED of " . getEmpInfoByCode($leave['EMP_CODE']) . " from " . $leave['LVE_DATE_FR'] . " to " . $leave['LVE_DATE_TO'] . "', '" . trim($mailBody) . "',null,'N',SYSDATE,'" . $leave['EMP_CODE'] . "','Leave') returning ID into :mid", 'mid');

    lrExec($ok, "INSERT INTO EPT_bcs_mailbox_epp_details(ID,MAIL_ID,EMAIL_TO,EMAIL_CC,EMAIL_BCC) values(null,'" . $maild . "', '" . strtolower($empmail_self['COM_EMAIL'] ?? '') . " ','attendance@sdlindia.com',null)");

    return $ok;
}
