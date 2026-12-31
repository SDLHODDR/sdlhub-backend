<?php
/*
 * Helpdesk (My Activities > Helpdesk, Maintenance > Helpdesk Setup): shared start-up and helpers.
 * Tables: ept_hd_desk, ept_hd_desk_member, ept_hd_ticket, ept_hd_ticket_log, ept_hd_ticket_doc
 * (sql/eportal/2026-12-23_helpdesk.sql).
 *
 * Who does what:
 *   raiser    any employee: raises tickets to a desk (a department that accepts tickets), sees their
 *             own tickets, comments, confirms a resolved ticket with a rating, reopens it, or cancels it.
 *   manager   ept_hd_desk.manager_code: sees every ticket of the desk; assigns, transfers, changes the
 *             priority, and can do whatever the assignee can.
 *   assignee  ept_hd_ticket.assigned_to: starts the work, asks the raiser for information, adds
 *             internal notes, resolves.
 *   admin     has Maintenance > Helpdesk Setup in their menu profile: sets up the desks, and sees and
 *             handles every ticket like a manager.
 *
 * Status: N New -> A Assigned -> P In progress <-> W Waiting for the raiser -> R Resolved -> C Closed
 *         (X Cancelled by the raiser). Resolved tickets close themselves after HD_AUTO_CLOSE_DAYS.
 */

require_once __DIR__ . "/../common/moduleHead.php";   // session, CSRF, $data, $empCode
require_once __DIR__ . "/../common/richText.php";     // gpCleanHtml, gpHtmlText
require_once __DIR__ . "/../../config/path.php";       // documentRootPath()
require_once __DIR__ . "/../../config/guest.php";      // guest users: name, email, department, holidays

const HD_SETUP_ROUTE = 'eportal/helpdesk-setup';   // EPT_SUBMENU.PROG_URL of the setup page

const HD_STATUS = [
    'N' => 'New',
    'A' => 'Assigned',
    'P' => 'In Progress',
    'W' => 'Waiting for Raiser',
    'R' => 'Resolved',
    'C' => 'Closed',
    'X' => 'Cancelled',
];
const HD_STATUS_COLOR = ['N' => 'info', 'A' => 'primary', 'P' => 'warning', 'W' => 'secondary', 'R' => 'success', 'C' => 'dark', 'X' => 'danger'];
const HD_OPEN = ['N', 'A', 'P', 'W'];

/* Hours to resolve, by priority (MASTER_HD_PRIORITY in masterData.php, fixed codes). */
const HD_DUE_HOURS = ['U' => 4, 'H' => 24, 'M' => 72, 'L' => 120];

const HD_AUTO_CLOSE_DAYS = 3;   // working days: a resolved ticket the raiser does not answer closes itself (hdAutoCloseAt)
const HD_OFF_DAY_TYPES = ['H', 'W', 'O'];   // EPT_BCS_HOLIDAYS: holiday, weekly off, optional holiday: not working days
const HD_TITLE_MAX = 200;
const HD_DESCR_MAX = 2000;      // visible characters (the column holds 4000 bytes of HTML)
const HD_REMARKS_MAX = 2000;
const HD_FEEDBACK_MAX = 500;

/* Attachments: DOCUMENT_ROOT/uploads/helpdesk/YYYY/MM, at most HD_DOC_MAX_FILES per request. */
const HD_DOC_DIR = 'uploads/helpdesk';
const HD_DOC_MAX_BYTES = 2 * 1024 * 1024;   // upload_max_filesize on the server
const HD_DOC_MAX_FILES = 5;
const HD_DOC_TYPES = [
    'pdf'  => ['application/pdf'],
    'doc'  => ['application/msword', 'application/vnd.ms-office', 'application/octet-stream'],
    'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip', 'application/octet-stream'],
    'xls'  => ['application/vnd.ms-excel', 'application/vnd.ms-office', 'application/octet-stream'],
    'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip', 'application/octet-stream'],
    'jpg'  => ['image/jpeg'],
    'jpeg' => ['image/jpeg'],
    'png'  => ['image/png'],
    'txt'  => ['text/plain'],
];

