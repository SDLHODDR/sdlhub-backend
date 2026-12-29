<?php
/*
 * EPP > System > Masters > Report Scheduler (menu proc edit_rept_scheduler.php; old
 * rept_scheduler.php / rept_scheduler_sv.php).
 *
 * BCS_REPT_SCHEDULER: reports mailed on a schedule. The mail job (old
 * reports/rept_scheduler.php, every 5 minutes) picks active rows whose NEXT_RUN has come,
 * runs REPT_URL and mails the result, then moves NEXT_RUN on by REPT_TYPE:
 *   D = 1 day, W = 7 days, M = 1 month.
 * MAIL_TYPE: M = the report is attached as a PDF (named after ZULIP_TOPIC),
 *            P = a process: the URL's output is added to the mail body.
 * STATUS: A = active, N = not active.
 *
 * Differences from the old page, so the job works as set up:
 * - Type offers D / W / M only (the old page saved A / N for Daily / Weekly, which the job
 *   didn't know, so those rows never moved on).
 * - The time is part of NEXT_RUN (what the job reads); REPT_HH / REPT_MI keep a copy.
 * - The table has no ID trigger: a new row gets MAX(ID) + 1.
 * FILE_URL (a server folder the job copies the PDF to) is kept as it is: not editable here.
 *
 * Only users whose EPP profiles have the Report Scheduler screen may use these APIs.
 */

require_once __DIR__ . "/../common/eppHead.php";

const EPP_RS_TYPES = ['D' => 'Daily', 'W' => 'Weekly', 'M' => 'Monthly'];
const EPP_RS_MAIL_TYPES = ['M' => 'Report (PDF attached)', 'P' => 'Process (output in the mail body)'];
const EPP_RS_STATUSES = ['A' => 'Active', 'N' => 'Inactive'];

/* ---------- access ---------- */
$reptSchedulerAccess = multiRec(
    "SELECT 1 AS OK
       FROM BCS_USER_RIGHTS B
       JOIN BCS_PROFILE_MENU C ON C.PROFILE_ID = B.PROFILE_ID AND C.STATUS = 'A'
       JOIN BCS_SUBMENU F ON F.ID = C.SUB_MENU_ID AND F.STATUS = 'A'
      WHERE TRIM(B.USER_CODE) = :p_emp_code AND NVL(B.STATUS, 'A') = 'A'
        AND LOWER(TRIM(F.PROC)) LIKE 'edit_rept_scheduler.php%'
        AND ROWNUM = 1",
    [':p_emp_code' => $empCode]
);
if (empty($reptSchedulerAccess)) {
    apiResponse(false, "You don't have access to Report Scheduler.", null, 403);
}

/** [{value, label}] from a code => label map. */
function eppRsOptions(array $map): array
{
    return array_map(fn($v, $l) => ['value' => $v, 'label' => $l], array_keys($map), $map);
}

/** Character sizes of the text columns: [COLUMN_NAME => size]. */
function eppRsSizes(): array
{
    return array_map('intval', array_column(multiRec(
        "SELECT COLUMN_NAME, CHAR_LENGTH FROM ALL_TAB_COLUMNS
          WHERE TABLE_NAME = 'BCS_REPT_SCHEDULER'
            AND OWNER = SYS_CONTEXT('USERENV', 'CURRENT_SCHEMA')
            AND CHAR_LENGTH > 0"
    ), 'CHAR_LENGTH', 'COLUMN_NAME'));
}

/** Active sites, plus any site a schedule still uses: [{value, label}]. */
function eppRsSites(): array
{
    $rows = multiRec(
        "SELECT SITE_CODE, NVL(DESCR, SH_DESCR) AS NAME FROM BCS_SITE WHERE STATUS = 'A' ORDER BY SITE_CODE"
    );
    $sites = array_map(fn($r) => [
        'value' => trim((string)$r['SITE_CODE']),
        'label' => trim((string)$r['SITE_CODE']) . ($r['NAME'] ? ' - ' . trim((string)$r['NAME']) : ''),
    ], $rows ?: []);

    $known = array_column($sites, 'value');
    $used = multiRec("SELECT DISTINCT TRIM(SITE_CODE) AS SITE_CODE FROM BCS_REPT_SCHEDULER WHERE SITE_CODE IS NOT NULL");
    foreach ($used as $r) {
        $code = (string)$r['SITE_CODE'];
        if ($code !== '' && !in_array($code, $known, true)) {
            $sites[] = ['value' => $code, 'label' => $code . ' (inactive)'];
        }
    }
    return $sites;
}

