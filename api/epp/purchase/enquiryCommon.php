<?php
/*
 * EPP > Purchase > Transaction > Enquiry (old enquiry.php / enquiry_sv.php): a request for
 * quotations from the suppliers of a set of items.
 *
 *   BCS_ENQUIRY           the enquiry: ENQ_NO (utility_proc.get_tranId(site, year, 'EQ')), ENQ_DATE,
 *                         SITE_CODE, ITEM_SER, VALID_UPTO, SITE_CODE_DLV, REMARKS, DEPT_CODE, EMP_CODE,
 *                         STATUS N new / T sent for authorization / O authorized (open) / C cancelled,
 *                         CONFIRMED Y/N, EMP_CODE_APRV.
 *   BCS_ENQUIRY_DETAILS   its items: ITEM_CODE, QUANTITY, UNIT, REQ_DATE, SITE_CODE_DLV, STATUS 'O'.
 *   BCS_ENQUIRY_ITEMS     the open indents an item was taken from (IND_NO, ITEM_CODE, QUANTITY).
 *   BCS_ENQUIRY_SUPPLIER  the suppliers asked: the site's suppliers of the items (BCS_SUPP_SITE_ITEM).
 *
 * Flow, as the old page: save the header (item series, valid up to, delivery site, remarks), add
 * items (from open indents, or any of the site's items of the series), their suppliers come with
 * them; Send For Authorization (task "enquiry"). Authorizing makes one quotation per supplier
 * (BCS_ENQUIRY_QUOTS + BCS_ENQ_QUOTS_DETAILS with the supplier's items, rate 0) with an
 * "enq_quot" task each, and sets the enquiry Open; rejecting sets it back to New.
 *
 * Not carried over from the old page:
 * - deleting an item no longer deletes it from every enquiry (only this one); a supplier left with
 *   none of the enquiry's items is taken off with it;
 * - suppliers come from the enquiry's site only, active and not black-listed (the old page added
 *   other sites' suppliers, who then got an empty quotation);
 * - an enquiry can only be changed while New; the item series and delivery site can't change once
 *   it has items; sending needs items, and suppliers for every item;
 * - the indents an item is linked to are the ones the indent list showed (same item series and
 *   delivery site).
 */

require_once __DIR__ . "/../item/itemCommon.php";
require_once __DIR__ . "/../common/eppTaskFlow.php";

const EPP_ENQ_PROC = 'enquiry.php';
const EPP_ENQ_TASK = 'enquiry';
const EPP_ENQ_QUOT_TASK = 'enq_quot';
const EPP_ENQ_REMARKS_MAX = 60;
const EPP_ENQ_STATUS = [
    'N' => 'New',
    'T' => 'Pending Authorization',
    'O' => 'Authorized',
    'C' => 'Cancelled',
];

/** 'edit' for users with the screen, 'view' for authorizers of the task; stops otherwise. */
function eppEnqAccess(string $empCode, bool $needEdit = false): string
{
    return eppItemAccess($empCode, EPP_ENQ_PROC, 'Enquiry', EPP_ENQ_TASK, $needEdit);
}

/** The EPP site chosen for this login; stops when none. */
function eppEnqSite(): string
{
    $site = eppTaskSite();
    if ($site === '') {
        apiResponse(false, "Please choose the EPP year and company first.", null, 400);
    }
    return $site;
}

/** Trimmed, single-spaced text. */
function eppEnqText($value): string
{
    return trim(preg_replace('/\s+/u', ' ', (string)$value));
}

/** A YYYY-MM-DD date, or '' when not one. */
function eppEnqDate($value): string
{
    $v = trim((string)$value);
    $d = DateTime::createFromFormat('!Y-m-d', $v);
    return $d && $d->format('Y-m-d') === $v ? $v : '';
}

/** A positive quantity (at most 3 decimals) as text, or '' when not one. */
function eppEnqQty($value): string
{
    $v = trim(str_replace(',', '', (string)$value));
    if (!preg_match('/^\d{1,9}(\.\d{1,3})?$/', $v) || (float)$v <= 0) {
        return '';
    }
    return $v;
}

