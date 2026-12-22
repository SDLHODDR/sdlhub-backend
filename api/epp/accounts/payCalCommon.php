<?php
/*
 * EPP > Accounts > Transaction Setup > Statutory Calendar (old pay_calendar.php /
 * pay_calendar_sv.php).
 *
 * BCS_PAY_CALENDAR: what falls due (title, site, type Information / Payment, category
 * BCS_PAY_CAL_GROUP, frequency, next due date, reminder days, the employee raising and the one
 * doing the task), with its viewers (BCS_PAY_CALENDAR_VIEWER). IDs from the tables' triggers.
 * A user sees the entries they raise, do, made, or view.
 *
 * The database job PROCESS_PAY_CALENDAR (daily) does the rest: from "reminder days" before the
 * due date it adds the due item (BCS_PAY_CAL_TASK, status O) and a "pay_cal" task for the
 * "task to" employee, then moves the due date on by the frequency (Once: entry made inactive).
 * The job needs the category, so it is required.
 *
 * The task opens this screen: the employee enters the reference date / no, amount, remarks and
 * a document, and closes it, or (Payment type) forwards it for payment: a "pay_cal_payment"
 * task, closed with the payment date and no.
 *
 * Changes to the old page:
 *   - a due item that is only closed gets status C (closed); one forwarded for payment, P
 *     (the old page set P for both), and C again once paid;
 *   - the payment's date is saved (the old page sent it under another name: it was lost);
 *   - Amount is required for the Payment type only;
 *   - an entry with due items isn't deleted (the old list hid the button; the delete didn't check);
 *     its viewers are deleted with it (the old delete failed on them);
 *   - Task Viewer is optional (the old form marked it required but didn't check it);
 *   - employees are shown by name only (the code is the login ID);
 *   - documents are kept under uploads/epp/statutory_calendar on this server.
 */

require_once __DIR__ . "/tranSetupCommon.php";
require_once __DIR__ . "/../common/eppUpload.php";

const EPP_PCAL_PROC = 'pay_calendar.php';
const EPP_PCAL_SCREEN = 'Statutory Calendar';
const EPP_PCAL_TASK = 'pay_cal';
const EPP_PCAL_PAY_TASK = 'pay_cal_payment';
const EPP_PCAL_TYPES = [['value' => 'I', 'label' => 'Information'], ['value' => 'P', 'label' => 'Payment']];
const EPP_PCAL_FREQS = [
    ['value' => 'O', 'label' => 'Once'], ['value' => 'D', 'label' => 'Daily'], ['value' => 'W', 'label' => 'Weekly'],
    ['value' => 'M', 'label' => 'Monthly'], ['value' => 'Q', 'label' => 'Quarterly'], ['value' => 'H', 'label' => 'Half Yearly'],
    ['value' => 'Y', 'label' => 'Yearly'], ['value' => 'P', 'label' => 'Periodically'],
];
const EPP_PCAL_ITEM_STATUS = ['O' => 'Open', 'P' => 'Forwarded for Payment', 'C' => 'Closed'];
const EPP_PCAL_TABLES = ['BCS_PAY_CALENDAR', 'BCS_PAY_CAL_TASK'];

/** Access by the screen, or by either task type; 'edit' (screen) or 'view' (task only). */
function eppPcalAccess(string $empCode): string
{
    $menu = multiRec(
        "SELECT 1 AS OK FROM BCS_USER_RIGHTS B
           JOIN BCS_PROFILE_MENU C ON C.PROFILE_ID = B.PROFILE_ID AND C.STATUS = 'A'
           JOIN BCS_SUBMENU F ON F.ID = C.SUB_MENU_ID AND F.STATUS = 'A'
          WHERE TRIM(B.USER_CODE) = :p_emp AND NVL(B.STATUS, 'A') = 'A' AND LOWER(TRIM(F.PROC)) LIKE :p_proc AND ROWNUM = 1",
        [':p_emp' => $empCode, ':p_proc' => EPP_PCAL_PROC . '%']
    );
    if ($menu) {
        return 'edit';
    }
    foreach ([EPP_PCAL_TASK, EPP_PCAL_PAY_TASK] as $group) {
        $master = eppTaskMaster($group);
        if ($master && eppTaskHasProfile((string)$master['ID'], $empCode)) {
            return 'view';
        }
    }
    apiResponse(false, "You don't have access to " . EPP_PCAL_SCREEN . ".", null, 403);
}

