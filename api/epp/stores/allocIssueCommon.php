<?php
/*
 * EPP > Stores > Transaction > Allocation Issue (old item_issue_item.php): the confirmed issues of allocation orders,
 * read-only, with their prints (printAllocOrder.php). An issue is a BCS_ITEM_ISSUE row (see allocOrderCommon.php) and
 * its lots, BCS_ITEM_ISSUE_DET rows with ISSUE_ID set.
 *
 * Shown as the old page: the picker lists the site's issues of orders made in the chosen year; an issue shows its
 * order's header and the order lines it issued (ordered and issued quantity).
 */

require_once __DIR__ . "/allocOrderCommon.php";

const EPP_ALI_PROC = 'item_issue_item.php';
const EPP_ALI_SCREEN = 'Allocation Issue';

/** Users with Allocation Issue or Allocation Order in their menu, or with the "item_issue" task; stops otherwise. */
function eppAliAccess(string $empCode): void
{
    $menu = multiRec(
        "SELECT 1 AS OK
           FROM BCS_USER_RIGHTS B
           JOIN BCS_PROFILE_MENU C ON C.PROFILE_ID = B.PROFILE_ID AND C.STATUS = 'A'
           JOIN BCS_SUBMENU F ON F.ID = C.SUB_MENU_ID AND F.STATUS = 'A'
          WHERE TRIM(B.USER_CODE) = :p_emp_code AND NVL(B.STATUS, 'A') = 'A'
            AND (LOWER(TRIM(F.PROC)) LIKE :p_proc1 OR LOWER(TRIM(F.PROC)) LIKE :p_proc2)
            AND ROWNUM = 1",
        [':p_emp_code' => $empCode, ':p_proc1' => EPP_ALI_PROC . '%', ':p_proc2' => EPP_ALO_PROC . '%']
    );
    if (!empty($menu)) {
        return;
    }
    $master = eppTaskMaster(EPP_ALO_TASK);
    if ($master && eppTaskHasProfile((string)$master['ID'], $empCode)) {
        return;
    }
    apiResponse(false, "You don't have access to " . EPP_ALI_SCREEN . ".", null, 403);
}