/** The schedules for the picker: [{id, label, site, status, type}] by label. */
function eppRsList(): array
{
    $rows = multiRec(
        "SELECT ID, REPT_LABEL, SITE_CODE, STATUS, REPT_TYPE
           FROM BCS_REPT_SCHEDULER
          ORDER BY UPPER(REPT_LABEL), ID"
    );
    return array_map(fn($r) => [
        'id'     => (string)$r['ID'],
        'label'  => trim((string)$r['REPT_LABEL']),
        'site'   => trim((string)$r['SITE_CODE']),
        'status' => trim((string)$r['STATUS']),
        'type'   => trim((string)$r['REPT_TYPE']),
    ], $rows ?: []);
}

/** One schedule, as the form uses it; null when not found. */
function eppRsGet(string $id): ?array
{
    $rows = multiRec(
        "SELECT ID, SITE_CODE, REPT_LABEL, REPT_URL, REPT_TYPE, STATUS, MAIL_TYPE,
                MAIL_FROM, MAIL_FROM_NAME, MAIL_RCPNT, MAIL_CC, MAIL_SUB, MAIL_BODY,
                MAIL_BODY_URL, ZULIP_TOPIC, FILE_URL,
                TO_CHAR(NEXT_RUN, 'YYYY-MM-DD') AS NEXT_DATE, TO_CHAR(NEXT_RUN, 'HH24:MI') AS NEXT_TIME,
                TO_CHAR(NEXT_RUN, 'DD-Mon-YYYY HH24:MI') AS NEXT_RUN,
                TO_CHAR(START_RUN, 'DD-Mon-YYYY HH24:MI') AS START_RUN,
                TO_CHAR(LAST_RUN, 'DD-Mon-YYYY HH24:MI') AS LAST_RUN
           FROM BCS_REPT_SCHEDULER
          WHERE TO_CHAR(ID) = :p_id",
        [':p_id' => $id]
    );
    if (empty($rows)) {
        return null;
    }
    $r = $rows[0];
    $text = fn($col) => (string)($r[$col] ?? '');

    return [
        'id'          => $text('ID'),
        'site'        => trim($text('SITE_CODE')),
        'label'       => $text('REPT_LABEL'),
        'url'         => $text('REPT_URL'),
        'type'        => trim($text('REPT_TYPE')),
        'status'      => trim($text('STATUS')),
        'mailType'    => trim($text('MAIL_TYPE')) ?: 'M',
        'mailFrom'    => $text('MAIL_FROM'),
        'mailFromName' => $text('MAIL_FROM_NAME'),
        'recipients'  => $text('MAIL_RCPNT'),
        'cc'          => $text('MAIL_CC'),
        'subject'     => $text('MAIL_SUB'),
        'body'        => $text('MAIL_BODY'),
        'bodyUrl'     => $text('MAIL_BODY_URL'),
        'fileName'    => $text('ZULIP_TOPIC'),
        'fileUrl'     => $text('FILE_URL'),
        'nextDate'    => $text('NEXT_DATE'),
        'nextTime'    => $text('NEXT_TIME'),
        'nextRun'     => $text('NEXT_RUN'),
        'startRun'    => $text('START_RUN'),
        'lastRun'     => $text('LAST_RUN'),
    ];
}

/** Runs one bound INSERT / UPDATE without committing; returns the rows changed. Throws on failure. */
function eppRsExec(string $sql, array &$binds): int
{
    global $sql___func___con;

    $stmt = oci_parse($sql___func___con, $sql);
    if (!$stmt) {
        throw new RuntimeException(oci_error($sql___func___con)['message'] ?? 'Unable to prepare the query.');
    }
    foreach ($binds as $name => $value) {
        oci_bind_by_name($stmt, $name, $binds[$name]);
    }
    if (!oci_execute($stmt, OCI_NO_AUTO_COMMIT)) {
        $error = oci_error($stmt);
        oci_free_statement($stmt);
        throw new RuntimeException($error['message'] ?? 'Unable to save.');
    }
    $count = oci_num_rows($stmt);
    oci_free_statement($stmt);

    return $count;
}
