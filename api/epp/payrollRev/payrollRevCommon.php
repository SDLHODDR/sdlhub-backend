<?php
/*
 * EPP > Admin > Transaction > Payroll Voucher Reversal (old payroll_vouch_rev.php,
 * payroll_vouch_rev_sv.php).
 *
 * Pick a confirmed payroll voucher (BCS_PAYROLL_VOUCHER) of the last two months: its
 * P-VOUC accounting lines (BCS_GL_TRACE) and its task log are shown. "Send for
 * Authorization" (only while nothing has been paid against it: no BCS_PAY_IBCA_DET row and
 * no adjusted BCS_MISC_PAYABLES amount) raises the "misc_voucher_rev" task for 00575, as
 * before, and records the request in BCS_TRAN_CHANGE_REQUEST.
 *
 * Authorizing the task (tasks/decideEppTask.php) reverses the voucher as the old page did:
 * the GL lines, payables, payroll (or arrears) rows and the voucher amounts are set to 0,
 * the request is marked Authorized, and balance_correction is queued for the voucher's
 * period. Rejecting marks the request Rejected with the reason.
 *
 * The old list was fixed to vouchers of 31-Dec-2023 (a one-off); this uses its own
 * commented rule, the last two months.
 */

require_once __DIR__ . "/../item/itemCommon.php";

const EPP_PVR_PROC = 'payroll_vouch_rev';
const EPP_PVR_SCREEN = 'Payroll Voucher Reversal';
const EPP_PVR_TASK = 'misc_voucher_rev';
const EPP_PVR_AUTHORIZER = '00575';   // the old page sent every request to 00575
const EPP_PVR_REF_SER = 'P-VOUC';

/** Confirmed vouchers of the last two months: [{value, label}]. */
function eppPvrVouchers(): array
{
    return array_map(fn($r) => [
        'value' => trim((string)$r['TRAN_ID']),
        'label' => trim((string)$r['TRAN_ID']) . ' (' . trim((string)$r['NM']) . ' - ' . $r['DT'] . ')',
    ], multiRec(
        "SELECT TRAN_ID, GET_EMP_NAME(EMP_CODE) AS NM, TO_CHAR(TRAN_DATE, 'DD-Mon-YYYY') AS DT
           FROM BCS_PAYROLL_VOUCHER
          WHERE CONFIRMED = 'Y' AND TRAN_DATE >= ADD_MONTHS(TRUNC(SYSDATE), -2)
          ORDER BY TRAN_DATE DESC, TRAN_ID DESC"
    ) ?: []);
}

/** Whether something was paid / adjusted against the voucher: {paid, adjusted}. */
function eppPvrPaid(string $tranId): array
{
    $r = multiRec(
        "SELECT (SELECT COUNT(1) FROM BCS_PAY_IBCA_DET WHERE REF_NO = :p_id) AS CNT,
                (SELECT NVL(SUM(ADJ_AMT), 0) FROM BCS_MISC_PAYABLES WHERE REF_NO = :p_id) AS ADJ
           FROM DUAL",
        [':p_id' => $tranId]
    );
    return ['paid' => (int)($r[0]['CNT'] ?? 0) > 0, 'adjusted' => (float)($r[0]['ADJ'] ?? 0) != 0.0];
}

/** The open reversal task of the voucher (task ID) or ''. */
function eppPvrOpenTask(string $tranId): string
{
    $r = multiRec(
        "SELECT MAX(T.ID) AS ID FROM BCS_USER_TASKS T JOIN BCS_TASK_MASTER M ON M.ID = T.TASK_ID
          WHERE LOWER(TRIM(M.TASK_GRP)) = :p_grp AND T.TRAN_CODE = :p_id AND T.STATUS = 'O'",
        [':p_grp' => EPP_PVR_TASK, ':p_id' => mb_strtoupper($tranId)]
    );
    return (string)($r[0]['ID'] ?? '');
}

/**
 * A voucher as the page shows it, or null:
 * {tranId, date, period, lines: [{no, refSer, acct, descr, dr, cr}], totalDr, totalCr,
 *  log: [{on, by, for, status, remarks}], paid, adjusted, openTask, canSend}.
 */
