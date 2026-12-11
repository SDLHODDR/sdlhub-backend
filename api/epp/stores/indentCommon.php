<?php
/*
 * EPP > Stores > Transaction > Indent (old indent.php / indent_sv.php): a request for items.
 *
 *   BCS_INDENT          the indent: IND_NO (utility_proc.get_tranId(site, year, 'IN')), IND_DATE, IND_TYPE 'M',
 *                       SITE_CODE_ORI / DES / DEL / BIL / ACCT (the company's site), DEPT_CODE, EMP_CODE_REQ,
 *                       ITEM_SER, REMARKS, STATUS N new / T sent for authorization / O authorized (open) /
 *                       C cancelled, CONFIRMED Y/N, CONF_DATE, EMP_CODE_APRV.
 *   BCS_INDENT_DETAILS  its lines: ITEM_CODE, UNIT (the site item's), PRIORITY (BCS_IND_PRIORITY), QUANTITY,
 *                       SUPP_CODE_PREF, PACK_CODE, REQ_DATE, SPECIFIC_INSTR, REMARKS; ID from the table.
 *
 * Flow, as the old page: save the header (item series, remark; the date is today), add lines (the site's
 * items of the series), Send For Authorization (task "indent"). Authorizing opens the indent (STATUS O,
 * CONFIRMED Y: Purchase > Enquiry then lists its items); rejecting sets it back to New.
 *
 * Not carried over from the old page:
 * - an indent can only be changed while New (the old page saved a sent or authorized one back to New);
 *   the item series can't change once it has lines; sending needs lines;
 * - the date is today, or the chosen year's last day when today isn't in it (the picker lists the year's);
 * - a line's required date can't be before the indent date; its quantity must be above 0;
 * - a line can be changed (the old popup could, but had no button for it).
 */

require_once __DIR__ . "/../item/itemCommon.php";
require_once __DIR__ . "/../common/eppTaskFlow.php";

const EPP_IND_PROC = 'indent.php';
const EPP_IND_TASK = 'indent';
const EPP_IND_REMARKS_MAX = 60;
const EPP_IND_LINE_TEXT_MAX = 120;
const EPP_IND_STATUS = [
    'N' => 'New',
    'T' => 'Pending Authorization',
    'O' => 'Authorized',
    'C' => 'Cancelled',
];

/** 'edit' for users with the screen, 'view' for authorizers of the task; stops otherwise. */
function eppIndAccess(string $empCode, bool $needEdit = false): string
{
    return eppItemAccess($empCode, EPP_IND_PROC, 'Indent', EPP_IND_TASK, $needEdit);
}

/** The EPP site chosen for this login; stops when none. */
function eppIndSite(): string
{
    $site = eppTaskSite();
    if ($site === '') {
        apiResponse(false, "Please choose the EPP year and company first.", null, 400);
    }
    return $site;
}

/** The chosen accounting year: [code, from YYYY-MM-DD, to YYYY-MM-DD]. */
function eppIndYear(): array
{
    $c = $_SESSION['epp_context'] ?? [];
    return [trim((string)($c['year'] ?? '')), (string)($c['frDate'] ?? ''), (string)($c['toDate'] ?? '')];
}

/** A new indent's date: today, or the chosen year's last day when today isn't in the year. */
function eppIndNewDate(): string
{
    [, $fr, $to] = eppIndYear();
    $today = date('Y-m-d');
    if ($fr !== '' && $to !== '' && ($today < $fr || $today > $to)) {
        return $to;
    }
    return $today;
}

function eppIndText($value): string
{
    return trim(preg_replace('/\s+/u', ' ', (string)$value));
}

/** A YYYY-MM-DD date, or ''. */
function eppIndDate($value): string
{
    $v = trim((string)$value);
    $d = DateTime::createFromFormat('!Y-m-d', $v);
    return $d && $d->format('Y-m-d') === $v ? $v : '';
}

/** The site's item series without BOM (as the old page): [{value, label}]. */
function eppIndItemSeries(string $site): array
{
    return array_map(fn($r) => [
        'value' => trim((string)$r['ITEM_SER']),
        'label' => trim((string)$r['ITEM_SER']) . ' - ' . trim((string)$r['DESCR']),
    ], multiRec(
        "SELECT A.ITEM_SER, A.DESCR
           FROM BCS_ITEMSER A JOIN BCS_SITE_ITEMSER B ON B.ITEM_SER = A.ITEM_SER
          WHERE A.STATUS = 'A' AND B.SITE_CODE = :p_site AND B.BOM_ENABLE = 'N'
          ORDER BY A.ITEM_SER",
        [':p_site' => $site]
    ) ?: []);
}