function eppPcalSizes(): array
{
    static $sizes = null;
    return $sizes ??= eppAcSizes(EPP_PCAL_TABLES);
}

/** SQL condition: the entry (alias P) is the user's (:p_me). */
const EPP_PCAL_MINE = "(TRIM(P.TASK_FROM_EMP) = :p_me OR TRIM(P.TASK_TO_EMP) = :p_me OR UPPER(TRIM(P.CHG_BY)) = :p_me
                        OR P.ID IN (SELECT V.REF_ID FROM BCS_PAY_CALENDAR_VIEWER V WHERE TRIM(V.EMP_CODE) = :p_me))";

/** The user's entries: [{id, site, type, title, descr, freq, due, reminder, status, group, items}]. */
function eppPcalList(string $empCode): array
{
    return array_map(fn($r) => [
        'id'       => (string)$r['ID'],
        'site'     => trim((string)$r['SITE_CODE']),
        'type'     => trim((string)($r['TASK_TYPE'] ?? '')),
        'title'    => trim((string)$r['TITLE']),
        'descr'    => trim((string)$r['DESCR']),
        'freq'     => trim((string)$r['FREQ']),
        'due'      => (string)$r['DUE'],
        'reminder' => (string)$r['REMINDER'],
        'status'   => trim((string)($r['STATUS'] ?? '')),
        'group'    => trim((string)($r['GROUP_DESC'] ?? '')),
        'items'    => (int)$r['ITEMS'],
    ], multiRec(
        "SELECT P.ID, P.SITE_CODE, P.TASK_TYPE, P.TITLE, P.DESCR, P.FREQ, TO_CHAR(P.DUE_DT, 'YYYY-MM-DD') AS DUE, P.REMINDER,
                P.STATUS, G.GROUP_DESC, (SELECT COUNT(*) FROM BCS_PAY_CAL_TASK T WHERE T.CAL_ID = P.ID) AS ITEMS
           FROM BCS_PAY_CALENDAR P LEFT JOIN BCS_PAY_CAL_GROUP G ON G.GROUP_ID = P.GROUP_ID
          WHERE " . EPP_PCAL_MINE . "
          ORDER BY P.SITE_CODE, G.GROUP_DESC, P.TASK_TYPE, P.ID DESC",
        [':p_me' => mb_strtoupper($empCode)]
    ) ?: []);
}

