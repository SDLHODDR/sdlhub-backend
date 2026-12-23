<?php
/*
 * Outdoor Duty Report (Reports > Outdoor Duty Report): shared by gp_report.php (list, details)
 * and gp_report_export.php (Excel). Who may open it and whose requests they see: gp_report_scope.php.
 *
 * One row per request (EPT_EMPLOYEE_GPASS) with its flow (EPT_USER_TASKS, TRAN_CODE = request ID):
 *   349 manager's approval, 22 employee's post meeting remarks, 21 approver's review ("Mark as Read").
 */

require_once __DIR__ . "/gp_head.php";
require_once __DIR__ . "/gp_report_scope.php";

/* Longest period one request may cover (days). */
const GP_REPORT_MAX_DAYS = 366;

/* Request status text; C was set by the old ePortal (closed) and is not in $statusMap. */
function gpReportStatusText(string $status): string
{
    global $statusMap;
    return $statusMap[$status] ?? ($status === 'C' ? 'Closed' : $status);
}

function gpReportStatusColor(string $status): string
{
    global $statusColorMap;
    return $statusColorMap[$status] ?? ($status === 'C' ? 'secondary' : 'secondary');
}

/* Ends the request unless the report is in the employee's menu profile. */
function gpReportRequireAccess(string $empCode): void
{
    if (!gpReportCanOpen($empCode)) {
        apiResponse(false, "You do not have access to the Outdoor Duty Report. Please contact HR.", null, 403);
    }
}

/* ISO date (YYYY-MM-DD) or ''. */
function gpReportDate($value): string
{
    $value = trim((string)$value);
    $d = DateTime::createFromFormat('!Y-m-d', $value);
    return ($d && $d->format('Y-m-d') === $value) ? $value : '';
}

/*
 * Validated filters: { from, to, empCode?, status?, outType? }.
 * Default: the last 30 days up to today (India time).
 */
function gpReportFilters(?array $input): array
{
    $input = $input ?? [];
    $today = new DateTime('now', new DateTimeZone('Asia/Kolkata'));
    $to = gpReportDate($input['to'] ?? '') ?: $today->format('Y-m-d');
    $from = gpReportDate($input['from'] ?? '') ?: (new DateTime($to))->modify('-29 days')->format('Y-m-d');

    if ($from > $to) {
        apiResponse(false, "The From date must be on or before the To date.", null, 400);
    }
    if ((new DateTime($from))->diff(new DateTime($to))->days >= GP_REPORT_MAX_DAYS) {
        apiResponse(false, "Please select at most one year.", null, 400);
    }

    $emp = trim((string)($input['empCode'] ?? ''));
    $status = trim((string)($input['status'] ?? ''));
    $outType = trim((string)($input['outType'] ?? ''));
    return [
        'from'    => $from,
        'to'      => $to,
        'empCode' => preg_match('/^[A-Za-z0-9]{1,10}$/', $emp) ? $emp : '',
        'status'  => preg_match('/^[A-Z]$/', $status) ? $status : '',
        'outType' => preg_match('/^[A-Za-z0-9]{1,2}$/', $outType) ? $outType : '',
    ];
}

