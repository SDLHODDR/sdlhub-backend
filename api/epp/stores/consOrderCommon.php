<?php
/*
 * EPP > Stores > Transaction > Consumption Order (old cons_order.php / cons_order_sv.php / cons_order_details.php):
 * a request to issue the site's stock for consumption.
 *
 *   BCS_CONS_ORDER          the order: CONS_ORDER (utility_proc.get_tranId(site, year, 'CO')), ORDER_DATE, ORDER_TYPE 'C',
 *                           SITE_CODE, ITEM_SER, DEPT_CODE, EMP_CODE, REMARKS, CURR_CODE / EXCH_RATE (the company's),
 *                           NET_AMT 0, STATUS N new / T sent for authorization / P authorized (to issue) / C issued,
 *                           CONFIRMED Y/N, CONF_DATE, TASK_ID (the pending task).
 *   BCS_CONS_ORDER_DETAILS  its lines: ITEM_CODE, UNIT (the site item's), QUANTITY, LOC_CODE (the site item's approved
 *                           location), RETURN_QTY 0, ISSUE_QTY (Consumption Issue adds to it), STATUS N; ID from the table.
 *
 * Flow, as the old page: save the header (order date, item series, remark), add items with their quantity,
 * Send For Authorization (task "co_auth"). Authorizing confirms it (STATUS P) and raises the "co_issue" task
 * (Consumption Issue); rejecting sets it back to New.
 *
 * Not carried over from the old page:
 * - an order can only be changed while New (the old page saved a sent or authorized one back to New);
 *   the item series can't change once it has lines; sending needs lines;
 * - deleting a line deleted that item from every consumption order; rejecting failed (its SQL missed a comma);
 * - the order date must be in the chosen year and not after today; a line's quantity must be above 0;
 * - a line's quantity can be changed.
 */

require_once __DIR__ . "/../item/itemCommon.php";
require_once __DIR__ . "/../common/eppTaskFlow.php";

const EPP_CO_PROC = 'cons_order.php';
const EPP_CO_TASK = 'co_auth';
const EPP_CO_ISSUE_TASK = 'co_issue';
const EPP_CO_REMARKS_MAX = 60;
const EPP_CO_STATUS = [
    'N' => 'New',
    'T' => 'Pending Authorization',
    'P' => 'Authorized',
    'C' => 'Issued',
];

/** 'edit' for users with the screen, 'view' for authorizers of the task; stops otherwise. */
function eppCoAccess(string $empCode, bool $needEdit = false): string
{
    return eppItemAccess($empCode, EPP_CO_PROC, 'Consumption Order', EPP_CO_TASK, $needEdit);
}

/** The EPP site chosen for this login; stops when none. */
function eppCoSite(): string
{
    $site = eppTaskSite();
    if ($site === '') {
        apiResponse(false, "Please choose the EPP year and company first.", null, 400);
    }
    return $site;
}

/** The chosen accounting year: [code, from YYYY-MM-DD, to YYYY-MM-DD]. */
function eppCoYear(): array
{
    $c = $_SESSION['epp_context'] ?? [];
    return [trim((string)($c['year'] ?? '')), (string)($c['frDate'] ?? ''), (string)($c['toDate'] ?? '')];
}

/** A new order's default date: today, or the chosen year's last day when today isn't in the year. */
function eppCoNewDate(): string
{
    [, $fr, $to] = eppCoYear();
    $today = date('Y-m-d');
    if ($fr !== '' && $to !== '' && ($today < $fr || $today > $to)) {
        return $to;
    }
    return $today;
}

function eppCoText($value): string
{
    return trim(preg_replace('/\s+/u', ' ', (string)$value));
}

/** A YYYY-MM-DD date, or ''. */
function eppCoDate($value): string
{
    $v = trim((string)$value);
    $d = DateTime::createFromFormat('!Y-m-d', $v);
    return $d && $d->format('Y-m-d') === $v ? $v : '';
}