/** One of the user's entries with its viewers, or null. */
function eppPcalEntry(string $id, string $empCode): ?array
{
    if (!ctype_digit($id)) {
        return null;
    }
    $r = multiRec(
        "SELECT P.ID, P.SITE_CODE, P.TITLE, P.DESCR, P.FREQ, P.PRD_MNTH, TO_CHAR(P.DUE_DT, 'YYYY-MM-DD') AS DUE, P.REMINDER,
                P.STATUS, P.TASK_FROM_EMP, P.TASK_TO_EMP, P.TASK_TYPE, P.GROUP_ID
           FROM BCS_PAY_CALENDAR P WHERE P.ID = TO_NUMBER(:p_id) AND " . EPP_PCAL_MINE,
        [':p_id' => $id, ':p_me' => mb_strtoupper($empCode)]
    )[0] ?? null;
    if (!$r) {
        return null;
    }
    return [
        'id'     => (string)$r['ID'],
        'items'  => (int)(multiRec("SELECT COUNT(*) AS N FROM BCS_PAY_CAL_TASK WHERE CAL_ID = TO_NUMBER(:p_id)", [':p_id' => $id])[0]['N'] ?? 0),
        'values' => [
            'TITLE'         => trim((string)$r['TITLE']),
            'SITE_CODE'     => trim((string)$r['SITE_CODE']),
            'DESCR'         => trim((string)$r['DESCR']),
            'TASK_TYPE'     => trim((string)($r['TASK_TYPE'] ?? '')),
            'GROUP_ID'      => trim((string)($r['GROUP_ID'] ?? '')),
            'FREQ'          => trim((string)$r['FREQ']),
            'PRD_MNTH'      => trim((string)($r['PRD_MNTH'] ?? '')),
            'DUE_DT'        => (string)$r['DUE'],
            'REMINDER'      => trim((string)$r['REMINDER']),
            'TASK_FROM_EMP' => trim((string)($r['TASK_FROM_EMP'] ?? '')),
            'TASK_TO_EMP'   => trim((string)($r['TASK_TO_EMP'] ?? '')),
            'STATUS'        => trim((string)($r['STATUS'] ?? '')),
            'VIEWERS'       => array_map(fn($v) => trim((string)$v['EMP_CODE']), multiRec(
                "SELECT EMP_CODE FROM BCS_PAY_CALENDAR_VIEWER WHERE REF_ID = TO_NUMBER(:p_id) ORDER BY ID",
                [':p_id' => $id]
            ) ?: []),
        ],
    ];
}

/** The form's lists (employees: active, and those $keep names). */
function eppPcalOptions(string $fin, array $keep = []): array
{
    return [
        'sites'     => eppTsCompanySites($fin),
        'types'     => EPP_PCAL_TYPES,
        'groups'    => array_map(fn($r) => ['value' => (string)$r['V'], 'label' => trim((string)$r['D'])], multiRec(
            "SELECT GROUP_ID AS V, GROUP_DESC AS D FROM BCS_PAY_CAL_GROUP ORDER BY GROUP_DESC"
        ) ?: []),
        'freqs'     => EPP_PCAL_FREQS,
        'employees' => eppTsEmployees($keep),
        'statuses'  => EPP_TS_STATUSES,
    ];
}

/** An entry's due items (its payment log): [{id, due, refNo, refDate, amount, remarks, payNo, payDate, status, hasDoc}]. */
function eppPcalItems(string $calId): array
{
    return array_map('eppPcalItemRow', multiRec(
        "SELECT ID, CAL_ID, TITLE, DESCR, TO_CHAR(DUE_DT, 'YYYY-MM-DD') AS DUE, REF_NO, TO_CHAR(REF_DATE, 'YYYY-MM-DD') AS REF_DT,
                AMOUNT, REMARKS, TRAN_ID, TO_CHAR(TRAN_DATE, 'YYYY-MM-DD') AS TRAN_DT, STATUS, DOC_URL
           FROM BCS_PAY_CAL_TASK WHERE CAL_ID = TO_NUMBER(:p_id) ORDER BY DUE_DT DESC, ID DESC",
        [':p_id' => $calId]
    ) ?: []);
}

function eppPcalItemRow(array $r): array
{
    $status = trim((string)($r['STATUS'] ?? ''));
    return [
        'id'         => (string)$r['ID'],
        'calId'      => (string)$r['CAL_ID'],
        'title'      => trim((string)($r['TITLE'] ?? '')),
        'descr'      => trim((string)($r['DESCR'] ?? '')),
        'due'        => (string)($r['DUE'] ?? ''),
        'refNo'      => trim((string)($r['REF_NO'] ?? '')),
        'refDate'    => (string)($r['REF_DT'] ?? ''),
        'amount'     => eppPcalNum($r['AMOUNT'] ?? ''),
        'remarks'    => trim((string)($r['REMARKS'] ?? '')),
        'payNo'      => trim((string)($r['TRAN_ID'] ?? '')),
        'payDate'    => (string)($r['TRAN_DT'] ?? ''),
        'status'     => $status,
        'statusText' => EPP_PCAL_ITEM_STATUS[$status] ?? $status,
        'hasDoc'     => trim((string)($r['DOC_URL'] ?? '')) !== '',
    ];
}