/* Requests in the filters that the employee may see, newest duty date first. */
function gpReportRows(string $empCode, array $f): array
{
    [$with, $where] = gpReportScopeSql($empCode);
    $binds = [
        ':d_from' => $f['from'], ':d_to' => $f['to'],
        ':f_emp' => $f['empCode'] !== '' ? $f['empCode'] : null,
        ':f_status' => $f['status'] !== '' ? $f['status'] : null,
        ':f_type' => $f['outType'] !== '' ? $f['outType'] : null,
    ];
    if ($with !== '') {
        $binds[':me'] = $empCode;
    }
    $rows = multiRec(
        "{$with}
         SELECT G.ID, TO_CHAR(G.GPASS_DATE, 'YYYY-MM-DD') AS DUTY_DATE, G.EMP_CODE,
                TRIM(E.EMP_FNAME || ' ' || E.EMP_LNAME) AS EMP_NAME,
                G.OUT_TYPE, G.STATUS, G.REMARKS, G.POST_REMARKS, G.POST_REMARKS_DOC,
                TRIM(A.EMP_FNAME || ' ' || A.EMP_LNAME) AS AUTH_NAME,
                TO_CHAR(G.AUTH_ON, 'DD-Mon-YYYY HH24:MI') AS AUTH_ON,
                TO_CHAR(G.CHG_ON, 'DD-Mon-YYYY HH24:MI') AS CHG_ON,
                (SELECT TO_CHAR(MAX(R.AUTH_ON), 'DD-Mon-YYYY HH24:MI') FROM EPT_USER_TASKS R
                  WHERE R.TASK_ID = '21' AND R.TRAN_CODE = TO_CHAR(G.ID) AND R.STATUS = 'C') AS READ_ON,
                (SELECT COUNT(*) FROM EPT_USER_TASKS R
                  WHERE R.TASK_ID = '21' AND R.TRAN_CODE = TO_CHAR(G.ID) AND R.STATUS = 'O') AS REVIEW_OPEN,
                (SELECT COUNT(*) FROM EPT_USER_TASKS P
                  WHERE P.TASK_ID = '22' AND P.TRAN_CODE = TO_CHAR(G.ID)) AS POST_TASKS,
                (SELECT MAX(P.REMARKS) KEEP (DENSE_RANK LAST ORDER BY NVL(P.AUTH_ON, P.CHG_ON), P.ID)
                   FROM EPT_USER_TASKS P
                  WHERE P.TASK_ID = '349' AND P.TRAN_CODE = TO_CHAR(G.ID) AND P.STATUS = 'C'
                    AND P.REMARKS IS NOT NULL AND P.REMARKS NOT LIKE 'Closed: %' AND P.REMARKS NOT LIKE 'Withdrawn: %') AS AUTH_REMARKS
           FROM EPT_EMPLOYEE_GPASS G
           LEFT JOIN EPT_BCS_EMPLOYEE E ON E.EMP_CODE = G.EMP_CODE
           LEFT JOIN EPT_BCS_EMPLOYEE A ON A.EMP_CODE = G.AUTH_BY
          WHERE G.GPASS_DATE BETWEEN TO_DATE(:d_from, 'YYYY-MM-DD') AND TO_DATE(:d_to, 'YYYY-MM-DD')
            AND (:f_emp IS NULL OR G.EMP_CODE = :f_emp)
            AND (:f_status IS NULL OR G.STATUS = :f_status)
            AND (:f_type IS NULL OR G.OUT_TYPE = :f_type)
            AND {$where}
          ORDER BY G.GPASS_DATE DESC, EMP_NAME, G.ID DESC",
        $binds
    ) ?: [];
    return array_map('plainRec', $rows);
}

/* Number of files in POST_REMARKS_DOC (paths separated by "|", see gp_save.php). */
function gpReportFileCount(string $docs): int
{
    return count(array_filter(array_map('trim', explode('|', $docs))));
}

/*
 * Post meeting remarks state: submitted; due (asked for: a post remarks task (22) was raised,
 * the duty date has passed and none yet); waiting (asked for, duty still ahead); none (not asked
 * for: not approved, or approved before post meeting remarks existed).
 */
function gpReportPostState(array $r, string $today): string
{
    if (trim((string)$r['POST_REMARKS']) !== '') {
        return 'submitted';
    }
    if ($r['STATUS'] !== 'A' || (int)($r['POST_TASKS'] ?? 0) === 0) {
        return 'none';
    }
    return $r['DUTY_DATE'] < $today ? 'due' : 'waiting';
}

/* Review of the remarks by the approver: read, pending, none. */
function gpReportReviewState(array $r): string
{
    if (!empty($r['READ_ON'])) {
        return 'read';
    }
    return (int)$r['REVIEW_OPEN'] > 0 ? 'pending' : 'none';
}

/* One list row for the page. */
function gpReportRowOut(array $r, string $today): array
{
    $post = gpCleanHtml((string)$r['POST_REMARKS']);
    return [
        'id'           => (string)$r['ID'],
        'date'         => $r['DUTY_DATE'],
        'empCode'      => $r['EMP_CODE'],
        'empName'      => ucwords(strtolower($r['EMP_NAME'] ?: $r['EMP_CODE'])),
        'outType'      => $r['OUT_TYPE'],
        'outTypeText'  => masterDataLabel(MASTER_OUTDOOR_DUTY_TYPE, $r['OUT_TYPE']),
        'status'       => $r['STATUS'],
        'statusText'   => gpReportStatusText((string)$r['STATUS']),
        'statusColor'  => gpReportStatusColor((string)$r['STATUS']),
        'purpose'      => (string)$r['REMARKS'],
        'postState'    => gpReportPostState($r, $today),
        'postText'     => $post !== '' ? gpHtmlText($post) : '',
        'files'        => gpReportFileCount((string)$r['POST_REMARKS_DOC']),
        'reviewState'  => gpReportReviewState($r),
        'readOn'       => $r['READ_ON'] ?? '',
        'authBy'       => $r['AUTH_NAME'] ? ucwords(strtolower($r['AUTH_NAME'])) : '',
        'authOn'       => $r['AUTH_ON'] ?? '',
        'authRemarks'  => (string)($r['AUTH_REMARKS'] ?? ''),
        'createdOn'    => $r['CHG_ON'] ?? '',
    ];
}

/* Name of an employee code ('' when empty). */
function gpReportName($code): string
{
    $code = trim((string)$code);
    return $code === '' ? '' : getEmpInfoByCode($code);
}