/** Item series of the site (not BOM): [{value, label}]. */
function eppEnqItemSeries(string $site): array
{
    return array_map(fn($r) => ['value' => trim((string)$r['V']), 'label' => trim((string)$r['V']) . ' - ' . trim((string)$r['D'])], multiRec(
        "SELECT A.ITEM_SER AS V, A.DESCR AS D
           FROM BCS_ITEMSER A JOIN BCS_SITE_ITEMSER B ON B.ITEM_SER = A.ITEM_SER
          WHERE A.STATUS = 'A' AND B.SITE_CODE = :p_site AND B.BOM_ENABLE = 'N'
          ORDER BY A.ITEM_SER",
        [':p_site' => $site]
    ) ?: []);
}

/** Active sites of the site's company: [{value, label}]. */
function eppEnqDlvSites(string $site): array
{
    return array_map(fn($r) => ['value' => trim((string)$r['V']), 'label' => trim((string)$r['V']) . ' - ' . trim((string)$r['D'])], multiRec(
        "SELECT S.SITE_CODE AS V, NVL(S.SH_DESCR, S.DESCR) AS D
           FROM BCS_SITE S
          WHERE S.STATUS = 'A' AND S.FIN_ENTITY = (SELECT X.FIN_ENTITY FROM BCS_SITE X WHERE X.SITE_CODE = :p_site)
          ORDER BY S.SITE_CODE",
        [':p_site' => $site]
    ) ?: []);
}

/** The site's enquiries for the picker, latest first: [{value, label}]. */
function eppEnqList(string $site): array
{
    return array_map(fn($r) => [
        'value' => trim((string)$r['ENQ_NO']),
        'label' => trim((string)$r['ENQ_NO']) . ' - ' . trim((string)$r['ITEM_SER'])
            . ' (' . (EPP_ENQ_STATUS[trim((string)$r['STATUS'])] ?? 'New') . ')',
    ], multiRec(
        "SELECT ENQ_NO, ITEM_SER, STATUS FROM BCS_ENQUIRY WHERE SITE_CODE = :p_site ORDER BY ENQ_DATE DESC, ENQ_NO DESC",
        [':p_site' => $site]
    ) ?: []);
}

/**
 * The site's enquiries of a month (the list), latest first:
 * [{ enqNo, date, itemSer, validUpto, siteDlv, remarks, items, suppliers, status, statusText }].
 */
function eppEnqMonth(string $site, string $month): array
{
    return array_map(fn($r) => [
        'enqNo'      => trim((string)$r['ENQ_NO']),
        'date'       => (string)$r['DT'],
        'itemSer'    => trim((string)$r['ITEM_SER']) . ($r['SER_DESCR'] ? ' - ' . trim((string)$r['SER_DESCR']) : ''),
        'validUpto'  => (string)$r['VALID_ISO'],
        'siteDlv'    => trim((string)$r['SITE_CODE_DLV']),
        'remarks'    => trim((string)$r['REMARKS']),
        'items'      => (int)$r['ITEMS'],
        'suppliers'  => (int)$r['SUPPS'],
        'status'     => trim((string)$r['ST']),
        'statusText' => EPP_ENQ_STATUS[trim((string)$r['ST'])] ?? trim((string)$r['ST']),
    ], multiRec(
        "SELECT E.ENQ_NO, TO_CHAR(E.ENQ_DATE, 'YYYY-MM-DD') AS DT, E.ITEM_SER, E.SITE_CODE_DLV, E.REMARKS,
                TO_CHAR(E.VALID_UPTO, 'YYYY-MM-DD') AS VALID_ISO, NVL(TRIM(E.STATUS), 'N') AS ST,
                (SELECT MAX(I.DESCR) FROM BCS_ITEMSER I WHERE I.ITEM_SER = E.ITEM_SER) AS SER_DESCR,
                (SELECT COUNT(*) FROM BCS_ENQUIRY_DETAILS D WHERE D.ENQ_NO = E.ENQ_NO) AS ITEMS,
                (SELECT COUNT(*) FROM BCS_ENQUIRY_SUPPLIER S WHERE S.ENQ_NO = E.ENQ_NO) AS SUPPS
           FROM BCS_ENQUIRY E
          WHERE E.SITE_CODE = :p_site AND TRUNC(E.ENQ_DATE, 'MM') = TO_DATE(:p_mon, 'YYYY-MM')
          ORDER BY E.ENQ_DATE DESC, E.ENQ_NO DESC",
        [':p_site' => $site, ':p_mon' => $month]
    ) ?: []);
}