/** A quantity above 0 with up to 3 decimals, as text; '' when not. */
function eppCoQty($value): string
{
    $v = trim((string)$value);
    if (!preg_match('/^\d{1,11}(\.\d{1,3})?$/', $v) || (float)$v <= 0) {
        return '';
    }
    return $v;
}

/** The site's active item series (as the old page): [{value, label}]. */
function eppCoItemSeries(string $site): array
{
    return array_map(fn($r) => [
        'value' => trim((string)$r['ITEM_SER']),
        'label' => trim((string)$r['ITEM_SER']) . ' - ' . trim((string)$r['DESCR']),
    ], multiRec(
        "SELECT A.ITEM_SER, A.DESCR
           FROM BCS_ITEMSER A JOIN BCS_SITE_ITEMSER B ON B.ITEM_SER = A.ITEM_SER
          WHERE A.STATUS = 'A' AND B.SITE_CODE = :p_site
          ORDER BY A.ITEM_SER",
        [':p_site' => $site]
    ) ?: []);
}

/** The site's consumption orders of the chosen year for the picker, latest first: [{value, label}]. */
function eppCoList(string $site): array
{
    [, $fr, $to] = eppCoYear();
    if ($fr === '' || $to === '') {
        return [];
    }
    return array_map(fn($r) => [
        'value' => trim((string)$r['CONS_ORDER']),
        'label' => trim((string)$r['CONS_ORDER']) . ' - ' . $r['DT'] . ' - ' . trim((string)$r['ITEM_SER'])
            . ' - ' . trim((string)$r['REMARKS']),
    ], multiRec(
        "SELECT CONS_ORDER, TO_CHAR(ORDER_DATE, 'DD-Mon-YYYY') AS DT, ITEM_SER, REMARKS
           FROM BCS_CONS_ORDER
          WHERE SITE_CODE = :p_site AND ORDER_TYPE = 'C'
            AND ORDER_DATE BETWEEN TO_DATE(:p_fr, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD')
          ORDER BY ORDER_DATE DESC, CONS_ORDER DESC",
        [':p_site' => $site, ':p_fr' => $fr, ':p_to' => $to]
    ) ?: []);
}

/** The site's consumption orders of a month (the list), latest first. */
function eppCoMonth(string $site, string $month): array
{
    return array_map(fn($r) => [
        'consOrder'  => trim((string)$r['CONS_ORDER']),
        'date'       => (string)$r['DT'],
        'itemSer'    => trim((string)$r['ITEM_SER']) . ($r['SER_DESCR'] ? ' - ' . trim((string)$r['SER_DESCR']) : ''),
        'remarks'    => trim((string)$r['REMARKS']),
        'lines'      => (int)$r['LINES'],
        'orderedBy'  => trim((string)($r['EMP_NAME'] ?? '')),
        'status'     => trim((string)$r['ST']),
        'statusText' => EPP_CO_STATUS[trim((string)$r['ST'])] ?? trim((string)$r['ST']),
    ], multiRec(
        "SELECT C.CONS_ORDER, TO_CHAR(C.ORDER_DATE, 'YYYY-MM-DD') AS DT, C.ITEM_SER, C.REMARKS, NVL(TRIM(C.STATUS), 'N') AS ST,
                (SELECT MAX(I.DESCR) FROM BCS_ITEMSER I WHERE I.ITEM_SER = C.ITEM_SER) AS SER_DESCR,
                (SELECT COUNT(*) FROM BCS_CONS_ORDER_DETAILS D WHERE D.CONS_ORDER = C.CONS_ORDER) AS LINES,
                NVL(GET_EMP_NAME(C.EMP_CODE), C.EMP_CODE) AS EMP_NAME
           FROM BCS_CONS_ORDER C
          WHERE C.SITE_CODE = :p_site AND C.ORDER_TYPE = 'C' AND TRUNC(C.ORDER_DATE, 'MM') = TO_DATE(:p_mon, 'YYYY-MM')
          ORDER BY C.ORDER_DATE DESC, C.CONS_ORDER DESC",
        [':p_site' => $site, ':p_mon' => $month]
    ) ?: []);
}

/** The order's header row, or null. */
function eppCoRow(string $no): ?array
{
    if ($no === '') {
        return null;
    }
    $rows = multiRec(
        "SELECT C.CONS_ORDER, C.SITE_CODE, C.ITEM_SER, C.REMARKS, C.DEPT_CODE, C.EMP_CODE, C.ORDER_TYPE,
                NVL(TRIM(C.STATUS), 'N') AS STATUS, TO_CHAR(C.ORDER_DATE, 'YYYY-MM-DD') AS ORD_ISO,
                TO_CHAR(C.ORDER_DATE, 'DD-Mon-YYYY') AS ORD_TXT,
                NVL(GET_EMP_NAME(C.EMP_CODE), C.EMP_CODE) AS EMP_NAME,
                (SELECT MAX(I.DESCR) FROM BCS_ITEMSER I WHERE I.ITEM_SER = C.ITEM_SER) AS SER_DESCR,
                (SELECT MAX(D.DESCR) FROM BCS_DEPARTMENT D WHERE D.DEPT_CODE = C.DEPT_CODE) AS DEPT_DESCR
           FROM BCS_CONS_ORDER C
          WHERE C.CONS_ORDER = :p_no",
        [':p_no' => $no]
    );
    return $rows[0] ?? null;
}

/** The order if the company's and still New; stops otherwise. */
function eppCoEditable(string $no, string $site): array
{
    $co = eppCoRow($no);
    if (!$co || trim((string)$co['SITE_CODE']) !== $site) {
        apiResponse(false, "This consumption order wasn't found for the chosen company.", null, 404);
    }
    if ($co['STATUS'] !== 'N') {
        $what = EPP_CO_STATUS[$co['STATUS']] ?? $co['STATUS'];
        apiResponse(false, "This consumption order is {$what} and can't be changed.", null, 409);
    }
    return $co;
}

/** Locks the order's row for the rest of the transaction (two users changing it at once). */
function eppCoLock(string $no): void
{
    $b = [':p_no' => $no];
    eppTaskExec("UPDATE BCS_CONS_ORDER SET CONS_ORDER = CONS_ORDER WHERE CONS_ORDER = :p_no", $b);
}

/** The order's lines, in the order added. */
function eppCoLines(string $no): array
{
    return array_map(fn($r) => [
        'id'       => (string)$r['ID'],
        'itemCode' => trim((string)$r['ITEM_CODE']),
        'descr'    => trim((string)$r['DESCR']),
        'unit'     => trim((string)$r['UNIT']),
        'quantity' => (string)$r['QTY'],
        'issueQty' => (string)$r['ISS'],
    ], multiRec(
        "SELECT D.ID, D.ITEM_CODE, I.DESCR, D.UNIT, TO_CHAR(D.QUANTITY, 'FM999999999990.000') AS QTY,
                TO_CHAR(NVL(D.ISSUE_QTY, 0), 'FM999999999990.000') AS ISS
           FROM BCS_CONS_ORDER_DETAILS D JOIN BCS_ITEM I ON I.ITEM_CODE = D.ITEM_CODE
          WHERE D.CONS_ORDER = :p_no
          ORDER BY D.ID",
        [':p_no' => $no]
    ) ?: []);
}

/** { order, lines } for the screen, or null. */
function eppCoLoad(string $no): ?array
{
    $c = eppCoRow($no);
    if (!$c) {
        return null;
    }
    $ser = trim((string)$c['ITEM_SER']);
    return [
        'order' => [
            'consOrder'   => trim((string)$c['CONS_ORDER']),
            'site'        => trim((string)$c['SITE_CODE']),
            'orderDate'   => (string)$c['ORD_ISO'],
            'itemSer'     => $ser,
            'itemSerName' => $c['SER_DESCR'] ? $ser . ' - ' . trim((string)$c['SER_DESCR']) : $ser,
            'remarks'     => trim((string)$c['REMARKS']),
            'dept'        => trim((string)($c['DEPT_DESCR'] ?? '')),
            'orderedBy'   => trim((string)($c['EMP_NAME'] ?? '')),
            'status'      => $c['STATUS'],
            'statusText'  => EPP_CO_STATUS[$c['STATUS']] ?? $c['STATUS'],
        ],
        'lines' => eppCoLines($no),
    ];
}

/** Items that can be added: the site's active items of the order's series not in it yet: [{value, label, unit}]. */
function eppCoItemOptions(array $co): array
{
    return array_map(fn($r) => [
        'value' => trim((string)$r['ITEM_CODE']),
        'label' => trim((string)$r['ITEM_CODE']) . ' - ' . trim((string)$r['DESCR']),
        'unit'  => trim((string)$r['UNIT']),
    ], multiRec(
        "SELECT A.ITEM_CODE, B.DESCR, A.UNIT
           FROM BCS_SITE_ITEMS A JOIN BCS_ITEM B ON B.ITEM_CODE = A.ITEM_CODE
          WHERE A.STATUS = 'A' AND B.STATUS = 'A' AND NVL(A.ACTIVE, 'Y') = 'Y'
            AND A.SITE_CODE = :p_site AND A.ITEM_SER = :p_ser
            AND A.ITEM_CODE NOT IN (SELECT X.ITEM_CODE FROM BCS_CONS_ORDER_DETAILS X WHERE X.CONS_ORDER = :p_no)
          ORDER BY B.DESCR",
        [':p_site' => trim((string)$co['SITE_CODE']), ':p_ser' => trim((string)$co['ITEM_SER']), ':p_no' => trim((string)$co['CONS_ORDER'])]
    ) ?: []);
}

/** Stops unless the "co_auth" task may be decided now: pending, from the order's company. */
function eppCoCheckDecide(string $no): void
{
    $co = eppCoRow($no);
    if (!$co) {
        apiResponse(false, "This consumption order no longer exists.", null, 404);
    }
    if ($co['STATUS'] !== 'T') {
        $what = EPP_CO_STATUS[$co['STATUS']] ?? $co['STATUS'];
        apiResponse(false, "This consumption order is {$what}, not pending authorization.", null, 409);
    }
    $site = trim((string)$co['SITE_CODE']);
    if ($site !== eppTaskSite()) {
        apiResponse(false, "This consumption order belongs to {$site}. Please choose that company to authorize it.", null, 400);
    }
}

/**
 * The "co_auth" task was decided (as the old page). Authorize ('C'): confirmed, STATUS P, and the "co_issue" task
 * (Consumption Issue) raised. Reject ('X'): back to New, not confirmed. Runs inside the caller's transaction.
 */
function eppCoDecided(string $no, string $decision, string $empCode): void
{
    $b = [':p_no' => $no];
    if ($decision !== 'C') {
        eppTaskExec(
            "UPDATE BCS_CONS_ORDER SET STATUS = 'N', STATUS_DATE = SYSDATE, CONFIRMED = 'N', TASK_ID = NULL WHERE CONS_ORDER = :p_no",
            $b
        );
        return;
    }
    $co = eppCoRow($no);
    $ser = trim((string)($co['ITEM_SER'] ?? ''));
    // As the old page: "<item series>, DT:<order date> - <remark>".
    $desc = $ser . ', DT:' . ($co['ORD_TXT'] ?? '') . ' - ' . trim((string)($co['REMARKS'] ?? ''));
    $taskId = eppTaskRaise(EPP_CO_ISSUE_TASK, $no, $desc, $empCode);
    if ($taskId === null) {
        apiResponse(false, "The \"co_issue\" task isn't set up (BCS_TASK_MASTER). Please contact the administrator.", null, 400);
    }
    $b = [':p_no' => $no, ':p_task' => $taskId];
    eppTaskExec(
        "UPDATE BCS_CONS_ORDER SET STATUS = 'P', STATUS_DATE = SYSDATE, CONFIRMED = 'Y', CONF_DATE = SYSDATE,
                TASK_ID = TO_NUMBER(:p_task)
          WHERE CONS_ORDER = :p_no",
        $b
    );
}
