<?php
/*
 * Accounting entries and authorization log of one transaction.
 * Request:  ?series=TRAN_REF&refId=TRANSACTION_NO   (year = the chosen EPP year)
 * Response: {
 *   found, series, refId, date, periodCode,
 *   lines: [{ no, refSeries, accountCode, account, cctrCode, analCode, debit, credit, effDate, remarks }],
 *   totals: { debit, credit },
 *   log: [{ taskId, task, createdOn, createdBy, authOn, authBy, status, statusText, remarks }]
 *        one line per task raised for the transaction: its authorization (or rejection) is the
 *        first decision logged for it after it was raised; none yet = still open
 * }
 * As in the old page: entries from VW_GL_TRACE_ALL for the series, transaction no and
 * year (by TRAN_ID), with the account's full name, cost centre and analysis code; the date / period
 * from BCS_GL_TRACE; the authorization log from BCS_USER_TASKS + BCS_USER_TASKS_LOG for the transaction no.
 */

require_once __DIR__ . "/refIdCommon.php";

const REF_ID_TASK_STATUS = ['O' => 'Open', 'C' => 'Authorized', 'X' => 'Rejected'];

try {
    $series = trim((string)($_GET['series'] ?? ''));
    $refId = trim((string)($_GET['refId'] ?? ''));

    $errors = [];
    if ($series === '') $errors['series'] = "Please select the transaction series.";
    if ($refId === '') $errors['refId'] = "Please enter the transaction no.";
    elseif (mb_strlen($refId) > 10) $errors['refId'] = "Transaction no can be at most 10 characters.";
    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }

    $known = multiRec("SELECT 1 AS OK FROM BCS_TRAN_REF WHERE TRAN_REF = :p_ser", [':p_ser' => $series]);
    if (!$known) {
        apiResponse(false, "Please select a valid transaction series.", null, 400, ['series' => "Please select a valid transaction series."]);
    }

    $lines = multiRec(
        // A.*: the view's cost centre / analysis code columns are read when present (CCTR_CODE, ANAL_CODE).
        "SELECT A.*, TO_CHAR(A.EFF_DATE, 'DD-Mon-YYYY') AS EFF_DATE_TXT,
                NVL(TRIM(B.DESCR), B.SH_DESCR) AS ACCT_NAME
           FROM VW_GL_TRACE_ALL A
           JOIN BCS_ACCOUNTS B ON B.ACCT_CODE = A.ACCT_CODE
          WHERE A.REF_ID = :p_ref_id
            AND A.REF_SER = :p_ser
            AND A.ACCT_PRD = :p_prd
          ORDER BY A.TRAN_ID",
        [':p_ref_id' => $refId, ':p_ser' => $series, ':p_prd' => $eppContext['year']]
    );

    $head = multiRec(
        "SELECT TO_CHAR(MIN(TRAN_DATE), 'DD-Mon-YYYY') AS DT, MIN(PRD_CODE) AS PRD_CODE
           FROM BCS_GL_TRACE
          WHERE REF_ID = :p_ref_id AND REF_SER = :p_ser",
        [':p_ref_id' => $refId, ':p_ser' => $series]
    );

    // The decision of a task: the first non-open log row of its task id after it was raised.
    $dec = "FROM BCS_USER_TASKS_LOG B WHERE B.TRAN_CODE = A.TRAN_CODE AND B.TASK_ID = A.TASK_ID
              AND B.STATUS <> 'O' AND B.CHG_ON >= A.CREATED_ON";
    $log = multiRec(
        "SELECT A.TASK_ID, C.TASK_DESC,
                TO_CHAR(A.CREATED_ON, 'DD-Mon-YYYY HH:MI AM') AS CR_ON,
                GET_EMP_NAME(A.CREATED_BY) AS CR_BY,
                (SELECT TO_CHAR(MIN(B.CHG_ON), 'DD-Mon-YYYY HH:MI AM') $dec) AS AUTH_ON,
                (SELECT MAX(GET_EMP_NAME(B.CHG_BY)) KEEP (DENSE_RANK FIRST ORDER BY B.CHG_ON) $dec) AS AUTH_BY,
                (SELECT MAX(B.STATUS) KEEP (DENSE_RANK FIRST ORDER BY B.CHG_ON) $dec) AS AUTH_ST,
                (SELECT MAX(B.REMARKS) KEEP (DENSE_RANK FIRST ORDER BY B.CHG_ON) $dec) AS AUTH_REM
           FROM BCS_USER_TASKS A
           JOIN BCS_TASK_MASTER C ON C.ID = A.TASK_ID
          WHERE A.TRAN_CODE = :p_ref_id
          ORDER BY A.CREATED_ON, A.TASK_ID",
        [':p_ref_id' => $refId]
    );

    $debit = 0.0;
    $credit = 0.0;
    $outLines = [];
    foreach ($lines as $i => $r) {
        $dr = (float)($r['DR_AMT'] ?? 0);
        $cr = (float)($r['CR_AMT'] ?? 0);
        $debit += $dr;
        $credit += $cr;
        $outLines[] = [
            "no"          => $i + 1,
            "refSeries"   => (string)$r['REF_SER'],
            "accountCode" => (string)$r['ACCT_CODE'],
            "account"     => trim((string)($r['ACCT_NAME'] ?? '')),
            "cctrCode"    => trim((string)($r['CCTR_CODE'] ?? '')),
            "analCode"    => trim((string)($r['ANAL_CODE'] ?? '')),
            "debit"       => round($dr, 2),
            "credit"      => round($cr, 2),
            "effDate"     => $r['EFF_DATE_TXT'],
            "remarks"     => trim((string)($r['REMARKS'] ?? '')),
        ];
    }

    apiResponse(true, $outLines ? "Transaction loaded." : "No entries found for this transaction.", [
        "found"      => (bool)$outLines,
        "series"     => $series,
        "refId"      => $refId,
        "date"       => $head[0]['DT'] ?? ($lines[0]['EFF_DATE_TXT'] ?? null),
        "periodCode" => $head[0]['PRD_CODE'] ?? ($lines[0]['PRD_CODE'] ?? null),
        "lines"      => $outLines,
        "totals"     => ["debit" => round($debit, 2), "credit" => round($credit, 2)],
        "log"        => array_map(function ($t) {
            $st = trim((string)($t['AUTH_ST'] ?? '')) ?: 'O';
            return [
                "taskId"     => (string)$t['TASK_ID'],
                "task"       => $t['TASK_ID'] . ' - ' . trim((string)$t['TASK_DESC']),
                "createdOn"  => $t['CR_ON'],
                "createdBy"  => trim((string)($t['CR_BY'] ?? '')),
                "authOn"     => $t['AUTH_ON'],
                "authBy"     => trim((string)($t['AUTH_BY'] ?? '')),
                "status"     => $st,
                "statusText" => REF_ID_TASK_STATUS[$st] ?? $st,
                "remarks"    => trim((string)($t['AUTH_REM'] ?? '')),
            ];
        }, $log),
    ]);
} catch (Throwable $e) {
    error_log("getRefIdAcctInst: " . $e->getMessage());
    apiResponse(false, "Unable to load the transaction.", null, 500);
}