/** The enquiry's header row, or null. */
function eppEnqRow(string $enqNo): ?array
{
    if ($enqNo === '') {
        return null;
    }
    $rows = multiRec(
        "SELECT E.ENQ_NO, E.SITE_CODE, E.ITEM_SER, E.SITE_CODE_DLV, E.REMARKS, NVL(TRIM(E.STATUS), 'N') AS STATUS,
                TO_CHAR(E.VALID_UPTO, 'YYYY-MM-DD') AS VALID_ISO, TO_CHAR(E.ENQ_DATE, 'YYYY-MM-DD') AS ENQ_ISO,
                TO_CHAR(E.VALID_UPTO, 'DD-Mon-YYYY') AS VALID_TXT, E.EMP_CODE,
                NVL(GET_EMP_NAME(E.EMP_CODE), E.EMP_CODE) AS EMP_NAME,
                (SELECT MAX(I.DESCR) FROM BCS_ITEMSER I WHERE I.ITEM_SER = E.ITEM_SER) AS SER_DESCR
           FROM BCS_ENQUIRY E
          WHERE E.ENQ_NO = :p_enq",
        [':p_enq' => $enqNo]
    );
    return $rows[0] ?? null;
}

/** The enquiry of the request, at the login site and New (editable); stops otherwise. */
function eppEnqEditable(string $enqNo, string $site): array
{
    $enq = eppEnqRow($enqNo);
    if (!$enq || trim((string)$enq['SITE_CODE']) !== $site) {
        apiResponse(false, "This enquiry wasn't found for the chosen company.", null, 404);
    }
    if ($enq['STATUS'] !== 'N') {
        $what = EPP_ENQ_STATUS[$enq['STATUS']] ?? $enq['STATUS'];
        apiResponse(false, "This enquiry is {$what} and can't be changed.", null, 409);
    }
    return $enq;
}

/** Locks the enquiry's row for the rest of the transaction (two users changing it at once). */
function eppEnqLock(string $enqNo): void
{
    $b = [':p_enq' => $enqNo];
    eppTaskExec("UPDATE BCS_ENQUIRY SET ENQ_NO = ENQ_NO WHERE ENQ_NO = :p_enq", $b);
}

/** The enquiry's items with how many of its suppliers supply each: [...]. */
function eppEnqItems(string $enqNo, string $site): array
{
    return array_map(fn($r) => [
        'id'        => (string)$r['ID'],
        'itemCode'  => trim((string)$r['ITEM_CODE']),
        'descr'     => trim((string)$r['DESCR']),
        'reqDate'   => (string)$r['REQ_ISO'],
        'quantity'  => (string)$r['QTY'],
        'unit'      => trim((string)$r['UNIT']),
        'suppCount' => (int)$r['CNT'],
    ], multiRec(
        "SELECT D.ID, D.ITEM_CODE, I.DESCR, TO_CHAR(D.REQ_DATE, 'YYYY-MM-DD') AS REQ_ISO, TO_CHAR(D.QUANTITY) AS QTY, D.UNIT,
                (SELECT COUNT(DISTINCT SI.SUPP_CODE) FROM BCS_SUPP_SITE_ITEM SI
                   JOIN BCS_ENQUIRY_SUPPLIER S ON S.SUPP_CODE = SI.SUPP_CODE AND S.ENQ_NO = D.ENQ_NO
                  WHERE SI.ITEM_CODE = D.ITEM_CODE AND SI.SITE_CODE = :p_site) AS CNT
           FROM BCS_ENQUIRY_DETAILS D JOIN BCS_ITEM I ON I.ITEM_CODE = D.ITEM_CODE
          WHERE D.ENQ_NO = :p_enq
          ORDER BY D.ID",
        [':p_enq' => $enqNo, ':p_site' => $site]
    ) ?: []);
}

/** The enquiry's suppliers with how many of its items each supplies: [...]. */
function eppEnqSuppliers(string $enqNo, string $site): array
{
    return array_map(fn($r) => [
        'id'        => (string)$r['ID'],
        'suppCode'  => trim((string)$r['SUPP_CODE']),
        'name'      => trim((string)$r['SUPP_NAME']),
        'itemCount' => (int)$r['CNT'],
    ], multiRec(
        "SELECT A.ID, A.SUPP_CODE, B.SUPP_NAME,
                (SELECT COUNT(DISTINCT D.ITEM_CODE) FROM BCS_ENQUIRY_DETAILS D
                   JOIN BCS_SUPP_SITE_ITEM SI ON SI.ITEM_CODE = D.ITEM_CODE AND SI.SUPP_CODE = A.SUPP_CODE AND SI.SITE_CODE = :p_site
                  WHERE D.ENQ_NO = A.ENQ_NO) AS CNT
           FROM BCS_ENQUIRY_SUPPLIER A JOIN BCS_SUPPLIER B ON B.SUPP_CODE = A.SUPP_CODE
          WHERE A.ENQ_NO = :p_enq AND NVL(B.BLACK_LIST, 'N') = 'N'
          ORDER BY A.ID",
        [':p_enq' => $enqNo, ':p_site' => $site]
    ) ?: []);
}