/** A number from Oracle as text ("0.5", not ".5"). */
function eppPcalNum($n): string
{
    $s = trim((string)$n);
    if ($s === '') {
        return '';
    }
    if ($s[0] === '.') {
        return '0' . $s;
    }
    return strpos($s, '-.') === 0 ? '-0' . substr($s, 1) : $s;
}

/**
 * A Statutory Calendar task for this user: the task, its due item and entry; stops when it isn't
 * one, or the user may not see it.
 */
function eppPcalTask(string $taskId, string $empCode): array
{
    $task = eppTaskLoad($taskId, $empCode);
    if (!$task || !in_array($task['group'], [EPP_PCAL_TASK, EPP_PCAL_PAY_TASK], true)) {
        apiResponse(false, "This task doesn't exist.", null, 404);
    }
    $me = mb_strtoupper($empCode);
    $for = mb_strtoupper(trim((string)(multiRec("SELECT EMP_CODE_FOR FROM BCS_USER_TASKS WHERE ID = TO_NUMBER(:p_id)", [':p_id' => $taskId])[0]['EMP_CODE_FOR'] ?? '')));
    if (!$task['canDecide'] && $for !== $me && mb_strtoupper($task['createdBy']) !== $me && !eppTaskHasProfile($task['taskTypeId'], $empCode)) {
        apiResponse(false, "This task isn't yours to see.", null, 403);
    }
    $item = ctype_digit($task['tranCode']) ? (multiRec(
        "SELECT ID, CAL_ID, TITLE, DESCR, TO_CHAR(DUE_DT, 'YYYY-MM-DD') AS DUE, REF_NO, TO_CHAR(REF_DATE, 'YYYY-MM-DD') AS REF_DT,
                AMOUNT, REMARKS, TRAN_ID, TO_CHAR(TRAN_DATE, 'YYYY-MM-DD') AS TRAN_DT, STATUS, DOC_URL
           FROM BCS_PAY_CAL_TASK WHERE ID = TO_NUMBER(:p_id)",
        [':p_id' => $task['tranCode']]
    )[0] ?? null) : null;
    if (!$item) {
        apiResponse(false, "The due item of this task no longer exists.", null, 404);
    }
    $cal = multiRec(
        "SELECT P.ID, P.SITE_CODE, P.TITLE, P.DESCR, P.FREQ, P.TASK_TYPE, G.GROUP_DESC
           FROM BCS_PAY_CALENDAR P LEFT JOIN BCS_PAY_CAL_GROUP G ON G.GROUP_ID = P.GROUP_ID WHERE P.ID = :p_id",
        [':p_id' => $item['CAL_ID']]
    )[0] ?? [];
    $freqs = array_column(EPP_PCAL_FREQS, 'label', 'value');
    $types = array_column(EPP_PCAL_TYPES, 'label', 'value');
    return [
        'task'  => $task,
        'item'  => eppPcalItemRow($item),
        'entry' => [
            'id'        => (string)($cal['ID'] ?? ''),
            'site'      => trim((string)($cal['SITE_CODE'] ?? '')),
            'title'     => trim((string)($cal['TITLE'] ?? $item['TITLE'] ?? '')),
            'descr'     => trim((string)($cal['DESCR'] ?? $item['DESCR'] ?? '')),
            'freq'      => $freqs[trim((string)($cal['FREQ'] ?? ''))] ?? '',
            'type'      => trim((string)($cal['TASK_TYPE'] ?? '')),
            'typeLabel' => $types[trim((string)($cal['TASK_TYPE'] ?? ''))] ?? '',
            'group'     => trim((string)($cal['GROUP_DESC'] ?? '')),
        ],
    ];
}