/* The employee's current department (latest posting in HRMS). */
const HD_CURRENT_POSTING = "O.EFFEC_FROM = (SELECT MAX(O2.EFFEC_FROM) FROM EPT_HR_EMP_OFFICE_DET O2
                                             WHERE O2.EMP_CODE = O.EMP_CODE AND O2.EFFEC_FROM <= SYSDATE)";

/* ---------------------------------------------------------------------------------------------- */

/** "HD000123" */
function hdNo($id): string
{
    return 'HD' . str_pad((string)(int)$id, 6, '0', STR_PAD_LEFT);
}

/** Name of an employee code, "Name" case, or a guest's "Name (Company)" ('' when empty). */
function hdName($code): string
{
    $code = trim((string)$code);
    if ($code === '' || $code === 'SYSTEM') {
        return $code === 'SYSTEM' ? 'System' : '';
    }
    static $cache = [];
    if (!isset($cache[$code])) {
        $cache[$code] = guestIsCode($code) ? guestName($code) : trim(getEmpInfoByCode($code));
    }
    return $cache[$code] ?: $code;
}

/** Whether the employee may set up the helpdesk (Maintenance > Helpdesk Setup in their menu profile). */
function hdIsAdmin(string $empCode): bool
{
    static $cache = [];
    if (!array_key_exists($empCode, $cache)) {
        $row = singRec(
            "SELECT 1 AS Y FROM DUAL
              WHERE EXISTS (SELECT 1
                              FROM EPT_PROFILE_MENU PM
                              JOIN EPT_EMP_PROFILE EP ON EP.PROFILE_ID = PM.PROFILE_ID
                              JOIN EPT_SUBMENU S ON S.ID = PM.SUB_MENU_ID
                             WHERE EP.EMP_CODE = :emp_code
                               AND LOWER(TRIM(S.PROG_URL)) = :route
                               AND S.STATUS = 'A')",
            [':emp_code' => $empCode, ':route' => HD_SETUP_ROUTE]
        );
        $cache[$empCode] = !empty($row['Y']);
    }
    return $cache[$empCode];
}

/** Desks the employee manages (ids). */
function hdManagedDesks(string $empCode): array
{
    $rows = multiRec("SELECT ID FROM EPT_HD_DESK WHERE MANAGER_CODE = :emp_code", [':emp_code' => $empCode]) ?: [];
    return array_map(fn($r) => (string)$r['ID'], $rows);
}

/** Active desks, for the Raise form and transfers: [{ value: deskId, label: department }]. */
function hdDeskOptions(): array
{
    $rows = multiRec(
        "SELECT K.ID, D.DEPT_DESC
           FROM EPT_HD_DESK K
           JOIN EPT_HR_DEPARTMENT D ON D.DEPT_ID = K.DEPT_ID
          WHERE K.STATUS = 'A'
          ORDER BY UPPER(D.DEPT_DESC)"
    ) ?: [];
    return array_map(fn($r) => ['value' => (string)$r['ID'], 'label' => html_entity_decode((string)$r['DEPT_DESC'], ENT_QUOTES)], $rows);
}

/** Current department id of an employee ('' when HRMS has none); a guest's is their sponsor's. */
function hdEmpDept(string $empCode): string
{
    if (guestIsCode($empCode)) {
        return (string)(guestRow($empCode)['SPONSOR_DEPT_ID'] ?? '');
    }
    $row = singRec(
        "SELECT MAX(O.DEPT_ID) AS DEPT_ID FROM EPT_HR_EMP_OFFICE_DET O WHERE O.EMP_CODE = :emp_code AND " . HD_CURRENT_POSTING,
        [':emp_code' => $empCode]
    );
    return (string)($row['DEPT_ID'] ?? '');
}

/**
 * People a desk can assign to: its manager, the active staff of its department, and its extra members
 * (guests too: an outside vendor added to the desk in Helpdesk Setup). [{ value: empCode, label: name }] by name.
 */