/** The picker: the site's issues of orders made in the chosen year, latest first. */
function eppAliList(string $site): array
{
    [, $fr, $to] = eppAdiYear();
    if ($fr === '' || $to === '') {
        return [];
    }
    return array_map(fn($r) => [
        'value' => (string)$r['ID'],
        'label' => 'Issue No ' . $r['ID'] . ', Order No ' . $r['ORDER_ID'] . ', ' . trim((string)$r['ITEM_SER']) . ', '
            . $r['DT'] . ', ' . trim((string)$r['REMARKS']),
    ], multiRec(
        "SELECT I.ID, I.ORDER_ID, O.ITEM_SER, TO_CHAR(I.ISSUE_DATE, 'DD-Mon-YYYY') AS DT, O.REMARKS
           FROM BCS_ITEM_ISSUE I
           JOIN BCS_ITEM_ORDER O ON O.ID = I.ORDER_ID
          WHERE O.SITE_CODE = :p_site AND O.ORD_DATE BETWEEN TO_DATE(:p_fr, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD')
          ORDER BY I.ID DESC",
        [':p_site' => $site, ':p_fr' => $fr, ':p_to' => $to]
    ) ?: []);
}

/** The site's issues made in a month (the toggle list), latest first. */
function eppAliMonth(string $site, string $month): array
{
    $num = fn($v) => eppPoNumText($v) ?: '0';
    return array_map(fn($r) => [
        'id'       => (string)$r['ID'],
        'orderId'  => (string)$r['ORDER_ID'],
        'date'     => (string)$r['DT'],
        'itemSer'  => trim((string)$r['ITEM_SER']),
        'customer' => trim((string)($r['CUST'] ?? '')),
        'remarks'  => trim((string)$r['REMARKS']),
        'refNo'    => trim((string)$r['REF_NO']),
        'qty'      => $num($r['QTY']),
        'amount'   => $num($r['AMT']),
        'madeBy'   => trim((string)($r['BY_NAME'] ?? '')),
    ], multiRec(
        "SELECT I.ID, I.ORDER_ID, TO_CHAR(I.ISSUE_DATE, 'YYYY-MM-DD') AS DT, O.ITEM_SER, O.REMARKS, I.REF_NO,
                (SELECT MAX(C.CUST_NAME) FROM BCS_CUSTOMER C WHERE C.CUST_CODE = O.CUST_CODE) AS CUST,
                (SELECT TO_CHAR(NVL(SUM(D.QUANTITY), 0), 'TM9', 'NLS_NUMERIC_CHARACTERS=''.,''')
                   FROM BCS_ITEM_ISSUE_DET D WHERE D.ISSUE_ID = I.ID) AS QTY,
                TO_CHAR(NVL(I.NET_AMT, 0), 'TM9', 'NLS_NUMERIC_CHARACTERS=''.,''') AS AMT,
                NVL(GET_EMP_NAME(I.CHG_BY), I.CHG_BY) AS BY_NAME
           FROM BCS_ITEM_ISSUE I
           JOIN BCS_ITEM_ORDER O ON O.ID = I.ORDER_ID
          WHERE O.SITE_CODE = :p_site AND TRUNC(I.ISSUE_DATE, 'MM') = TO_DATE(:p_mon, 'YYYY-MM')
          ORDER BY I.ISSUE_DATE DESC, I.ID DESC",
        [':p_site' => $site, ':p_mon' => $month]
    ) ?: []);
}

/**
 * One issue of the site: { issue, lines }, or null.
 *   issue: { id, orderId, orderDate, date, itemSer, itemSerName, custCode, custName, remarks, gift, refNo, amount,
 *            madeBy }
 *   lines: [{ id, empCode, empName, itemCode, descr, remarks, ordered, issued, amount, unit }] (order lines it issued)
 */
function eppAliLoad(string $id, string $site): ?array
{
    if (!ctype_digit($id)) {
        return null;
    }
    $t = fn($v) => trim((string)$v);
    $rows = multiRec(
        "SELECT I.ID, I.ORDER_ID, TO_CHAR(I.ISSUE_DATE, 'YYYY-MM-DD') AS DT, I.REF_NO,
                TO_CHAR(NVL(I.NET_AMT, 0), 'TM9', 'NLS_NUMERIC_CHARACTERS=''.,''') AS AMT,
                NVL(GET_EMP_NAME(I.CHG_BY), I.CHG_BY) AS BY_NAME
           FROM BCS_ITEM_ISSUE I WHERE I.ID = TO_NUMBER(:p_id)",
        [':p_id' => $id]
    );
    $s = $rows[0] ?? null;
    $o = $s ? eppAloRow((string)$s['ORDER_ID']) : null;
    if (!$o || $t($o['SITE_CODE']) !== $site) {
        return null;
    }

    $lines = multiRec(
        "SELECT D.ID, D.EMP_CODE, D.ITEM_CODE, D.REMARKS,
                TO_CHAR(D.QUANTITY, 'TM9', 'NLS_NUMERIC_CHARACTERS=''.,''') AS ORD_QTY,
                TO_CHAR(SUM(X.QUANTITY), 'TM9', 'NLS_NUMERIC_CHARACTERS=''.,''') AS ISS_QTY,
                TO_CHAR(SUM(NVL(X.AMOUNT, 0)), 'TM9', 'NLS_NUMERIC_CHARACTERS=''.,''') AS AMT,
                MAX(E.EMP_FNAME || ' ' || E.EMP_LNAME) AS NM, MAX(T.DESCR) AS DESCR,
                (SELECT MAX(U.UNIT) FROM BCS_SITE_ITEMS U WHERE U.ITEM_CODE = D.ITEM_CODE AND U.SITE_CODE = :p_site) AS UNIT
           FROM BCS_ITEM_ISSUE_DET X
           JOIN BCS_ITEM_ORDER_DET D ON D.ID = X.ORDER_DET_ID
           LEFT JOIN BCS_EMPLOYEE E ON E.EMP_CODE = D.EMP_CODE
           LEFT JOIN BCS_ITEM T ON T.ITEM_CODE = D.ITEM_CODE
          WHERE X.ISSUE_ID = TO_NUMBER(:p_id)
          GROUP BY D.ID, D.EMP_CODE, D.ITEM_CODE, D.REMARKS, D.QUANTITY
          ORDER BY D.ID",
        [':p_id' => $id, ':p_site' => $site]
    ) ?: [];

    return [
        'issue' => [
            'id'          => (string)$s['ID'],
            'orderId'     => (string)$o['ID'],
            'orderDate'   => (string)$o['DT_ISO'],
            'date'        => (string)$s['DT'],
            'itemSer'     => $t($o['ITEM_SER']),
            'itemSerName' => $t($o['SER_NAME'] ?? ''),
            'custCode'    => $t($o['CUST_CODE']),
            'custName'    => $t($o['CUST_NAME'] ?? ''),
            'remarks'     => $t($o['REMARKS']),
            'gift'        => $o['GIFT'] === 'Y',
            'refNo'       => $t($s['REF_NO']),
            'amount'      => eppPoNumText($s['AMT']) ?: '0',
            'madeBy'      => $t($s['BY_NAME'] ?? ''),
        ],
        'lines' => array_map(fn($r) => [
            'id'       => (string)$r['ID'],
            'empCode'  => $t($r['EMP_CODE']),
            'empName'  => $t(preg_replace('/\s+/', ' ', (string)$r['NM'])),
            'itemCode' => $t($r['ITEM_CODE']),
            'descr'    => $t(preg_replace('/\s+/', ' ', (string)$r['DESCR'])),
            'remarks'  => $t($r['REMARKS']),
            'ordered'  => eppPoNumText($r['ORD_QTY']) ?: '0',
            'issued'   => eppPoNumText($r['ISS_QTY']) ?: '0',
            'amount'   => eppPoNumText($r['AMT']) ?: '0',
            'unit'     => $t($r['UNIT']),
        ], $lines),
    ];
}