/** The whole enquiry for the page: {enquiry, items, suppliers}. */
function eppEnqLoad(string $enqNo): ?array
{
    $e = eppEnqRow($enqNo);
    if (!$e) {
        return null;
    }
    $site = trim((string)$e['SITE_CODE']);
    $items = eppEnqItems($enqNo, $site);
    return [
        'enquiry' => [
            'enqNo'       => trim((string)$e['ENQ_NO']),
            'site'        => $site,
            'itemSer'     => trim((string)$e['ITEM_SER']),
            'itemSerName' => trim((string)$e['SER_DESCR']),
            'validUpto'   => (string)$e['VALID_ISO'],
            'siteDlv'     => trim((string)$e['SITE_CODE_DLV']),
            'remarks'     => trim((string)$e['REMARKS']),
            'enqDate'     => (string)$e['ENQ_ISO'],
            'createdBy'   => trim((string)$e['EMP_NAME']),
            'status'      => $e['STATUS'],
            'statusText'  => EPP_ENQ_STATUS[$e['STATUS']] ?? $e['STATUS'],
        ],
        'items'     => $items,
        'suppliers' => eppEnqSuppliers($enqNo, $site),
    ];
}

/** Asks the site's active, not black-listed suppliers of the item who aren't asked yet. */
function eppEnqAddSuppliers(string $enqNo, string $itemCode, string $site): void
{
    $b = [':p_enq' => $enqNo, ':p_item' => $itemCode, ':p_site' => $site];
    eppTaskExec(
        "INSERT INTO BCS_ENQUIRY_SUPPLIER (ENQ_NO, SUPP_CODE)
         SELECT DISTINCT :p_enq, SI.SUPP_CODE
           FROM BCS_SUPP_SITE_ITEM SI JOIN BCS_SUPPLIER S ON S.SUPP_CODE = SI.SUPP_CODE
          WHERE SI.ITEM_CODE = :p_item AND SI.SITE_CODE = :p_site
            AND S.STATUS = 'A' AND NVL(S.BLACK_LIST, 'N') = 'N'
            AND SI.SUPP_CODE NOT IN (SELECT X.SUPP_CODE FROM BCS_ENQUIRY_SUPPLIER X WHERE X.ENQ_NO = :p_enq)",
        $b
    );
}

/** Indent filter of the enquiry: confirmed open indents of its item series and delivery site. */
const EPP_ENQ_INDENTS = "SELECT N.IND_NO FROM BCS_INDENT N
                          WHERE N.CONFIRMED = 'Y' AND N.STATUS = 'O' AND N.ITEM_SER = :p_ser AND N.SITE_CODE_DEL = :p_dlv";

/**
 * Items of the open indents (not in the enquiry yet), quantity summed and earliest required date,
 * with the site's min / max order quantity: [...].
 */
function eppEnqIndentItems(array $enq): array
{
    return array_map(fn($r) => [
        'itemCode' => trim((string)$r['ITEM_CODE']),
        'descr'    => trim((string)$r['DESCR']),
        'reqDate'  => (string)$r['REQ_ISO'],
        'quantity' => (string)$r['QTY'],
        'minQty'   => (float)$r['MIN_Q'],
        'maxQty'   => (float)$r['MAX_Q'],
    ], multiRec(
        "SELECT A.ITEM_CODE, B.DESCR, TO_CHAR(MIN(A.REQ_DATE), 'YYYY-MM-DD') AS REQ_ISO, TO_CHAR(SUM(A.QUANTITY)) AS QTY,
                NVL(MAX(C.MIN_ORDER_QTY), 0) AS MIN_Q, NVL(MAX(C.MAX_ORDER_QTY), 0) AS MAX_Q
           FROM BCS_INDENT_DETAILS A
           JOIN BCS_ITEM B ON B.ITEM_CODE = A.ITEM_CODE
           JOIN BCS_SITE_ITEMS C ON C.ITEM_CODE = A.ITEM_CODE AND C.SITE_CODE = :p_site
          WHERE A.IND_NO IN (" . EPP_ENQ_INDENTS . ")
            AND A.ITEM_CODE NOT IN (SELECT X.ITEM_CODE FROM BCS_ENQUIRY_DETAILS X WHERE X.ENQ_NO = :p_enq)
          GROUP BY A.ITEM_CODE, B.DESCR
          ORDER BY B.DESCR",
        [
            ':p_site' => trim((string)$enq['SITE_CODE']), ':p_ser' => trim((string)$enq['ITEM_SER']),
            ':p_dlv' => trim((string)$enq['SITE_CODE_DLV']), ':p_enq' => trim((string)$enq['ENQ_NO']),
        ]
    ) ?: []);
}