function hdAssignables(string $deskId): array
{
    $rows = multiRec(
        "SELECT E.EMP_CODE, TRIM(E.EMP_FNAME || ' ' || E.EMP_LNAME) AS EMP_NAME
           FROM EPT_BCS_EMPLOYEE E
          WHERE E.STATUS = 'A'
            AND (E.EMP_CODE = (SELECT K.MANAGER_CODE FROM EPT_HD_DESK K WHERE K.ID = :desk)
                 OR E.EMP_CODE IN (SELECT M.EMP_CODE FROM EPT_HD_DESK_MEMBER M WHERE M.DESK_ID = :desk)
                 OR E.EMP_CODE IN (SELECT O.EMP_CODE FROM EPT_HR_EMP_OFFICE_DET O
                                    WHERE O.DEPT_ID = (SELECT K.DEPT_ID FROM EPT_HD_DESK K WHERE K.ID = :desk)
                                      AND " . HD_CURRENT_POSTING . "))
          ORDER BY EMP_NAME",
        [':desk' => $deskId]
    ) ?: [];
    $out = array_map(fn($r) => [
        'value' => $r['EMP_CODE'],
        'label' => ucwords(strtolower(html_entity_decode((string)$r['EMP_NAME'], ENT_QUOTES))),
    ], $rows);

    $members = multiRec("SELECT EMP_CODE FROM EPT_HD_DESK_MEMBER WHERE DESK_ID = :desk", [':desk' => $deskId]) ?: [];
    foreach (guestActiveNames(array_column($members, 'EMP_CODE')) as $code => $name) {
        $out[] = ['value' => $code, 'label' => $name];
    }
    usort($out, fn($a, $b) => strcasecmp($a['label'], $b['label']));
    return $out;
}

/* ---------------------------------------------------------------------------------------------- */

/*
 * When a resolved ticket closes itself: HD_AUTO_CLOSE_DAYS working days after the day it was
 * resolved, at the same time of day. Working days follow the raiser's holiday calendar
 * (EPT_BCS_HOLIDAYS of their HOL_TBLNO): holidays, weekly offs and optional holidays are skipped.
 * E.g. resolved Friday 15:00, Saturday / Sunday off -> closes Wednesday 15:00.
 * $resolved "YYYY-MM-DD HH24:MI:SS" (database time); returns the same format.
 */
function hdAutoCloseAt(string $resolved, string $holGrp): string
{
    static $offDays = [];   // holiday group => ['YYYY-MM-DD' => true] from the earliest day asked
    $day = substr($resolved, 0, 10);
    $key = $holGrp . '|' . $day;
    if (!isset($offDays[$key])) {
        $rows = $holGrp === '' ? [] : (multiRec(
            "SELECT TO_CHAR(HOL_DATE, 'YYYY-MM-DD') AS D FROM EPT_BCS_HOLIDAYS
              WHERE HOL_GRP = :grp AND HOL_TYPE IN ('" . implode("', '", HD_OFF_DAY_TYPES) . "')
                AND HOL_DATE > TO_DATE(:d, 'YYYY-MM-DD') AND HOL_DATE <= TO_DATE(:d, 'YYYY-MM-DD') + 60",
            [':grp' => $holGrp, ':d' => $day]
        ) ?: []);
        $offDays[$key] = array_fill_keys(array_column($rows, 'D'), true);
    }
    $d = new DateTime($day);
    for ($left = HD_AUTO_CLOSE_DAYS, $guard = 0; $left > 0 && $guard < 60; $guard++) {
        $d->modify('+1 day');
        if (!isset($offDays[$key][$d->format('Y-m-d')])) {
            $left--;
        }
    }
    return $d->format('Y-m-d') . substr($resolved, 10);
}

/*
 * Resolved tickets the raiser did not confirm or reopen within HD_AUTO_CLOSE_DAYS working days
 * close themselves (hdAutoCloseAt). Run when the pages load (no scheduler needed); its own transaction.
 */