function eppPvrRecord(string $tranId): ?array
{
    $head = multiRec(
        "SELECT V.TRAN_ID, TO_CHAR(V.TRAN_DATE, 'DD-Mon-YYYY') AS DT,
                (SELECT MAX(G.PRD_CODE) FROM BCS_GL_TRACE G WHERE G.REF_ID = V.TRAN_ID) AS PRD
           FROM BCS_PAYROLL_VOUCHER V WHERE V.TRAN_ID = :p_id",
        [':p_id' => $tranId]
    );
    if (empty($head)) {
        return null;
    }
    $lines = multiRec(
        "SELECT A.REF_SER, A.ACCT_CODE, B.SH_DESCR, A.DR_AMT, A.CR_AMT
           FROM BCS_GL_TRACE A JOIN BCS_ACCOUNTS B ON B.ACCT_CODE = A.ACCT_CODE
          WHERE A.REF_ID = :p_id AND A.REF_SER = :p_ser
          ORDER BY A.TRAN_ID",
        [':p_id' => $tranId, ':p_ser' => EPP_PVR_REF_SER]
    ) ?: [];
    $out = [];
    $dr = 0.0;
    $cr = 0.0;
    foreach ($lines as $i => $l) {
        $d = (float)($l['DR_AMT'] ?? 0);
        $c = (float)($l['CR_AMT'] ?? 0);
        $dr += $d;
        $cr += $c;
        $out[] = [
            'no' => $i + 1, 'refSer' => trim((string)$l['REF_SER']), 'acct' => trim((string)$l['ACCT_CODE']),
            'descr' => trim(html_entity_decode((string)$l['SH_DESCR'], ENT_QUOTES)), 'dr' => $d, 'cr' => $c,
        ];
    }
    $statuses = ['O' => 'Open', 'C' => 'Closed', 'X' => 'Rejected'];
    $log = array_map(fn($t) => [
        'on'      => (string)$t['DTTM'],
        'by'      => trim((string)($t['BY_NAME'] ?? '')),
        'for'     => trim((string)($t['FOR_NAME'] ?? '')),
        'status'  => $statuses[trim((string)$t['STATUS'])] ?? trim((string)$t['STATUS']),
        'remarks' => trim((string)($t['REMARKS'] ?? '')),
    ], multiRec(
        "SELECT TO_CHAR(CHG_ON, 'DD-Mon-YYYY HH:MI AM') AS DTTM, UTILITY_PROC.GET_SUNDRY_NAME('E', CHG_BY) AS BY_NAME,
                UTILITY_PROC.GET_SUNDRY_NAME('E', EMP_CODE_FOR) AS FOR_NAME, STATUS, REMARKS
           FROM BCS_USER_TASKS_LOG WHERE TRAN_CODE = :p_id ORDER BY ID",
        [':p_id' => mb_strtoupper($tranId)]
    ) ?: []);

    $paid = eppPvrPaid($tranId);
    $task = eppPvrOpenTask($tranId);

    return [
        'tranId'   => trim((string)$head[0]['TRAN_ID']),
        'date'     => (string)$head[0]['DT'],
        'period'   => trim((string)($head[0]['PRD'] ?? '')),
        'lines'    => $out,
        'totalDr'  => round($dr, 2),
        'totalCr'  => round($cr, 2),
        'log'      => $log,
        'paid'     => $paid['paid'],
        'adjusted' => $paid['adjusted'],
        'openTask' => $task,
        'canSend'  => !$paid['paid'] && !$paid['adjusted'] && $task === '',
    ];
}

/** Before a decision: authorizing needs the voucher still unpaid (the old page then did nothing). */
function eppPvrCheckDecide(string $tranId, string $decision): void
{
    if ($decision !== 'C') {
        return;
    }
    $paid = eppPvrPaid($tranId);
    if ($paid['paid'] || $paid['adjusted']) {
        apiResponse(false, "This voucher has been paid or adjusted since the request, so it can't be reversed. Please reject the request.", null, 409);
    }
}

/**
 * After the task is decided (inside the decide transaction): authorizing reverses the
 * voucher and queues balance_correction; both mark the change request.
 */