/* Everything about one request, with every task of its flow (oldest first). */
function gpReportDetail(string $id, string $empCode): array
{
    if (!gpReportCanSee($id, $empCode)) {
        apiResponse(false, "Outdoor duty request not found.", null, 404);
    }
    $r = plainRec(singRec(
        "SELECT G.ID, TO_CHAR(G.GPASS_DATE, 'YYYY-MM-DD') AS DUTY_DATE, G.EMP_CODE, G.CHG_BY, G.OUT_TYPE, G.STATUS,
                G.REMARKS, G.POST_REMARKS, G.POST_REMARKS_DOC, G.AUTH_BY,
                TO_CHAR(G.AUTH_ON, 'DD-Mon-YYYY HH24:MI') AS AUTH_ON, TO_CHAR(G.CHG_ON, 'DD-Mon-YYYY HH24:MI') AS CHG_ON,
                (SELECT TO_CHAR(MAX(R.AUTH_ON), 'DD-Mon-YYYY HH24:MI') FROM EPT_USER_TASKS R
                  WHERE R.TASK_ID = '21' AND R.TRAN_CODE = TO_CHAR(G.ID) AND R.STATUS = 'C') AS READ_ON,
                (SELECT COUNT(*) FROM EPT_USER_TASKS R
                  WHERE R.TASK_ID = '21' AND R.TRAN_CODE = TO_CHAR(G.ID) AND R.STATUS = 'O') AS REVIEW_OPEN,
                (SELECT COUNT(*) FROM EPT_USER_TASKS P
                  WHERE P.TASK_ID = '22' AND P.TRAN_CODE = TO_CHAR(G.ID)) AS POST_TASKS
           FROM EPT_EMPLOYEE_GPASS G WHERE G.ID = :id",
        [':id' => $id]
    ));

    $taskNames = [
        GP_TASK_APPROVE      => 'Approval',
        GP_TASK_POST_REMARKS => 'Post meeting remarks',
        GP_TASK_REVIEW       => 'Review of the remarks',
    ];
    $tasks = array_map('plainRec', multiRec(
        "SELECT T.TASK_ID, T.STATUS, T.EMP_CODE_FOR, T.AUTH_BY, T.REMARKS,
                TO_CHAR(T.CREATED_ON, 'DD-Mon-YYYY HH24:MI') AS CREATED_ON,
                TO_CHAR(T.AUTH_ON, 'DD-Mon-YYYY HH24:MI') AS AUTH_ON
           FROM EPT_USER_TASKS T
          WHERE T.TRAN_CODE = :id AND T.TASK_ID IN ('349', '22', '21')
          ORDER BY T.CREATED_ON, T.ID",
        [':id' => $id]
    ) ?: []);

    $today = (new DateTime('now', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
    $authRemarks = '';
    foreach ($tasks as $t) {
        $rem = trim((string)$t['REMARKS']);
        if ($t['TASK_ID'] === GP_TASK_APPROVE && $t['STATUS'] === 'C' && $rem !== ''
            && strpos($rem, 'Closed: ') !== 0 && strpos($rem, 'Withdrawn: ') !== 0) {
            $authRemarks = $rem;   // the latest decision
        }
    }

    return [
        'id'          => (string)$r['ID'],
        'date'        => $r['DUTY_DATE'],
        'empName'     => gpReportName($r['EMP_CODE']),
        'enteredBy'   => $r['CHG_BY'] !== $r['EMP_CODE'] ? gpReportName($r['CHG_BY']) : '',
        'outTypeText' => masterDataLabel(MASTER_OUTDOOR_DUTY_TYPE, $r['OUT_TYPE']),
        'status'      => $r['STATUS'],
        'statusText'  => gpReportStatusText((string)$r['STATUS']),
        'statusColor' => gpReportStatusColor((string)$r['STATUS']),
        'purpose'     => (string)$r['REMARKS'],
        'createdOn'   => $r['CHG_ON'] ?? '',
        'authBy'      => gpReportName($r['AUTH_BY']),
        'authOn'      => $r['AUTH_ON'] ?? '',
        'authRemarks' => $authRemarks,
        'postState'   => gpReportPostState($r, $today),
        'postHtml'    => gpCleanHtml((string)$r['POST_REMARKS']),
        'postDocs'    => (string)$r['POST_REMARKS_DOC'],
        'reviewState' => gpReportReviewState($r),
        'readOn'      => $r['READ_ON'] ?? '',
        'history'     => array_map(fn($t) => [
            'task'      => $taskNames[$t['TASK_ID']] ?? $t['TASK_ID'],
            'taskId'    => $t['TASK_ID'],
            'open'      => $t['STATUS'] === 'O',
            'createdOn' => $t['CREATED_ON'] ?? '',
            'pendingWith' => gpReportName($t['EMP_CODE_FOR']),
            'doneBy'    => $t['STATUS'] === 'C' ? gpReportName($t['AUTH_BY'] ?: $t['EMP_CODE_FOR']) : '',
            'doneOn'    => $t['STATUS'] === 'C' ? ($t['AUTH_ON'] ?? '') : '',
            'remarks'   => trim((string)$t['REMARKS']),
        ], $tasks),
    ];
}