function hdAutoClose(): void
{
    $resolved = multiRec(
        "SELECT T.ID, T.RAISED_BY, TO_CHAR(T.RESOLVED_ON, 'YYYY-MM-DD HH24:MI:SS') AS RESOLVED_ISO, NVL(E.HOL_TBLNO, ' ') AS HOL_GRP,
                TO_CHAR(SYSDATE, 'YYYY-MM-DD HH24:MI:SS') AS NOW_ISO
           FROM EPT_HD_TICKET T
           LEFT JOIN EPT_BCS_EMPLOYEE E ON E.EMP_CODE = T.RAISED_BY
          WHERE T.STATUS = 'R' AND T.RESOLVED_ON < SYSDATE - " . HD_AUTO_CLOSE_DAYS
    ) ?: [];   // fewer than N calendar days can't be N working days
    $due = array_filter($resolved, fn($t) => $t['RESOLVED_ISO'] !== ''
        && hdAutoCloseAt($t['RESOLVED_ISO'], hdRaiserHolGrp($t['RAISED_BY'], $t['HOL_GRP'])) <= $t['NOW_ISO']);
    if (!$due) {
        return;
    }
    $days = HD_AUTO_CLOSE_DAYS;
    startQry();
    foreach ($due as $t) {
        $closed = executeQry(
            "UPDATE EPT_HD_TICKET SET STATUS = 'C', CLOSED_ON = SYSDATE, CLOSED_BY = 'SYSTEM', CHG_ON = SYSDATE, CHG_BY = 'SYSTEM'
              WHERE ID = :id AND STATUS = 'R'
             RETURNING ID INTO :rid", 'rid', '', [':id' => (string)$t['ID']]
        );
        if ($closed) {
            hdLog((string)$t['ID'], 'AUTOCLOSE', 'R', 'C', "Closed automatically: no reply from the raiser for {$days} working days after it was resolved.", false, 'SYSTEM');
        }
    }
    endQry();
}

/** The raiser's holiday group: $empGroup (from EPT_BCS_EMPLOYEE), or a guest raiser's sponsor's. */
function hdRaiserHolGrp($raisedBy, $empGroup): string
{
    $raisedBy = trim((string)$raisedBy);
    return guestIsCode($raisedBy) ? personHolidayGroup($raisedBy) : trim((string)$empGroup);
}

/** One history row. Returns its id. */
function hdLog(string $ticketId, string $action, ?string $from, ?string $to, string $remarks, bool $internal, string $by)
{
    return executeQry(
        "INSERT INTO EPT_HD_TICKET_LOG (ID, TICKET_ID, ACTION, FROM_STATUS, TO_STATUS, REMARKS, INTERNAL, CREATED_BY, CREATED_ON)
         VALUES (NULL, :tid, :action, :fr, :st, :remarks, :internal, :created_by, SYSDATE)
         RETURNING ID INTO :lid", 'lid', '', [
            ':tid' => $ticketId, ':action' => $action, ':fr' => $from, ':st' => $to,
            ':remarks' => $remarks !== '' ? mb_strcut($remarks, 0, 4000, 'UTF-8') : null,
            ':internal' => $internal ? 'Y' : 'N', ':created_by' => $by,
        ]
    );
}