function eppPvrDecided(string $tranId, string $taskId, string $decision, string $remarks, string $empCode): void
{
    $by = mb_substr(mb_strtoupper($empCode), 0, 10);
    if ($decision === 'C') {
        $id = [':p_id' => $tranId];
        $pay = multiRec(
            "SELECT COUNT(1) AS CNT, REF_NO, TRAN_TYPE
               FROM BCS_PAYROLL_VOUCHER WHERE TRAN_ID = :p_id GROUP BY REF_NO, TRAN_TYPE",
            $id
        );
        $res = multiRec(
            "SELECT MAX(SITE_CODE) AS SITE_CODE, MAX(ACCT_PRD) AS ACCT_PRD, MAX(PRD_CODE) AS PRD_CODE FROM BCS_GL_TRACE WHERE REF_ID = :p_id",
            $id
        );

        $b = $id;
        eppTaskExec("UPDATE BCS_GL_TRACE SET DR_AMT = 0, CR_AMT = 0 WHERE REF_ID = :p_id", $b);
        $b = $id + [':p_by' => $by];
        eppTaskExec(
            "UPDATE BCS_MISC_PAYABLES_ADJ SET TOT_AMT = 0, ADJ_AMT = 0, NET_AMT = 0, CHG_ON = SYSDATE, CHG_BY = :p_by WHERE REF_NO_ADJ = :p_id",
            $b
        );
        $b = $id;
        eppTaskExec("UPDATE BCS_MISC_PAYABLES SET TOT_AMT = 0, ADJ_AMT = 0 WHERE REF_NO = :p_id", $b);

        // One payroll (PAY) or arrears (ARR) row behind the voucher: zeroed too.
        if (!empty($pay) && (int)$pay[0]['CNT'] === 1) {
            $ref = [':p_ref' => (string)$pay[0]['REF_NO']];
            $rb = $ref + [':p_by' => $by];
            $type = trim((string)$pay[0]['TRAN_TYPE']);
            if ($type === 'PAY') {
                $b = $ref;
                eppTaskExec("UPDATE BCS_PAYROLL_DET SET BASE_AMT = 0, SLAB_AMT = 0, RESULT_AMT = 0, CALC_AMT = 0, AMOUNT = 0 WHERE PROL_ID = :p_ref", $b);
                eppTaskExec(
                    "UPDATE BCS_PAYROLL SET WORK_DAYS = 0, PAID_DAYS = 0, BASIC_AMT = 0, ALLOW_AMT = 0, DEDN_AMT = 0, NET_AMT = 0,
                            LVES_TAKEN = 0, WOFF_DAYS = 0, ABS_DAYS = 0, HOLI_DAYS = 0, CHG_ON = SYSDATE, CHG_BY = :p_by
                      WHERE ID = :p_ref",
                    $rb
                );
            } elseif ($type === 'ARR') {
                $b = $ref;
                eppTaskExec(
                    "UPDATE BCS_PAYROLL_ARREARS_DET SET BASE_AMT = 0, SLAB_AMT = 0, RESULT_AMT = 0, CALC_AMT = 0, AMOUNT = 0,
                            PREV_AMT = 0, DIFF_AMT = 0, DIFF_BASE_AMT = 0, DIFF_SLAB_AMT = 0, DIFF_RESULT_AMT = 0
                      WHERE PARR_ID = :p_ref",
                    $b
                );
                eppTaskExec(
                    "UPDATE BCS_PAYROLL_ARREARS SET WORK_DAYS = 0, PAID_DAYS = 0, BASIC_AMT = 0, ALLOW_AMT = 0, DEDN_AMT = 0, NET_AMT = 0,
                            RBF_AMT = 0, RCF_AMT = 0, LVES_TAKEN = 0, WOFF_DAYS = 0, ABS_DAYS = 0, HOLI_DAYS = 0, PREV_NETAMT = 0,
                            DIFF_NETAMT = 0, PREV_ALLOWAMT = 0, DIFF_ALLOWAMT = 0, PREV_DEDNAMT = 0, DIFF_DEDNAMT = 0,
                            CHG_ON = SYSDATE, CHG_BY = :p_by
                      WHERE ID = :p_ref",
                    $rb
                );
            }
        }
        $b = $id;
        eppTaskExec("UPDATE BCS_PAYROLL_VOUCHER_DET SET AMOUNT = 0 WHERE TRAN_ID = :p_id", $b);
        $b = $id + [':p_by' => $by];
        eppTaskExec(
            "UPDATE BCS_PAYROLL_VOUCHER SET TOT_AMT = 0, TOT_AMT_BC = 0, CHG_DATE = SYSDATE, CHG_USER = :p_by WHERE TRAN_ID = :p_id",
            $b
        );

        $b = [':p_by' => $by, ':p_task' => $taskId];
        eppTaskExec(
            "UPDATE BCS_TRAN_CHANGE_REQUEST SET AUTH_ON = SYSDATE, AUTH_BY = :p_by, STATUS = 'A' WHERE TASK_ID = TO_NUMBER(:p_task)",
            $b
        );

        // balance_correction for the voucher's period, 20 seconds after the commit (as before).
        $acctPrd = (string)($res[0]['ACCT_PRD'] ?? '');
        $prd = (string)($res[0]['PRD_CODE'] ?? '');
        $site = (string)($res[0]['SITE_CODE'] ?? '');
        $safe = fn($v) => preg_match('/^[A-Za-z0-9_\-\/ ]{1,20}$/', $v) === 1;
        if ($safe($acctPrd) && $safe($prd) && $safe($site)) {
            $b = [':p_what' => "begin balance_correction('{$acctPrd}','{$prd}','{$site}'); commit; end;"];
            eppTaskExec("DECLARE jobno NUMBER; BEGIN DBMS_JOB.SUBMIT(jobno, :p_what, SYSDATE + (20 / 86400), NULL); END;", $b);
        } else {
            error_log("eppPvrDecided: balance_correction not queued for {$tranId} (period '{$acctPrd}' / '{$prd}' / '{$site}')");
        }
    } else {
        $b = [':p_by' => $by, ':p_rem' => mb_substr($remarks, 0, 500), ':p_task' => $taskId];
        eppTaskExec(
            "UPDATE BCS_TRAN_CHANGE_REQUEST SET AUTH_ON = SYSDATE, AUTH_BY = :p_by, AUTH_REMARK = :p_rem, STATUS = 'R'
              WHERE TASK_ID = TO_NUMBER(:p_task)",
            $b
        );
    }
}