/** The site's indents of the chosen year for the picker, latest first: [{value, label}]. */
function eppIndList(string $site): array
{
    [, $fr, $to] = eppIndYear();
    if ($fr === '' || $to === '') {
        return [];
    }
    return array_map(fn($r) => [
        'value' => trim((string)$r['IND_NO']),
        'label' => trim((string)$r['IND_NO']) . ' - ' . $r['DT'] . ' - ' . trim((string)$r['ITEM_SER'])
            . ' - ' . trim((string)$r['REMARKS']),
    ], multiRec(
        "SELECT IND_NO, TO_CHAR(IND_DATE, 'DD-Mon-YYYY') AS DT, ITEM_SER, REMARKS
           FROM BCS_INDENT
          WHERE SITE_CODE_ORI = :p_site
            AND IND_DATE BETWEEN TO_DATE(:p_fr, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD')
          ORDER BY IND_NO DESC",
        [':p_site' => $site, ':p_fr' => $fr, ':p_to' => $to]
    ) ?: []);
}

/** The site's indents of a month (the list), latest first. */
function eppIndMonth(string $site, string $month): array
{
    return array_map(fn($r) => [
        'indNo'      => trim((string)$r['IND_NO']),
        'date'       => (string)$r['DT'],
        'itemSer'    => trim((string)$r['ITEM_SER']) . ($r['SER_DESCR'] ? ' - ' . trim((string)$r['SER_DESCR']) : ''),
        'remarks'    => trim((string)$r['REMARKS']),
        'lines'      => (int)$r['LINES'],
        'requestedBy' => trim((string)($r['REQ_NAME'] ?? '')),
        'status'     => trim((string)$r['ST']),
        'statusText' => EPP_IND_STATUS[trim((string)$r['ST'])] ?? trim((string)$r['ST']),
    ], multiRec(
        "SELECT N.IND_NO, TO_CHAR(N.IND_DATE, 'YYYY-MM-DD') AS DT, N.ITEM_SER, N.REMARKS, NVL(TRIM(N.STATUS), 'N') AS ST,
                (SELECT MAX(I.DESCR) FROM BCS_ITEMSER I WHERE I.ITEM_SER = N.ITEM_SER) AS SER_DESCR,
                (SELECT COUNT(*) FROM BCS_INDENT_DETAILS D WHERE D.IND_NO = N.IND_NO) AS LINES,
                NVL(GET_EMP_NAME(N.EMP_CODE_REQ), N.EMP_CODE_REQ) AS REQ_NAME
           FROM BCS_INDENT N
          WHERE N.SITE_CODE_ORI = :p_site AND TRUNC(N.IND_DATE, 'MM') = TO_DATE(:p_mon, 'YYYY-MM')
          ORDER BY N.IND_DATE DESC, N.IND_NO DESC",
        [':p_site' => $site, ':p_mon' => $month]
    ) ?: []);
}

/** The indent's header row, or null. */
function eppIndRow(string $indNo): ?array
{
    if ($indNo === '') {
        return null;
    }
    $rows = multiRec(
        "SELECT N.IND_NO, N.SITE_CODE_ORI, N.SITE_CODE_DEL, N.ITEM_SER, N.REMARKS, N.DEPT_CODE, N.EMP_CODE_REQ,
                NVL(TRIM(N.STATUS), 'N') AS STATUS, TO_CHAR(N.IND_DATE, 'YYYY-MM-DD') AS IND_ISO,
                TO_CHAR(N.IND_DATE, 'DD-Mon-YYYY') AS IND_TXT,
                NVL(GET_EMP_NAME(N.EMP_CODE_REQ), N.EMP_CODE_REQ) AS REQ_NAME,
                (SELECT MAX(I.DESCR) FROM BCS_ITEMSER I WHERE I.ITEM_SER = N.ITEM_SER) AS SER_DESCR,
                (SELECT MAX(D.DESCR) FROM BCS_DEPARTMENT D WHERE D.DEPT_CODE = N.DEPT_CODE) AS DEPT_DESCR
           FROM BCS_INDENT N
          WHERE N.IND_NO = :p_ind",
        [':p_ind' => $indNo]
    );
    return $rows[0] ?? null;
}

/** The indent if the company's and still New; stops otherwise. */
function eppIndEditable(string $indNo, string $site): array
{
    $ind = eppIndRow($indNo);
    if (!$ind || trim((string)$ind['SITE_CODE_ORI']) !== $site) {
        apiResponse(false, "This indent wasn't found for the chosen company.", null, 404);
    }
    if ($ind['STATUS'] !== 'N') {
        $what = EPP_IND_STATUS[$ind['STATUS']] ?? $ind['STATUS'];
        apiResponse(false, "This indent is {$what} and can't be changed.", null, 409);
    }
    return $ind;
}

/** Locks the indent's row for the rest of the transaction (two users changing it at once). */
function eppIndLock(string $indNo): void
{
    $b = [':p_ind' => $indNo];
    eppTaskExec("UPDATE BCS_INDENT SET IND_NO = IND_NO WHERE IND_NO = :p_ind", $b);
}

/** The indent's lines, in the order added. */
function eppIndLines(string $indNo): array
{
    return array_map(fn($r) => [
        'id'          => (string)$r['ID'],
        'itemCode'    => trim((string)$r['ITEM_CODE']),
        'descr'       => trim((string)$r['DESCR']),
        'unit'        => trim((string)$r['UNIT']),
        'quantity'    => (string)$r['QTY'],
        'priority'    => trim((string)$r['PRIORITY']),
        'priorityText' => trim((string)($r['PRI_DESC'] ?? '')),
        'suppCode'    => trim((string)$r['SUPP_CODE_PREF']),
        'suppName'    => trim((string)($r['SUPP_NAME'] ?? '')),
        'packCode'    => trim((string)$r['PACK_CODE']),
        'reqDate'     => (string)$r['REQ_ISO'],
        'instruction' => trim((string)$r['SPECIFIC_INSTR']),
        'remarks'     => trim((string)$r['REMARKS']),
    ], multiRec(
        "SELECT D.ID, D.ITEM_CODE, I.DESCR, D.UNIT, TO_CHAR(D.QUANTITY, 'FM999999999990.000') AS QTY, D.PRIORITY,
                (SELECT MAX(P.PRI_DESC) FROM BCS_IND_PRIORITY P WHERE TO_CHAR(P.PRI_ID) = TO_CHAR(D.PRIORITY)) AS PRI_DESC,
                D.SUPP_CODE_PREF, (SELECT MAX(S.SUPP_NAME) FROM BCS_SUPPLIER S WHERE S.SUPP_CODE = D.SUPP_CODE_PREF) AS SUPP_NAME,
                D.PACK_CODE, TO_CHAR(D.REQ_DATE, 'YYYY-MM-DD') AS REQ_ISO, D.SPECIFIC_INSTR, D.REMARKS
           FROM BCS_INDENT_DETAILS D JOIN BCS_ITEM I ON I.ITEM_CODE = D.ITEM_CODE
          WHERE D.IND_NO = :p_ind
          ORDER BY D.ID",
        [':p_ind' => $indNo]
    ) ?: []);
}

/** { indent, lines } for the screen, or null. */
function eppIndLoad(string $indNo): ?array
{
    $n = eppIndRow($indNo);
    if (!$n) {
        return null;
    }
    $ser = trim((string)$n['ITEM_SER']);
    return [
        'indent' => [
            'indNo'       => trim((string)$n['IND_NO']),
            'site'        => trim((string)$n['SITE_CODE_ORI']),
            'indDate'     => (string)$n['IND_ISO'],
            'itemSer'     => $ser,
            'itemSerName' => $n['SER_DESCR'] ? $ser . ' - ' . trim((string)$n['SER_DESCR']) : $ser,
            'remarks'     => trim((string)$n['REMARKS']),
            'dept'        => trim((string)($n['DEPT_DESCR'] ?? '')),
            'requestedBy' => trim((string)($n['REQ_NAME'] ?? '')),
            'status'      => $n['STATUS'],
            'statusText'  => EPP_IND_STATUS[$n['STATUS']] ?? $n['STATUS'],
        ],
        'lines' => eppIndLines($indNo),
    ];
}

/**
 * Choices for a line of the indent: the site's active items of its series (not already in it, but the
 * line's own), priorities, the delivery site's suppliers of the series (not black-listed), packings.
 */
function eppIndLineOptions(array $ind, string $lineItem = ''): array
{
    $site = trim((string)$ind['SITE_CODE_ORI']);
    $ser = trim((string)$ind['ITEM_SER']);
    $opts = fn(array $rows) => array_map(fn($r) => ['value' => trim((string)$r['V']), 'label' => trim((string)$r['L'])], $rows ?: []);
    return [
        'items' => $opts(multiRec(
            "SELECT A.ITEM_CODE AS V, A.ITEM_CODE || ' - ' || B.DESCR AS L
               FROM BCS_SITE_ITEMS A JOIN BCS_ITEM B ON B.ITEM_CODE = A.ITEM_CODE
              WHERE A.STATUS = 'A' AND B.STATUS = 'A' AND NVL(A.ACTIVE, 'Y') = 'Y'
                AND A.SITE_CODE = :p_site AND A.ITEM_SER = :p_ser
                AND A.ITEM_CODE NOT IN (SELECT X.ITEM_CODE FROM BCS_INDENT_DETAILS X
                                         WHERE X.IND_NO = :p_ind AND X.ITEM_CODE <> NVL(:p_own, '#'))
              ORDER BY B.DESCR",
            [':p_site' => $site, ':p_ser' => $ser, ':p_ind' => trim((string)$ind['IND_NO']), ':p_own' => $lineItem]
        )),
        'priorities' => $opts(multiRec("SELECT TO_CHAR(PRI_ID) AS V, PRI_DESC AS L FROM BCS_IND_PRIORITY ORDER BY PRI_DESC")),
        'suppliers' => $opts(multiRec(
            "SELECT DISTINCT A.SUPP_CODE AS V, B.SUPP_NAME || ' (' || A.SUPP_CODE || ')' AS L
               FROM BCS_SUPP_SITE_ITEM A JOIN BCS_SUPPLIER B ON B.SUPP_CODE = A.SUPP_CODE
              WHERE A.SITE_CODE = :p_dlv AND A.ITEM_SER = :p_ser AND NVL(B.BLACK_LIST, 'N') = 'N'
              ORDER BY 2",
            [':p_dlv' => trim((string)$ind['SITE_CODE_DEL']) ?: $site, ':p_ser' => $ser]
        )),
        'packings' => $opts(multiRec("SELECT PACK_CODE AS V, DESCR AS L FROM BCS_PACKING WHERE STATUS = 'A' ORDER BY DESCR")),
        'defaultPriority' => '1',
    ];
}

/** Stops unless the "indent" task may be decided now: pending, from the indent's company. */
function eppIndCheckDecide(string $indNo): void
{
    $ind = eppIndRow($indNo);
    if (!$ind) {
        apiResponse(false, "This indent no longer exists.", null, 404);
    }
    if ($ind['STATUS'] !== 'T') {
        $what = EPP_IND_STATUS[$ind['STATUS']] ?? $ind['STATUS'];
        apiResponse(false, "This indent is {$what}, not pending authorization.", null, 409);
    }
    $site = trim((string)$ind['SITE_CODE_ORI']);
    if ($site !== eppTaskSite()) {
        apiResponse(false, "This indent belongs to {$site}. Please choose that company to authorize it.", null, 400);
    }
}

/**
 * The "indent" task was decided (as the old page). Authorize ('C'): Open and confirmed. Reject ('X'): back to
 * New, not confirmed. Runs inside the caller's transaction.
 */
function eppIndDecided(string $indNo, string $decision, string $empCode): void
{
    $b = [':p_by' => mb_substr(mb_strtoupper($empCode), 0, 10), ':p_ind' => $indNo];
    if ($decision === 'C') {
        eppTaskExec(
            "UPDATE BCS_INDENT SET STATUS = 'O', STATUS_DATE = SYSDATE, EMP_CODE_APRV = :p_by, CONFIRMED = 'Y', CONF_DATE = SYSDATE
              WHERE IND_NO = :p_ind",
            $b
        );
    } else {
        eppTaskExec(
            "UPDATE BCS_INDENT SET STATUS = 'N', STATUS_DATE = SYSDATE, EMP_CODE_APRV = :p_by, CONFIRMED = 'N', CONF_DATE = SYSDATE
              WHERE IND_NO = :p_ind",
            $b
        );
    }
}