/** The ticket row (plain text values) with its desk, or [] when unknown. */
function hdTicket(string $id): array
{
    if (!preg_match('/^\d{1,15}$/', $id)) {
        return [];
    }
    $row = singRec(
        "SELECT T.*, K.MANAGER_CODE, K.DEPT_ID AS DESK_DEPT, D.DEPT_DESC AS DESK_NAME,
                TO_CHAR(T.RAISED_ON, 'DD-Mon-YYYY HH24:MI') AS RAISED_TXT,
                TO_CHAR(T.DUE_ON, 'DD-Mon-YYYY HH24:MI') AS DUE_TXT,
                TO_CHAR(T.ASSIGNED_ON, 'DD-Mon-YYYY HH24:MI') AS ASSIGNED_TXT,
                TO_CHAR(T.RESOLVED_ON, 'DD-Mon-YYYY HH24:MI') AS RESOLVED_TXT,
                TO_CHAR(T.CLOSED_ON, 'DD-Mon-YYYY HH24:MI') AS CLOSED_TXT,
                TO_CHAR(T.RESOLVED_ON, 'YYYY-MM-DD HH24:MI:SS') AS RESOLVED_ISO,
                (SELECT E.HOL_TBLNO FROM EPT_BCS_EMPLOYEE E WHERE E.EMP_CODE = T.RAISED_BY) AS RAISER_HOL_GRP,
                CASE WHEN T.STATUS IN ('N', 'A', 'P', 'W') AND T.DUE_ON < SYSDATE THEN 'Y' ELSE 'N' END AS OVERDUE,
                (SELECT MAX(RD.DEPT_DESC) FROM EPT_HR_DEPARTMENT RD WHERE RD.DEPT_ID = T.RAISED_DEPT) AS RAISED_DEPT_NAME
           FROM EPT_HD_TICKET T
           JOIN EPT_HD_DESK K ON K.ID = T.DESK_ID
           JOIN EPT_HR_DEPARTMENT D ON D.DEPT_ID = K.DEPT_ID
          WHERE T.ID = :id",
        [':id' => $id]
    );
    if (!$row) {
        return [];
    }
    $row = plainRec($row);
    // When a resolved ticket will close itself (working days, hdAutoCloseAt): "DD-Mon-YYYY HH24:MI".
    $row['AUTO_CLOSE_TXT'] = $row['STATUS'] === 'R' && $row['RESOLVED_ISO'] !== ''
        ? date('d-M-Y H:i', strtotime(hdAutoCloseAt($row['RESOLVED_ISO'], hdRaiserHolGrp($row['RAISED_BY'], $row['RAISER_HOL_GRP']))))
        : '';
    return $row;
}

/** The employee's roles on a ticket: raiser, manager, assignee, admin. */
function hdRoles(array $t, string $empCode): array
{
    return [
        'raiser'   => trim((string)$t['RAISED_BY']) === $empCode,
        'manager'  => trim((string)$t['MANAGER_CODE']) === $empCode,
        'assignee' => trim((string)$t['ASSIGNED_TO']) === $empCode,
        'admin'    => hdIsAdmin($empCode),
    ];
}

/** Whether the employee works on the ticket's side (sees internal notes). */
function hdIsDesk(array $roles): bool
{
    return $roles['manager'] || $roles['assignee'] || $roles['admin'];
}

/** The ticket when the employee may see it; ends the request with 404 otherwise. */
function hdTicketFor(string $id, string $empCode): array
{
    $t = hdTicket($id);
    if (!$t) {
        apiResponse(false, "Ticket not found.", null, 404);
    }
    $roles = hdRoles($t, $empCode);
    if (!$roles['raiser'] && !hdIsDesk($roles)) {
        apiResponse(false, "Ticket not found.", null, 404);
    }
    $t['_roles'] = $roles;
    return $t;
}

/*
 * What the employee may do with the ticket now (the buttons in the popup).
 * The action endpoint checks the same list.
 */
function hdAllowedActions(array $t, array $roles): array
{
    $s = (string)$t['STATUS'];
    $open = in_array($s, HD_OPEN, true);
    $desk = hdIsDesk($roles);
    $boss = $roles['manager'] || $roles['admin'];
    $worker = $roles['assignee'] || $boss;
    $a = [];
    if ($open || $s === 'R') {
        $a[] = 'comment';
    }
    if ($desk && ($open || $s === 'R')) {
        $a[] = 'note';
    }
    if ($boss && $open) {
        $a[] = 'assign';
        $a[] = 'transfer';
        $a[] = 'priority';
    }
    // On a resolved ticket the manager can still hand it to someone else or another desk
    // (the raiser replied it is not solved, or the assignee says another person must take it):
    // that reopens it (ticketAction.php).
    if ($boss && $s === 'R') {
        $a[] = 'assign';
        $a[] = 'transfer';
    }
    if ($worker && $s === 'A' && trim((string)$t['ASSIGNED_TO']) !== '') {
        $a[] = 'start';
    }
    if ($worker && in_array($s, ['A', 'P'], true) && trim((string)$t['ASSIGNED_TO']) !== '') {
        $a[] = 'wait';
    }
    if ($worker && in_array($s, ['A', 'P', 'W'], true) && trim((string)$t['ASSIGNED_TO']) !== '') {
        $a[] = 'resolve';
    }
    if ($roles['raiser'] && $s === 'R') {
        $a[] = 'confirm';
        $a[] = 'reopen';
    }
    if ($roles['raiser'] && $open) {
        $a[] = 'cancel';
    }
    return $a;
}