/** The site's active items of the series not in the enquiry yet: [{value, label}]. */
function eppEnqSiteItems(array $enq): array
{
    return array_map(fn($r) => ['value' => trim((string)$r['V']), 'label' => trim((string)$r['V']) . ' - ' . trim((string)$r['D'])], multiRec(
        "SELECT S.ITEM_CODE AS V, I.DESCR AS D
           FROM BCS_SITE_ITEMS S JOIN BCS_ITEM I ON I.ITEM_CODE = S.ITEM_CODE
          WHERE S.SITE_CODE = :p_site AND S.STATUS = 'A' AND S.ITEM_SER = :p_ser
            AND S.ITEM_CODE NOT IN (SELECT X.ITEM_CODE FROM BCS_ENQUIRY_DETAILS X WHERE X.ENQ_NO = :p_enq)
          ORDER BY I.DESCR",
        [':p_site' => trim((string)$enq['SITE_CODE']), ':p_ser' => trim((string)$enq['ITEM_SER']), ':p_enq' => trim((string)$enq['ENQ_NO'])]
    ) ?: []);
}

/** Adds one item to the enquiry (unit of the site's item) and asks its suppliers. */
function eppEnqInsertItem(array $enq, string $itemCode, string $qty, string $reqDate): void
{
    $site = trim((string)$enq['SITE_CODE']);
    $b = [
        ':p_enq' => trim((string)$enq['ENQ_NO']), ':p_item' => $itemCode, ':p_qty' => $qty, ':p_req' => $reqDate,
        ':p_dlv' => trim((string)$enq['SITE_CODE_DLV']), ':p_site' => $site,
    ];
    eppTaskExec(
        "INSERT INTO BCS_ENQUIRY_DETAILS (ENQ_NO, ITEM_CODE, QUANTITY, UNIT, REQ_DATE, SITE_CODE_DLV, STATUS, STATUS_DATE)
         VALUES (:p_enq, :p_item, TO_NUMBER(:p_qty, '999999999D999', 'NLS_NUMERIC_CHARACTERS=''.,'''),
                 (SELECT MAX(U.UNIT) FROM BCS_SITE_ITEMS U WHERE U.ITEM_CODE = :p_item AND U.SITE_CODE = :p_site),
                 TO_DATE(:p_req, 'YYYY-MM-DD'), :p_dlv, 'O', SYSDATE)",
        $b
    );
    eppEnqAddSuppliers(trim((string)$enq['ENQ_NO']), $itemCode, $site);
}

/** Before deciding an "enquiry" task: the enquiry must be pending and at the login site. Stops otherwise. */
function eppEnqCheckDecide(string $enqNo): void
{
    $enq = eppEnqRow($enqNo);
    if (!$enq) {
        apiResponse(false, "This enquiry no longer exists.", null, 404);
    }
    if ($enq['STATUS'] !== 'T') {
        $what = EPP_ENQ_STATUS[$enq['STATUS']] ?? $enq['STATUS'];
        apiResponse(false, "This enquiry is {$what}, not pending authorization.", null, 409);
    }
    $site = trim((string)$enq['SITE_CODE']);
    if ($site !== eppTaskSite()) {
        apiResponse(false, "This enquiry belongs to {$site}. Please choose that company to authorize it.", null, 400);
    }
    if (trim((string)($_SESSION['epp_context']['year'] ?? '')) === '') {
        apiResponse(false, "Please choose the EPP year first.", null, 400);
    }
}

/**
 * The "enquiry" task was decided. Reject ('X'): back to New. Authorize ('C'): one quotation per
 * supplier with the items it supplies at the site (rate 0) and an "enq_quot" task each; the enquiry
 * is Open and confirmed. Runs inside the caller's transaction.
 */