/* ---------------------------------------------------------------------------------------------- */

/* Mail subject words per step (hdNotify's $event). */
const HD_MAIL_EVENTS = [
    'New', 'Assigned', 'In Progress', 'Information Needed', 'Reply', 'Internal Note', 'Resolved',
    'Closed', 'Reopened', 'Cancelled', 'Transferred', 'Priority Changed',
];

/** Official e-mail address of an employee ('' when none). */
function hdEmail(string $empCode): string
{
    if (guestIsCode($empCode)) {
        return trim((string)(guestRow($empCode)['EMAIL'] ?? ''));
    }
    $row = singRec("SELECT EMAIL_ID_OFF FROM EPT_BCS_EMPLOYEE WHERE EMP_CODE = :emp_code", [':emp_code' => $empCode]);
    return trim(html_entity_decode((string)($row['EMAIL_ID_OFF'] ?? ''), ENT_QUOTES));
}

/*
 * Bell notification and mail to each employee (not to $by). Call inside the caller's transaction.
 * $event: what happened, one of HD_MAIL_EVENTS, for the mail subject "HelpDesk HD000123 - Assigned"
 *         (the ticket's title is only in the body, so the subject shows the step at a glance).
 * $text:  one line, e.g. "Assigned to you by Asha Patil."
 */
function hdNotify(array $empCodes, string $by, array $t, string $event, string $text, string $extra = ''): void
{
    $empCodes = array_unique(array_filter(array_map(fn($c) => trim((string)$c), $empCodes), 'strlen'));
    $no = hdNo($t['ID']);
    $title = (string)$t['TITLE'];
    foreach ($empCodes as $code) {
        if ($code === $by || $code === 'SYSTEM') {
            continue;
        }
        executeQry(
            "INSERT INTO EPT_NOTIFICATION (ID, EMP_CODE, ASON_DATE, ATTN_TYPE, DESCR, VIEWED_ON)
             VALUES (NULL, :emp_code, SYSDATE, 'HELPDESK', :descr, NULL)", '', '',
            [':emp_code' => $code, ':descr' => dbNotificationText("Helpdesk {$no} ({$title}): {$text}")]
        );
        $e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
        $body = "<p>Dear " . $e(hdName($code)) . ",</p>"
            . "<p>Helpdesk ticket <b>{$no}</b> &ndash; " . $e($title) . "</p>"
            . "<p>" . $e($text) . "</p>"
            . ($extra !== '' ? "<p style=\"white-space:pre-line;border-left:3px solid #ff9f43;padding-left:8px\">" . $e($extra) . "</p>" : "")
            . "<p>Open SDL Hub &gt; ePortal &gt; My Activities &gt; Helpdesk to see the ticket.</p>"
            . "<p style=\"color:#888\">This is an automatic mail; please do not reply to it.</p>";
        queueEportalMail("HelpDesk {$no} - {$event}", $body, hdEmail($code), null, 'HELPDESK', $by);
    }
}

/* ---------------------------------------------------------------------------------------------- */

/**
 * Checks the uploaded files (field "documents[]"). Returns the list of $_FILES entries to store,
 * or ends the request with a message. Nothing is stored yet.
 */
function hdUploadedFiles(): array
{
    if (empty($_FILES['documents'])) {
        return [];
    }
    $f = $_FILES['documents'];
    $files = [];
    $count = is_array($f['name']) ? count($f['name']) : 1;
    for ($i = 0; $i < $count; $i++) {
        $one = is_array($f['name'])
            ? ['name' => $f['name'][$i], 'type' => $f['type'][$i], 'tmp_name' => $f['tmp_name'][$i], 'error' => $f['error'][$i], 'size' => $f['size'][$i]]
            : $f;
        if (($one['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            continue;
        }
        $files[] = $one;
    }
    if (count($files) > HD_DOC_MAX_FILES) {
        hdFail("At most " . HD_DOC_MAX_FILES . " files can be attached at a time.", 'documents');
    }
    $allowed = "Only PDF, Word, Excel, text, JPG and PNG files are allowed.";
    foreach ($files as $one) {
        $name = basename((string)$one['name']);
        if (in_array($one['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) || (int)$one['size'] > HD_DOC_MAX_BYTES) {
            hdFail("{$name}: a file can be at most 2 MB.", 'documents');
        }
        if ($one['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($one['tmp_name'])) {
            hdFail("{$name} could not be uploaded. Please try again.", 'documents');
        }
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($one['tmp_name']) ?: '';
        if (!isset(HD_DOC_TYPES[$ext]) || !in_array($mime, HD_DOC_TYPES[$ext], true)) {
            hdFail("{$name}: {$allowed}", 'documents');
        }
    }
    return $files;
}

/** Stores checked files and records them; returns the stored paths (to remove them if the save fails). */
function hdStoreFiles(array $files, string $ticketId, $logId, bool $internal, string $by): array
{
    $stored = [];
    if (!$files) {
        return $stored;
    }
    $relativeDir = HD_DOC_DIR . '/' . date('Y/m');
    $dir = documentRootPath($relativeDir);
    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
        throw new RuntimeException("Unable to create the folder " . $relativeDir);
    }
    foreach ($files as $one) {
        $name = mb_substr(basename((string)$one['name']), 0, 255);
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        // A random name: the uploaded name can't overwrite or reach other files.
        $path = $relativeDir . '/hd' . $ticketId . '_' . bin2hex(random_bytes(10)) . '.' . $ext;
        if (!move_uploaded_file($one['tmp_name'], documentRootPath($path))) {
            throw new RuntimeException("Unable to store the uploaded file.");
        }
        $stored[] = $path;
        executeQry(
            "INSERT INTO EPT_HD_TICKET_DOC (ID, TICKET_ID, LOG_ID, FILE_NAME, FILE_PATH, INTERNAL, STATUS, CREATED_BY, CREATED_ON)
             VALUES (NULL, :tid, :lid, :name, :path, :internal, 'A', :created_by, SYSDATE)", '', '',
            [':tid' => $ticketId, ':lid' => $logId ? (string)$logId : null, ':name' => $name, ':path' => $path,
             ':internal' => $internal ? 'Y' : 'N', ':created_by' => $by]
        );
    }
    return $stored;
}

/** Removes files stored by a request that then failed. */
function hdRemoveFiles(array $paths): void
{
    foreach ($paths as $p) {
        if (strpos($p, HD_DOC_DIR . '/') === 0 && strpos($p, '..') === false && is_file(documentRootPath($p))) {
            @unlink(documentRootPath($p));
        }
    }
}

/* ---------------------------------------------------------------------------------------------- */

/** 400 with one field error. */
function hdFail(string $message, string $field = '', int $code = 400): void
{
    apiResponse(false, $message, null, $code, $field !== '' ? [$field => $message] : []);
}

/** Plain text from the request, spaces tidied, at most $max characters (else a field error). */
function hdText($value, int $max, string $field, string $label, bool $required = false): string
{
    $text = trim(preg_replace("/[ \t]+/u", ' ', str_replace("\r", '', (string)$value)));
    if ($required && $text === '') {
        hdFail("Please enter the {$label}.", $field);
    }
    if (mb_strlen($text) > $max) {
        hdFail(ucfirst($label) . " can be at most {$max} characters.", $field);
    }
    return $text;
}

/** One list row for the pages. */
function hdRowOut(array $r): array
{
    $s = (string)$r['STATUS'];
    return [
        'id'           => (string)$r['ID'],
        'no'           => hdNo($r['ID']),
        'title'        => (string)$r['TITLE'],
        'desk'         => html_entity_decode((string)$r['DESK_NAME'], ENT_QUOTES),
        'deskId'       => (string)$r['DESK_ID'],
        'category'     => $r['CATEGORY'] ? masterDataLabel(MASTER_HD_CATEGORY, $r['CATEGORY']) : '',
        'priority'     => (string)$r['PRIORITY'],
        'priorityText' => masterDataLabel(MASTER_HD_PRIORITY, $r['PRIORITY']),
        'status'       => $s,
        'statusText'   => HD_STATUS[$s] ?? $s,
        'statusColor'  => HD_STATUS_COLOR[$s] ?? 'secondary',
        'raisedBy'     => hdName($r['RAISED_BY']),
        'raisedDept'   => hdPosting($r['RAISED_BY'])[0],
        'raisedDesig'  => hdPosting($r['RAISED_BY'])[1],
        'raisedOn'     => (string)$r['RAISED_TXT'],
        'raisedIso'    => (string)$r['RAISED_ISO'],
        'assignedTo'   => hdName($r['ASSIGNED_TO']),
        'isMineToWork' => false,
        'dueOn'        => (string)($r['DUE_TXT'] ?? ''),
        'overdue'      => ($r['OVERDUE'] ?? 'N') === 'Y',
        'updatedOn'    => (string)($r['CHG_TXT'] ?? ''),
        'updatedIso'   => (string)($r['CHG_ISO'] ?? ''), // for sorting: last change (raised, reply, note, status...)
        'rating'       => $r['RATING'] !== null && $r['RATING'] !== '' ? (int)$r['RATING'] : null,
    ];
}

/** An employee's current department and designation: [dept, designation] ('' when unknown). Cached. */
function hdPosting($code): array
{
    $code = trim((string)$code);
    static $cache = [];
    if ($code === '' || $code === 'SYSTEM') {
        return ['', ''];
    }
    if (!isset($cache[$code])) {
        $row = multiRec(
            "SELECT MAX(D.DEPT_DESC) AS DEPT, MAX(O.DESI_ID) AS DESI_ID
               FROM EPT_HR_EMP_OFFICE_DET O LEFT JOIN EPT_HR_DEPARTMENT D ON D.DEPT_ID = O.DEPT_ID
              WHERE O.EMP_CODE = :emp_code AND " . HD_CURRENT_POSTING,
            [':emp_code' => $code]
        )[0] ?? [];
        $desig = '';
        if (trim((string)($row['DESI_ID'] ?? '')) !== '') {
            // Separate, so a broken HR function can't hide the department.
            $desig = (string)(multiRec("SELECT HR_GET_DESIGN_NAME(:desi) AS DESIG FROM DUAL", [':desi' => $row['DESI_ID']])[0]['DESIG'] ?? '');
        }
        $cache[$code] = [
            trim(html_entity_decode((string)($row['DEPT'] ?? ''), ENT_QUOTES)),
            trim(html_entity_decode($desig, ENT_QUOTES)),
        ];
    }
    return $cache[$code];
}

/* Columns of a list row (alias T = ticket, K = desk, D = department). */
const HD_LIST_COLUMNS = "T.ID, T.TITLE, T.DESK_ID, T.CATEGORY, T.PRIORITY, T.STATUS, T.RAISED_BY, T.ASSIGNED_TO, T.RATING,
                         D.DEPT_DESC AS DESK_NAME,
                         TO_CHAR(T.RAISED_ON, 'DD-Mon-YYYY HH24:MI') AS RAISED_TXT,
                         TO_CHAR(T.RAISED_ON, 'YYYY-MM-DD') AS RAISED_ISO,
                         TO_CHAR(T.DUE_ON, 'DD-Mon-YYYY HH24:MI') AS DUE_TXT,
                         TO_CHAR(NVL(T.CHG_ON, T.RAISED_ON), 'DD-Mon-YYYY HH24:MI') AS CHG_TXT,
                         TO_CHAR(NVL(T.CHG_ON, T.RAISED_ON), 'YYYY-MM-DD HH24:MI:SS') AS CHG_ISO,
                         CASE WHEN T.STATUS IN ('N', 'A', 'P', 'W') AND T.DUE_ON < SYSDATE THEN 'Y' ELSE 'N' END AS OVERDUE";