function eppEnqDecided(string $enqNo, string $decision, string $empCode): void
{
    $enq = eppEnqRow($enqNo);
    if (!$enq) {
        return;
    }
    $by = mb_substr(mb_strtoupper($empCode), 0, 10);
    if ($decision !== 'C') {
        $b = [':p_by' => $by, ':p_enq' => $enqNo];
        eppTaskExec(
            "UPDATE BCS_ENQUIRY SET EMP_CODE_APRV = :p_by, STATUS = 'N', STATUS_DATE = SYSDATE, CONFIRMED = 'N', CONFIRMED_DATE = SYSDATE
              WHERE ENQ_NO = :p_enq",
            $b
        );
        return;
    }

    $site = trim((string)$enq['SITE_CODE']);
    $ser = trim((string)$enq['ITEM_SER']);
    $year = trim((string)($_SESSION['epp_context']['year'] ?? ''));
    foreach (eppEnqSuppliers($enqNo, $site) as $s) {
        if ($s['itemCount'] < 1) {
            continue; // nothing to quote
        }
        $no = multiRec(
            "SELECT utility_proc.get_tranId(:p_site, :p_yr, 'SQ') AS QNO FROM DUAL",
            [':p_site' => $site, ':p_yr' => $year]
        );
        $quotNo = trim((string)($no[0]['QNO'] ?? ''));
        if ($quotNo === '') {
            throw new RuntimeException("utility_proc.get_tranId('{$site}', '{$year}', 'SQ') returned no quotation number");
        }
        $qb = [
            ':p_q' => $quotNo, ':p_enq' => $enqNo, ':p_supp' => $s['suppCode'], ':p_site' => $site, ':p_ser' => $ser,
            ':p_rem' => mb_strtoupper(trim((string)$enq['REMARKS'])), ':p_by' => $by,
        ];
        eppTaskExec(
            "INSERT INTO BCS_ENQUIRY_QUOTS (QUOT_NO, QUOT_DATE, ENQ_NO, SUPP_CODE, VALID_UPTO, STATUS, STATUS_DATE, SITE_CODE, ITEM_SER,
                                            REMARKS, CHG_ON, CHG_BY)
             VALUES (:p_q, SYSDATE, :p_enq, :p_supp, NULL, 'O', SYSDATE, :p_site, :p_ser, :p_rem, SYSDATE, :p_by)",
            $qb
        );
        $db = [':p_q' => $quotNo, ':p_enq' => $enqNo, ':p_supp' => $s['suppCode'], ':p_site' => $site];
        eppTaskExec(
            "INSERT INTO BCS_ENQ_QUOTS_DETAILS (QUOT_NO, ITEM_CODE, RATE, QUANTITY, UNIT)
             SELECT :p_q, D.ITEM_CODE, 0, D.QUANTITY,
                    (SELECT MAX(U.UNIT) FROM BCS_SITE_ITEMS U WHERE U.ITEM_CODE = D.ITEM_CODE AND U.SITE_CODE = :p_site)
               FROM BCS_ENQUIRY_DETAILS D
              WHERE D.ENQ_NO = :p_enq
                AND D.ITEM_CODE IN (SELECT SI.ITEM_CODE FROM BCS_SUPP_SITE_ITEM SI WHERE SI.SUPP_CODE = :p_supp AND SI.SITE_CODE = :p_site)
              ORDER BY D.ID",
            $db
        );
        $taskId = eppTaskRaise(EPP_ENQ_QUOT_TASK, $quotNo, "ENQ : {$enqNo}, {$s['suppCode']} - {$s['name']}", $empCode);
        if ($taskId !== null) {
            // The task list groups these by item series (as the old generateTask's TASK_GRP_DESC).
            $tb = [':p_g' => $ser, ':p_id' => $taskId];
            eppTaskExec("UPDATE BCS_USER_TASKS SET TASK_GRP_DESC = :p_g WHERE ID = TO_NUMBER(:p_id)", $tb);
        }
    }
    $b = [':p_by' => $by, ':p_enq' => $enqNo];
    eppTaskExec(
        "UPDATE BCS_ENQUIRY SET EMP_CODE_APRV = :p_by, STATUS = 'O', STATUS_DATE = SYSDATE, CONFIRMED = 'Y', CONFIRMED_DATE = SYSDATE
          WHERE ENQ_NO = :p_enq",
        $b
    );
}
