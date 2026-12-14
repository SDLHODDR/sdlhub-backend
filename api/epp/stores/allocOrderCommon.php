<?php
/*
 * EPP > Stores > Transaction > Allocation Order (old item_issue.php / item_issue_sv.php / item_issue_details.php /
 * reports/pdfReport/item_issue.php): marketing inputs given out to employees (or sent to a customer) from the site's
 * stock, with the issue sent on to SFM (TeamSDL).
 *
 *   BCS_ITEM_ORDER        the order: ID (trigger), ORD_DATE (the day it was made), SITE_CODE, ITEM_SER, REF_SER 'A-ISS',
 *                         CUST_CODE (optional), CUST_DLVADDR_ID (the customer's delivery address), REMARKS (100),
 *                         GIFT_ITEM Y/N (gifts are not sent to SFM), STATUS N new / T sent (to issue) / C closed,
 *                         CHG_ON / CHG_BY.
 *   BCS_ITEM_ORDER_DET    its lines: ID (trigger), ORDER_ID, EMP_CODE, ITEM_CODE, QUANTITY (2 decimals), REMARKS (100),
 *                         LR_NO, LR_DATE, DIVSN (the employee's SFM division, set at issue).
 *   BCS_ITEM_ORDER_ADDR   an employee's delivery address on the order (one per employee): ORDER_ID, EMP_CODE, ADDRESS (500).
 *   BCS_ITEM_ISSUE_DET    lots given to a line: ORDER_DET_ID, LOT_NO, BIN_NO, QUANTITY, RATE (lot cost rate), AMOUNT,
 *                         LOC_CODE (the item's approved location), UNIT, ISSUE_ID (null while only allocated), REF_NO (the
 *                         employee's outward reference when there is no customer).
 *   BCS_ITEM_ISSUE        one confirmed issue: ID (trigger), ORDER_ID, ISSUE_DATE, NET_AMT, CONFIRMED Y, CONF_DATE,
 *                         REF_NO (the customer's outward reference), CHG_ON / CHG_BY.
 *
 * Flow, as the old page: save the header (item series, customer + delivery address, remark, gift), add lines
 * (employee, item, quantity, remark, LR no / date, address) one by one or from a CSV, Send For Authorization (task
 * "item_issue", STATUS T; every item must be in SFM's item master unless it is a gift). From the task: pick an item and
 * give its order lines quantities from a lot / bin with stock today; Confirm Issue issues the allocated stock
 * (alloct_stock_bal + upd_stock_bal, 'A-ISS'), records the issue, takes outward references (one for the customer, or
 * one per employee) and, unless a gift, sends it to SFM. When everything ordered is issued the order closes with its
 * task; otherwise the task stays open for the rest. Close Order closes it early; Reject sends it back to New.
 *
 * Not carried over from the old page:
 * - lines, allocations and issues are checked on the server (quantities above 0, up to what's left on the line and
 *   in the bin, an employee / item of the order's site and series); a line or allocation can't be added once sent;
 * - the CSV upload put the LR no into the address; it is now all-or-nothing with each bad row reported;
 * - the stock shown for a bin subtracted everything ever issued on the order; it now subtracts what is allocated
 *   (not yet issued) on all orders;
 * - "Authorize" in the task closed it without issuing; Reject is refused once something is issued (Close Order then);
 * - SFM is written on its own connection after the issue is saved: if SFM fails the issue stays and the error is shown
 *   (the old page wrote both in one transaction through a database link);
 * - the employee letter's commercial value was the last line's amount; it is now the employee's total;
 * - a missing employee reference was generated while printing; it is now always taken on Confirm Issue.
 */

require_once __DIR__ . "/adjIssueCommon.php"; // eppAdi* helpers (site, year, dates, lots), eppPurPlsql, eppPoNumText, eppTask*

const EPP_ALO_PROC = 'item_issue.php';
const EPP_ALO_SCREEN = 'Allocation Order';
const EPP_ALO_TASK = 'item_issue';
const EPP_ALO_REF = 'A-ISS';
const EPP_ALO_MAX = ['remarks' => 100, 'lineRemarks' => 100, 'lrNo' => 30, 'address' => 500];
const EPP_ALO_STATUS = ['N' => 'New', 'T' => 'Pending Issue', 'C' => 'Closed'];
// The old print's signatory per SFM division (its signature images aren't carried over).
const EPP_ALO_SIGNATORY = ['VR' => 'Kedar S. Palwankar', 'VT' => 'Rajaram Pawar', 'VI' => 'Milind Dhumne'];
const EPP_ALO_DIVISIONS = [
    'VR' => 'Vikram', 'VT' => 'Vikrant', 'SDL' => 'All India', 'SDL1' => 'Srilanka', 'SHL' => 'SHL-India',
    'SHL1' => 'SHL-Srilanka', 'SDL2' => 'SDL-Nepal', 'VS' => 'Vistaar', 'SDL3' => 'SDLIndia-VR', 'SDL4' => 'SDLIndia-VT',
    'VI' => 'Vismay',
];

/** 'edit' for users with the screen, 'view' for users of the task; stops otherwise. */
function eppAloAccess(string $empCode, bool $needEdit = false): string
{
    return eppItemAccess($empCode, EPP_ALO_PROC, EPP_ALO_SCREEN, EPP_ALO_TASK, $needEdit);
}

/** A quantity with up to 2 decimals above 0, or ''. */
function eppAloQty($value): string
{
    $v = trim((string)$value);
    if (!preg_match('/^\d{1,11}(\.\d{1,2})?$/', $v) || (float)$v <= 0) {
        return '';
    }
    return $v;
}

/** The site's active customers (stockists / traders, not blacklisted): [{value, label}]. */
function eppAloCustomers(string $site): array
{
    return array_map(fn($r) => [
        'value' => trim((string)$r['CUST_CODE']),
        'label' => trim((string)$r['CUST_CODE']) . ' - ' . trim((string)$r['CUST_NAME']),
    ], multiRec(
        "SELECT S.CUST_CODE, C.CUST_NAME
           FROM BCS_SITE_CUSTOMER S JOIN BCS_CUSTOMER C ON C.CUST_CODE = S.CUST_CODE
          WHERE S.SITE_CODE = :p_site AND C.CUST_TYPE IN ('S', 'T') AND C.STATUS = 'A' AND NVL(C.BLACK_LISTED, 'N') = 'N'
          ORDER BY C.CUST_NAME",
        [':p_site' => $site]
    ) ?: []);
}

/** A customer's addresses: [{value (ID), label}]. */
function eppAloCustAddrs(string $cust): array
{
    if ($cust === '') {
        return [];
    }
    return array_map(function ($r) {
        $parts = array_filter(array_map(fn($c) => trim((string)$c), [$r['ADDR1'], $r['ADDR2'], $r['ADDR3'], $r['CITY']]));
        $pin = trim((string)$r['PIN']);
        return [
            'value' => (string)$r['ID'],
            'label' => implode(', ', $parts) . ($pin !== '' ? " - {$pin}" : '') . (trim((string)$r['BILL']) === 'Y' ? ' (billing)' : ''),
        ];
    }, multiRec(
        "SELECT ID, ADDR1, ADDR2, ADDR3, CITY, PIN, BILL_ADDR_FLAG AS BILL FROM BCS_CUSTOMER_ADDR WHERE CUST_CODE = :p_c ORDER BY ID",
        [':p_c' => $cust]
    ) ?: []);
}

/** Active employees: [{value, label}]. */
function eppAloEmployees(): array
{
    return array_map(fn($r) => [
        'value' => trim((string)$r['EMP_CODE']),
        'label' => trim((string)$r['EMP_CODE']) . ' - ' . trim(preg_replace('/\s+/', ' ', (string)$r['NM'])),
    ], multiRec(
        "SELECT EMP_CODE, EMP_FNAME || ' ' || EMP_LNAME AS NM FROM BCS_EMPLOYEE WHERE STATUS = 'A' ORDER BY 2"
    ) ?: []);
}

/** The site's items of the series: [{value, label}]. */
function eppAloItems(string $site, string $series): array
{
    return array_map(fn($r) => [
        'value' => trim((string)$r['ITEM_CODE']),
        'label' => trim((string)$r['ITEM_CODE']) . ' - ' . trim((string)$r['DESCR']),
    ], multiRec(
        "SELECT S.ITEM_CODE, I.DESCR
           FROM BCS_SITE_ITEMS S JOIN BCS_ITEM I ON I.ITEM_CODE = S.ITEM_CODE
          WHERE S.SITE_CODE = :p_site AND S.ITEM_SER = :p_ser AND S.STATUS = 'A'
          ORDER BY I.DESCR",
        [':p_site' => $site, ':p_ser' => $series]
    ) ?: []);
}

/** The site's orders of the chosen year for the picker, latest first: [{value, label}]. */
function eppAloList(string $site): array
{
    [, $fr, $to] = eppAdiYear();
    if ($fr === '' || $to === '') {
        return [];
    }
    return array_map(fn($r) => [
        'value' => (string)$r['ID'],
        'label' => 'Order No ' . $r['ID'] . ' - ' . trim((string)$r['ITEM_SER']) . ' - ' . $r['DT'] . ' - ' . trim((string)$r['REMARKS']),
    ], multiRec(
        "SELECT ID, ITEM_SER, TO_CHAR(ORD_DATE, 'DD-Mon-YYYY') AS DT, REMARKS
           FROM BCS_ITEM_ORDER
          WHERE SITE_CODE = :p_site AND ORD_DATE BETWEEN TO_DATE(:p_fr, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD')
          ORDER BY ID DESC",
        [':p_site' => $site, ':p_fr' => $fr, ':p_to' => $to]
    ) ?: []);
}

/** The site's orders of a month (the list), latest first. */
function eppAloMonth(string $site, string $month): array
{
    return array_map(fn($r) => [
        'id'         => (string)$r['ID'],
        'date'       => (string)$r['DT'],
        'itemSer'    => trim((string)$r['ITEM_SER']),
        'customer'   => trim((string)($r['CUST'] ?? '')),
        'remarks'    => trim((string)$r['REMARKS']),
        'lines'      => (int)$r['LINES'],
        'ordered'    => eppPoNumText($r['ORD_QTY']) ?: '0',
        'issued'     => eppPoNumText($r['ISS_QTY']) ?: '0',
        'madeBy'     => trim((string)($r['BY_NAME'] ?? '')),
        'status'     => trim((string)$r['ST']),
        'statusText' => EPP_ALO_STATUS[trim((string)$r['ST'])] ?? trim((string)$r['ST']),
    ], multiRec(
        "SELECT O.ID, TO_CHAR(O.ORD_DATE, 'YYYY-MM-DD') AS DT, O.ITEM_SER, O.REMARKS, NVL(TRIM(O.STATUS), 'N') AS ST,
                (SELECT MAX(C.CUST_NAME) FROM BCS_CUSTOMER C WHERE C.CUST_CODE = O.CUST_CODE) AS CUST,
                (SELECT COUNT(*) FROM BCS_ITEM_ORDER_DET D WHERE D.ORDER_ID = O.ID) AS LINES,
                (SELECT TO_CHAR(NVL(SUM(D.QUANTITY), 0), 'TM9', 'NLS_NUMERIC_CHARACTERS=''.,''')
                   FROM BCS_ITEM_ORDER_DET D WHERE D.ORDER_ID = O.ID) AS ORD_QTY,
                (SELECT TO_CHAR(NVL(SUM(I.QUANTITY), 0), 'TM9', 'NLS_NUMERIC_CHARACTERS=''.,''')
                   FROM BCS_ITEM_ISSUE_DET I JOIN BCS_ITEM_ORDER_DET D ON D.ID = I.ORDER_DET_ID
                  WHERE D.ORDER_ID = O.ID AND I.ISSUE_ID IS NOT NULL) AS ISS_QTY,
                NVL(GET_EMP_NAME(O.CHG_BY), O.CHG_BY) AS BY_NAME
           FROM BCS_ITEM_ORDER O
          WHERE O.SITE_CODE = :p_site AND TRUNC(O.ORD_DATE, 'MM') = TO_DATE(:p_mon, 'YYYY-MM')
          ORDER BY O.ORD_DATE DESC, O.ID DESC",
        [':p_site' => $site, ':p_mon' => $month]
    ) ?: []);
}

/** The order's header row, or null. */
function eppAloRow(string $id): ?array
{
    if (!ctype_digit($id)) {
        return null;
    }
    $rows = multiRec(
        "SELECT O.ID, O.SITE_CODE, O.ITEM_SER, O.CUST_CODE, O.CUST_DLVADDR_ID, O.REMARKS, NVL(TRIM(O.GIFT_ITEM), 'N') AS GIFT,
                NVL(TRIM(O.STATUS), 'N') AS STATUS, TO_CHAR(O.ORD_DATE, 'YYYY-MM-DD') AS DT_ISO, O.CHG_BY,
                NVL(GET_EMP_NAME(O.CHG_BY), O.CHG_BY) AS BY_NAME,
                (SELECT MAX(C.CUST_NAME) FROM BCS_CUSTOMER C WHERE C.CUST_CODE = O.CUST_CODE) AS CUST_NAME,
                (SELECT MAX(S.DESCR) FROM BCS_ITEMSER S WHERE S.ITEM_SER = O.ITEM_SER) AS SER_NAME
           FROM BCS_ITEM_ORDER O
          WHERE O.ID = TO_NUMBER(:p_id)",
        [':p_id' => $id]
    );
    return $rows[0] ?? null;
}

/** The order if the site's and still New; stops otherwise. */
function eppAloEditable(string $id, string $site): array
{
    $o = eppAloRow($id);
    if (!$o || trim((string)$o['SITE_CODE']) !== $site) {
        apiResponse(false, "This order wasn't found for the chosen company.", null, 404);
    }
    if ($o['STATUS'] !== 'N') {
        $what = EPP_ALO_STATUS[$o['STATUS']] ?? $o['STATUS'];
        apiResponse(false, "This order is {$what} and can't be changed.", null, 409);
    }
    return $o;
}

/** Locks the order's row for the rest of the transaction. */
function eppAloLock(string $id): void
{
    $b = [':p_id' => $id];
    eppTaskExec("UPDATE BCS_ITEM_ORDER SET ID = ID WHERE ID = TO_NUMBER(:p_id)", $b);
}

/** The order's lines with what is issued / allocated (raw numbers as text). */
function eppAloRawLines(string $id): array
{
    $n = fn($c) => "TO_CHAR({$c}, 'TM9', 'NLS_NUMERIC_CHARACTERS=''.,''')";
    return multiRec(
        "SELECT D.ID, D.EMP_CODE, D.ITEM_CODE, D.REMARKS, D.LR_NO, TO_CHAR(D.LR_DATE, 'YYYY-MM-DD') AS LR_DATE, D.DIVSN,
                {$n('D.QUANTITY')} AS QTY,
                (SELECT {$n('NVL(SUM(I.QUANTITY), 0)')} FROM BCS_ITEM_ISSUE_DET I
                  WHERE I.ORDER_DET_ID = D.ID AND I.ISSUE_ID IS NOT NULL) AS ISSUED,
                (SELECT {$n('NVL(SUM(I.QUANTITY), 0)')} FROM BCS_ITEM_ISSUE_DET I
                  WHERE I.ORDER_DET_ID = D.ID AND I.ISSUE_ID IS NULL) AS PENDING
           FROM BCS_ITEM_ORDER_DET D
          WHERE D.ORDER_ID = TO_NUMBER(:p_id)
          ORDER BY D.EMP_CODE, D.ITEM_CODE, D.ID",
        [':p_id' => $id]
    ) ?: [];
}

/** TeamSDL connection, or null when it can't be reached. */
function eppAloTeamCon()
{
    static $con = false;
    if ($con === false) {
        $con = function_exists('db_teamsdl') ? (db_teamsdl() ?: null) : null;
    }
    return $con;
}

/** Runs a statement on TeamSDL without committing; rows for a SELECT, else the rows changed. $out: OUT binds. */
function eppAloTeam(string $sql, array &$binds = [], bool $select = false, array $out = [])
{
    $con = eppAloTeamCon();
    if (!$con) {
        throw new RuntimeException('TeamSDL is not reachable');
    }
    $stmt = oci_parse($con, $sql);
    foreach (array_keys($binds) as $k) {
        oci_bind_by_name($stmt, $k, $binds[$k], in_array($k, $out, true) ? 40 : -1);
    }
    if (!@oci_execute($stmt, OCI_NO_AUTO_COMMIT)) {
        $m = oci_error($stmt)['message'] ?? 'TeamSDL query failed';
        oci_free_statement($stmt);
        throw new RuntimeException($m);
    }
    if (!$select) {
        $n = oci_num_rows($stmt);
        oci_free_statement($stmt);
        return $n;
    }
    $rows = [];
    while ($r = oci_fetch_assoc($stmt)) {
        $rows[] = $r;
    }
    oci_free_statement($stmt);
    return $rows;
}

/** Which of the items are in SFM's item master: [code => true], or null when TeamSDL can't be read. */
function eppAloSfmItems(array $codes): ?array
{
    $codes = array_values(array_unique(array_filter($codes)));
    if (!$codes) {
        return [];
    }
    try {
        $found = [];
        foreach (array_chunk($codes, 200) as $chunk) {
            $b = [];
            foreach ($chunk as $i => $c) {
                $b[":p_i{$i}"] = $c;
            }
            $rows = eppAloTeam(
                "SELECT DISTINCT ITEM_CODE FROM SFM_ITEM_MASTER WHERE ITEM_CODE IN (" . implode(', ', array_keys($b)) . ")",
                $b,
                true
            );
            foreach ($rows as $r) {
                $found[trim((string)$r['ITEM_CODE'])] = true;
            }
        }
        return $found;
    } catch (Throwable $e) {
        error_log("allocOrder SFM item check: " . $e->getMessage());
        return null;
    }
}

/** { order, lines, issues, sfm } for the screen, or null. */
function eppAloLoad(string $id): ?array
{
    $o = eppAloRow($id);
    if (!$o) {
        return null;
    }
    $t = fn($c) => trim((string)$c);
    $site = $t($o['SITE_CODE']);
    $raw = eppAloRawLines($id);

    $codes = array_map(fn($r) => $t($r['ITEM_CODE']), $raw);
    $emps = array_map(fn($r) => $t($r['EMP_CODE']), $raw);
    $names = [];
    foreach (array_chunk(array_values(array_unique(array_merge($codes, $emps))), 300) as $chunk) {
        $b = [];
        foreach ($chunk as $i => $c) {
            $b[":p_c{$i}"] = $c;
        }
        $in = implode(', ', array_keys($b));
        foreach (multiRec(
            "SELECT 'I' AS K, I.ITEM_CODE AS C, I.DESCR AS D,
                    (SELECT MAX(S.UNIT) FROM BCS_SITE_ITEMS S WHERE S.ITEM_CODE = I.ITEM_CODE AND S.SITE_CODE = :p_site) AS U
               FROM BCS_ITEM I WHERE I.ITEM_CODE IN ({$in})
             UNION ALL
             SELECT 'E', E.EMP_CODE, E.EMP_FNAME || ' ' || E.EMP_LNAME, NULL FROM BCS_EMPLOYEE E WHERE E.EMP_CODE IN ({$in})",
            $b + [':p_site' => $site]
        ) ?: [] as $r) {
            $names[$r['K'] . '|' . $t($r['C'])] = [$t(preg_replace('/\s+/', ' ', (string)$r['D'])), $t($r['U'] ?? '')];
        }
    }

    $isGift = $o['GIFT'] === 'Y';
    $sfm = ['checked' => true, 'missing' => []];
    if (!$isGift && $o['STATUS'] === 'N' && $codes) {
        $found = eppAloSfmItems($codes);
        if ($found === null) {
            $sfm = ['checked' => false, 'missing' => []];
        } else {
            $sfm['missing'] = array_values(array_filter(array_unique($codes), fn($c) => !isset($found[$c])));
        }
    }

    $addrs = [];
    foreach (multiRec("SELECT EMP_CODE, ADDRESS FROM BCS_ITEM_ORDER_ADDR WHERE ORDER_ID = TO_NUMBER(:p_id)", [':p_id' => $id]) ?: [] as $r) {
        $addrs[$t($r['EMP_CODE'])] = $t($r['ADDRESS']);
    }

    $issues = array_map(fn($r) => [
        'id'     => (string)$r['ID'],
        'date'   => (string)$r['DT'],
        'refNo'  => $t($r['REF_NO']),
        'amount' => eppPoNumText($r['AMT']) ?: '0',
        'qty'    => eppPoNumText($r['QTY']) ?: '0',
        'madeBy' => $t($r['BY_NAME'] ?? ''),
    ], multiRec(
        "SELECT S.ID, TO_CHAR(S.ISSUE_DATE, 'YYYY-MM-DD') AS DT, S.REF_NO,
                TO_CHAR(NVL(S.NET_AMT, 0), 'TM9', 'NLS_NUMERIC_CHARACTERS=''.,''') AS AMT,
                (SELECT TO_CHAR(NVL(SUM(I.QUANTITY), 0), 'TM9', 'NLS_NUMERIC_CHARACTERS=''.,''')
                   FROM BCS_ITEM_ISSUE_DET I WHERE I.ISSUE_ID = S.ID) AS QTY,
                NVL(GET_EMP_NAME(S.CHG_BY), S.CHG_BY) AS BY_NAME
           FROM BCS_ITEM_ISSUE S WHERE S.ORDER_ID = TO_NUMBER(:p_id)
          ORDER BY S.ID",
        [':p_id' => $id]
    ) ?: []);

    $missing = array_flip($sfm['missing']);
    return [
        'order' => [
            'id'         => (string)$o['ID'],
            'site'       => $site,
            'date'       => (string)$o['DT_ISO'],
            'itemSer'    => $t($o['ITEM_SER']),
            'itemSerName'=> $t($o['SER_NAME'] ?? ''),
            'custCode'   => $t($o['CUST_CODE']),
            'custName'   => $t($o['CUST_NAME'] ?? ''),
            'dlvAddrId'  => $t($o['CUST_DLVADDR_ID']),
            'remarks'    => $t($o['REMARKS']),
            'gift'       => $isGift,
            'madeBy'     => $t($o['BY_NAME'] ?? ''),
            'status'     => $o['STATUS'],
            'statusText' => EPP_ALO_STATUS[$o['STATUS']] ?? $o['STATUS'],
        ],
        'lines' => array_map(function ($r) use ($t, $names, $addrs, $missing) {
            $emp = $t($r['EMP_CODE']);
            $item = $t($r['ITEM_CODE']);
            $qty = (float)$r['QTY'];
            $done = (float)$r['ISSUED'] + (float)$r['PENDING'];
            return [
                'id'        => (string)$r['ID'],
                'empCode'   => $emp,
                'empName'   => $names["E|{$emp}"][0] ?? '',
                'itemCode'  => $item,
                'descr'     => $names["I|{$item}"][0] ?? '',
                'unit'      => $names["I|{$item}"][1] ?? '',
                'remarks'   => $t($r['REMARKS']),
                'quantity'  => eppPoNumText($r['QTY']),
                'issued'    => eppPoNumText($r['ISSUED']) ?: '0',
                'pending'   => eppPoNumText($r['PENDING']) ?: '0',
                'remaining' => number_format(max(0, round($qty - $done, 2)), 2, '.', ''),
                'lrNo'      => $t($r['LR_NO']),
                'lrDate'    => (string)($r['LR_DATE'] ?? ''),
                'divsn'     => $t($r['DIVSN']),
                'address'   => $addrs[$emp] ?? '',
                'notInSfm'  => isset($missing[$item]),
            ];
        }, $raw),
        'issues' => $issues,
        'sfm'    => $sfm,
    ];
}

/**
 * The open "item_issue" task of the order that this user may act on; stops otherwise. Also checks the order is
 * pending issue and of the chosen site.
 */
function eppAloTaskFor(string $taskId, string $empCode, string $id): array
{
    $task = eppTaskLoad($taskId, $empCode);
    if (!$task || $task['group'] !== EPP_ALO_TASK || $task['tranCode'] !== $id) {
        apiResponse(false, "This task isn't for this allocation order.", null, 404);
    }
    if ($task['status'] !== 'O') {
        apiResponse(false, "This task is already closed.", null, 409);
    }
    if (!$task['canDecide']) {
        apiResponse(false, "You can't issue this allocation order.", null, 403);
    }
    $o = eppAloRow($id);
    if (!$o) {
        apiResponse(false, "This allocation order no longer exists.", null, 404);
    }
    if ($o['STATUS'] !== 'T') {
        $what = EPP_ALO_STATUS[$o['STATUS']] ?? $o['STATUS'];
        apiResponse(false, "This allocation order is {$what}, not pending issue.", null, 409);
    }
    $site = trim((string)$o['SITE_CODE']);
    if ($site !== eppTaskSite()) {
        apiResponse(false, "This allocation order is of {$site}. Please choose that company to issue it.", null, 400);
    }
    return $o;
}

/** The item at the site: [unit, approved location]; stops when it isn't the site's. */
function eppAloSiteItem(string $site, string $item): array
{
    $r = multiRec(
        "SELECT UNIT, LOC_CODE_APRV FROM BCS_SITE_ITEMS WHERE ITEM_CODE = :p_item AND SITE_CODE = :p_site",
        [':p_item' => $item, ':p_site' => $site]
    );
    if (!$r) {
        apiResponse(false, "{$item} isn't an item of {$site}.", null, 400);
    }
    return [trim((string)$r[0]['UNIT']), trim((string)$r[0]['LOC_CODE_APRV'])];
}

/** Allocated (not yet issued) quantity of an item's lot / bin on all the site's orders: ["lot|bin" => qty]. */
function eppAloPendingStock(string $site, string $item): array
{
    $out = [];
    foreach (multiRec(
        "SELECT I.LOT_NO, NVL(I.BIN_NO, 'NA') AS BIN, TO_CHAR(SUM(I.QUANTITY), 'TM9', 'NLS_NUMERIC_CHARACTERS=''.,''') AS Q
           FROM BCS_ITEM_ISSUE_DET I
           JOIN BCS_ITEM_ORDER_DET D ON D.ID = I.ORDER_DET_ID
           JOIN BCS_ITEM_ORDER O ON O.ID = D.ORDER_ID
          WHERE I.ISSUE_ID IS NULL AND D.ITEM_CODE = :p_item AND O.SITE_CODE = :p_site
          GROUP BY I.LOT_NO, NVL(I.BIN_NO, 'NA')",
        [':p_item' => $item, ':p_site' => $site]
    ) ?: [] as $r) {
        $out[trim((string)$r['LOT_NO']) . '|' . trim((string)$r['BIN'])] = (float)$r['Q'];
    }
    return $out;
}

/** The item's lots / bins with stock today, less what is allocated: [{lot, bin, balance, allocated, net, ...}]. */
function eppAloItemStock(string $site, string $item, string $loc): array
{
    $pending = eppAloPendingStock($site, $item);
    return array_map(function ($l) use ($pending) {
        $alloc = $pending[$l['lot'] . '|' . $l['bin']] ?? 0;
        return $l + [
            'allocated' => number_format($alloc, 2, '.', ''),
            'net'       => number_format(max(0, round((float)$l['balance'] - $alloc, 3)), 3, '.', ''),
        ];
    }, eppAdiItemLots(date('Y-m-d'), $item, $site, $loc));
}

/** Validates and adds one line (no commit); returns field errors (empty when added). */
function eppAloAddLine(array $o, array $in, ?array $emps = null, ?array $items = null): array
{
    $site = trim((string)$o['SITE_CODE']);
    $emp = mb_strtoupper(trim((string)($in['empCode'] ?? '')));
    $item = mb_strtoupper(trim((string)($in['itemCode'] ?? '')));
    $qty = eppAloQty($in['quantity'] ?? '');
    $remarks = mb_strtoupper(eppAdiText($in['remarks'] ?? ''));
    $lrNo = mb_strtoupper(eppAdiText($in['lrNo'] ?? ''));
    $lrRaw = trim((string)($in['lrDate'] ?? ''));
    $lrDate = $lrRaw === '' ? '' : eppAdiDate($lrRaw);
    $address = mb_strtoupper(eppAdiText($in['address'] ?? ''));

    $emps ??= array_flip(array_column(eppAloEmployees(), 'value'));
    $items ??= array_flip(array_column(eppAloItems($site, trim((string)$o['ITEM_SER'])), 'value'));
    $e = [];
    if ($emp === '') {
        $e['empCode'] = "Please select the employee.";
    } elseif (!isset($emps[$emp])) {
        $e['empCode'] = "{$emp} isn't an active employee.";
    }
    if ($item === '') {
        $e['itemCode'] = "Please select the item.";
    } elseif (!isset($items[$item])) {
        $e['itemCode'] = "{$item} isn't an active item of {$site} in series " . trim((string)$o['ITEM_SER']) . ".";
    }
    if ($qty === '') {
        $e['quantity'] = "Please enter a quantity above 0 (up to 2 decimals).";
    }
    if (mb_strlen($remarks) > EPP_ALO_MAX['lineRemarks']) {
        $e['remarks'] = "The remark can be at most " . EPP_ALO_MAX['lineRemarks'] . " characters.";
    }
    if (mb_strlen($lrNo) > EPP_ALO_MAX['lrNo']) {
        $e['lrNo'] = "The LR no can be at most " . EPP_ALO_MAX['lrNo'] . " characters.";
    }
    if ($lrRaw !== '' && $lrDate === '') {
        $e['lrDate'] = "Please enter a valid LR date.";
    }
    if (mb_strlen($address) > EPP_ALO_MAX['address']) {
        $e['address'] = "The address can be at most " . EPP_ALO_MAX['address'] . " characters.";
    }
    if ($e) {
        return $e;
    }

    $id = (string)$o['ID'];
    $b = [
        ':p_id' => $id, ':p_emp' => $emp, ':p_item' => $item, ':p_qty' => $qty, ':p_rem' => $remarks ?: null,
        ':p_lr' => $lrNo ?: null, ':p_lrdt' => $lrDate ?: null,
    ];
    eppTaskExec(
        "INSERT INTO BCS_ITEM_ORDER_DET (ORDER_ID, EMP_CODE, ITEM_CODE, QUANTITY, REMARKS, LR_NO, LR_DATE, DIVSN)
         VALUES (TO_NUMBER(:p_id), :p_emp, :p_item, " . eppItemNumSql(':p_qty') . ", :p_rem, :p_lr,
                 TO_DATE(:p_lrdt, 'YYYY-MM-DD'), NULL)",
        $b
    );
    if ($address !== '') {
        $b = [':p_id' => $id, ':p_emp' => $emp, ':p_addr' => $address];
        $n = eppTaskExec(
            "UPDATE BCS_ITEM_ORDER_ADDR SET ADDRESS = :p_addr WHERE ORDER_ID = TO_NUMBER(:p_id) AND EMP_CODE = :p_emp",
            $b
        );
        if ($n === 0) {
            $b = [':p_id' => $id, ':p_emp' => $emp, ':p_addr' => $address];
            eppTaskExec("INSERT INTO BCS_ITEM_ORDER_ADDR (ORDER_ID, EMP_CODE, ADDRESS) VALUES (TO_NUMBER(:p_id), :p_emp, :p_addr)", $b);
        }
    }
    return [];
}

/** Department short code (HRMS) of an employee's department, or ''. */
function eppAloDeptShort(string $emp): string
{
    $r = multiRec(
        "SELECT MAX(D.SHORT_CODE) AS S FROM BCS_EMPLOYEE E JOIN HRMSLIVE.HR_DEPARTMENT D ON D.DEPT_CODE = E.DEPT_CODE
          WHERE E.EMP_CODE = :p_emp",
        [':p_emp' => $emp]
    );
    return trim((string)($r[0]['S'] ?? ''));
}

/**
 * Takes an outward reference (BCS_OUTWARD_REF, type LTTR, as the old page) and returns its number:
 * MMYY/SITE/<order maker's department short code>/LTTR/<TRAN_OR_<site>_<year prefix>_SEQ>. Fails when not set up.
 */
function eppAloOutwardRef(string $site, string $deptShort, string $to, string $place, string $remarks, string $empCode): string
{
    [$year] = eppAdiYear();
    $prefix = trim((string)(multiRec("SELECT DOC_PREFIX FROM BCS_ACCT_PERIOD WHERE CODE = :p_y", [':p_y' => $year])[0]['DOC_PREFIX'] ?? ''));
    $seq = strtoupper("TRAN_OR_{$site}_{$prefix}_SEQ");
    if ($prefix === '' || !preg_match('/^TRAN_OR_[A-Z0-9]+_[A-Z0-9]+_SEQ$/', $seq)
        || empty(multiRec("SELECT 1 AS X FROM USER_SEQUENCES WHERE SEQUENCE_NAME = :p_s", [':p_s' => $seq]))) {
        eppAdiFail("Outward reference numbers are not set up for {$site} and this year ({$seq}). Please contact IT.");
    }
    $no = (string)(multiRec("SELECT {$seq}.NEXTVAL AS N FROM DUAL")[0]['N'] ?? '');
    $ref = mb_strtoupper(date('my') . "/{$site}/{$deptShort}/LTTR/{$no}");
    $me = mb_strtoupper(trim($empCode));
    $dept = trim((string)(multiRec("SELECT DEPT_CODE FROM BCS_EMPLOYEE WHERE EMP_CODE = :p_e", [':p_e' => $me])[0]['DEPT_CODE'] ?? ''));
    $b = [
        ':p_ref' => $ref, ':p_dept' => $dept ?: null, ':p_from' => $me, ':p_to' => mb_substr($to, 0, 100) ?: null,
        ':p_place' => mb_substr($place, 0, 100) ?: null, ':p_rem' => mb_substr(mb_strtoupper($remarks), 0, 500) ?: null,
        ':p_by' => mb_substr($me, 0, 10), ':p_site' => $site,
    ];
    eppTaskExec(
        "INSERT INTO BCS_OUTWARD_REF (OUTWARD_DATE, OUTWARD_TYPE, DOC_REF, DEPT_CODE, OUTWARD_FROM, OUTWARD_TO, PLACE, REMARKS,
                                      CHG_ON, CHG_BY, SITE_CODE)
         VALUES (TRUNC(SYSDATE), 'LTTR', :p_ref, :p_dept, :p_from, :p_to, :p_place, :p_rem, SYSDATE, :p_by, :p_site)",
        $b
    );
    return $ref;
}

/** Stops unless the task may be decided through Authorize / Reject: only Reject, and only before anything is issued. */
function eppAloCheckDecide(string $id, string $decision): void
{
    if ($decision === 'C') {
        apiResponse(false, "Use Confirm Issue to issue this allocation order, or Close Order to close it.", null, 400);
    }
    $o = eppAloRow($id);
    if (!$o) {
        apiResponse(false, "This allocation order no longer exists.", null, 404);
    }
    if ($o['STATUS'] !== 'T') {
        $what = EPP_ALO_STATUS[$o['STATUS']] ?? $o['STATUS'];
        apiResponse(false, "This allocation order is {$what}, not pending issue.", null, 409);
    }
    $n = multiRec("SELECT COUNT(*) AS N FROM BCS_ITEM_ISSUE WHERE ORDER_ID = TO_NUMBER(:p_id)", [':p_id' => $id]);
    if ((int)($n[0]['N'] ?? 0) > 0) {
        apiResponse(false, "Part of this order is already issued, so it can't be rejected. Use Close Order instead.", null, 409);
    }
}

/** The "item_issue" task was rejected: allocations dropped, back to New. Runs inside the caller's transaction. */
function eppAloDecided(string $id, string $decision): void
{
    if ($decision === 'C') {
        return;
    }
    $b = [':p_id' => $id];
    eppTaskExec(
        "DELETE FROM BCS_ITEM_ISSUE_DET WHERE ISSUE_ID IS NULL
            AND ORDER_DET_ID IN (SELECT ID FROM BCS_ITEM_ORDER_DET WHERE ORDER_ID = TO_NUMBER(:p_id))",
        $b
    );
    $b = [':p_id' => $id];
    eppTaskExec("UPDATE BCS_ITEM_ORDER SET STATUS = 'N' WHERE ID = TO_NUMBER(:p_id)", $b);
}

/**
 * Sends a confirmed issue to SFM (TeamSDL), as the old page: per employee in SFM, an item allocation (with its lines),
 * an attention, a "SmpRcp" task from the order maker, and the dashboard row; the employee's SFM division goes on the
 * order lines. Runs after the issue is committed; returns a message ('' when all went), never throws.
 */
function eppAloSendSfm(string $id, string $issueId, string $empCode): string
{
    $o = eppAloRow($id);
    if (!$o || $o['GIFT'] === 'Y') {
        return '';
    }
    $rows = multiRec(
        "SELECT D.EMP_CODE, D.ITEM_CODE, D.LR_NO, TO_CHAR(D.LR_DATE, 'YYYY-MM-DD') AS LR_DATE, I.LOT_NO,
                TO_CHAR(I.QUANTITY, 'TM9', 'NLS_NUMERIC_CHARACTERS=''.,''') AS QTY
           FROM BCS_ITEM_ISSUE_DET I JOIN BCS_ITEM_ORDER_DET D ON D.ID = I.ORDER_DET_ID
          WHERE I.ISSUE_ID = TO_NUMBER(:p_iss)
          ORDER BY D.EMP_CODE, D.ITEM_CODE",
        [':p_iss' => $issueId]
    ) ?: [];
    $byEmp = [];
    foreach ($rows as $r) {
        $byEmp[trim((string)$r['EMP_CODE'])][] = $r;
    }
    if (!$byEmp) {
        return '';
    }
    $con = eppAloTeamCon();
    if (!$con) {
        error_log("allocOrder SFM: TeamSDL not reachable for issue {$issueId}");
        return "The issue is saved, but SFM (TeamSDL) couldn't be reached, so it wasn't sent to SFM.";
    }
    $by = mb_substr(mb_strtoupper($empCode), 0, 10);
    $skipped = [];
    $divisions = [];
    try {
        $b = [':p_e' => trim((string)$o['CHG_BY'])];
        $maker = (string)(eppAloTeam("SELECT ID FROM SFM_EMPLOYEE_INFO WHERE EMP_CODE = :p_e", $b, true)[0]['ID'] ?? '');
        foreach ($byEmp as $emp => $lines) {
            $b = [':p_e' => $emp];
            $sfmEmp = (string)(eppAloTeam("SELECT ID FROM SFM_EMPLOYEE_INFO WHERE EMP_CODE = :p_e", $b, true)[0]['ID'] ?? '');
            if ($sfmEmp === '') {
                $skipped[] = $emp;
                continue;
            }
            $b = [':p_id' => $sfmEmp];
            $divisions[$emp] = trim((string)(eppAloTeam(
                "SELECT MAX(D.DIVSN_DESC) AS DV FROM SFM_EMP_DIVISIONS ED JOIN SFM_DIVISIONS D ON D.DIVSN_ID = ED.DIVSN_ID
                  WHERE ED.EMP_ID = :p_id AND TRUNC(SYSDATE) BETWEEN ED.EFFEC_FROM AND NVL(ED.EFFEC_TO, DATE '3000-01-01')",
                $b,
                true
            )[0]['DV'] ?? ''));

            $first = $lines[0];
            $b = [
                ':p_emp' => $sfmEmp, ':p_lr' => trim((string)$first['LR_NO']) ?: null,
                ':p_lrdt' => trim((string)$first['LR_DATE']) ?: null, ':p_by' => $by, ':p_new' => '',
            ];
            eppAloTeam(
                "INSERT INTO SFM_EMP_ITEM_ALLOCATE (ASON_DATE, EMP_ID, EMP_ID_TO, FLAG, LR_NO, LR_DATE, LR_REMARK, OPD_ID, TASK_ID,
                                                    CHG_ON, CHG_BY, STATUS)
                 VALUES (TRUNC(SYSDATE), :p_emp, NULL, 'A', :p_lr, TO_DATE(:p_lrdt, 'YYYY-MM-DD'), NULL, NULL, NULL,
                         SYSDATE, :p_by, 'A')
                 RETURNING ID INTO :p_new",
                $b,
                false,
                [':p_new']
            );
            $allocId = (string)$b[':p_new'];

            foreach ($lines as $l) {
                $ib = [':p_c' => trim((string)$l['ITEM_CODE'])];
                $it = eppAloTeam("SELECT ID, CAT_ID FROM SFM_ITEM_MASTER WHERE ITEM_CODE = :p_c", $ib, true)[0] ?? [];
                $b = [
                    ':p_al' => $allocId, ':p_it' => $it['ID'] ?? null, ':p_cat' => $it['CAT_ID'] ?? null,
                    ':p_q' => eppPoNumText($l['QTY']), ':p_lot' => trim((string)$l['LOT_NO']), ':p_by' => $by,
                ];
                eppAloTeam(
                    "INSERT INTO SFM_EMP_ITEM_ALLOCATE_DET (ALLOC_ID, ITEM_ID, CAT_ID, QTY, CONF_QTY, LOT_NO, CHG_ON, CHG_BY)
                     VALUES (:p_al, :p_it, :p_cat, " . eppItemNumSql(':p_q') . ", 0, :p_lot, SYSDATE, :p_by)",
                    $b
                );
            }

            $b = [':p_emp' => $sfmEmp, ':p_desc' => 'Marketing Input Sent On ' . date('d-M-Y')];
            eppAloTeam(
                "INSERT INTO SFM_ATTENTIONS (EMP_ID, ASON_DATE, ATTN_TYPE, DESCRIPTION, VIEWED_ON)
                 VALUES (:p_emp, TRUNC(SYSDATE) + 3, 'I', :p_desc, NULL)",
                $b
            );
            $b = [':p_al' => $allocId, ':p_desc' => "Allocation Order {$id}", ':p_from' => $maker ?: null, ':p_for' => $sfmEmp, ':p_new' => ''];
            eppAloTeam(
                "INSERT INTO SFM_USER_TASKS (TASK_DATE, EXPIRY_DATE, TASK_GROUP, TRAN_ID, TRAN_DESC, EMP_ID, EMP_ID_FOR, STATUS,
                                             AUTH_ON, AUTH_BY, REMARKS)
                 VALUES (SYSDATE, SYSDATE + 2, 'SmpRcp', :p_al, :p_desc, :p_from, :p_for, 'O', NULL, NULL, NULL)
                 RETURNING ID INTO :p_new",
                $b,
                false,
                [':p_new']
            );
            $b = [':p_t' => (string)$b[':p_new'], ':p_al' => $allocId];
            eppAloTeam("UPDATE SFM_EMP_ITEM_ALLOCATE SET TASK_ID = :p_t WHERE ID = :p_al", $b);

            $b = [':p_emp' => $sfmEmp];
            $has = (int)(eppAloTeam("SELECT COUNT(*) AS N FROM SFM_DASH_TASKDATA WHERE EMP_ID = :p_emp", $b, true)[0]['N'] ?? 0);
            if ($has === 0) {
                $b = [':p_emp' => $sfmEmp];
                eppAloTeam(
                    "INSERT INTO SFM_DASH_TASKDATA
                        (EMP_ID, DIVSN_ID, HQ_ID, ROUTEAUTH, TOURAUTH, DAYPLANAUTH, NEWCUSTAUTH, DAILYEXPAUTH, MONTHLYEXPAUTH,
                         NONFLDAUTH, INPUTUSGAUTH, HQCOMM, CMPTRCOMM, TRADECOMM, MFGCOMM, TECHCOMM, SMPRCP, YRBRAVGAUTH,
                         MNBRTGTAUTH, DPOPENAUTH, MGRDLYEXPAUTH, PMTACTAUTH, SCHORDAUTH, SCHINV, SCHINVAUTH, SCHRCP, SCHRCPAUTH,
                         SCHACCTAUTH, SCHGIFTDESP, SCHGIFTRCP, OPDCAMPAIGNAUTH, OPDMATISSUE, OPDCAMPAIGNACT, CMEACTAUTH,
                         CMEMATISSUE, CMEACTCLS, IOPAUTH)
                     VALUES (:p_emp, NULL, NULL, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0,
                             0, 0, 0, 0, 0, 0, 0)",
                    $b
                );
            }
        }
        oci_commit($con);
    } catch (Throwable $e) {
        oci_rollback($con);
        error_log("allocOrder SFM (order {$id}, issue {$issueId}): " . $e->getMessage());
        return "The issue is saved, but sending it to SFM failed, so SFM has nothing of it. Please contact IT (order {$id}, issue {$issueId}).";
    }

    // The employees' SFM divisions on the order lines (EPP, after SFM is saved).
    global $sql___func___con;
    try {
        foreach ($divisions as $emp => $dv) {
            $b = [':p_dv' => $dv !== '' ? mb_substr($dv, 0, 30) : null, ':p_id' => $id, ':p_emp' => $emp];
            eppTaskExec("UPDATE BCS_ITEM_ORDER_DET SET DIVSN = :p_dv WHERE ORDER_ID = TO_NUMBER(:p_id) AND EMP_CODE = :p_emp", $b);
        }
        oci_commit($sql___func___con);
    } catch (Throwable $e) {
        oci_rollback($sql___func___con);
        error_log("allocOrder DIVSN (order {$id}): " . $e->getMessage());
    }

    return $skipped
        ? "Not sent to SFM (not SFM employees): " . implode(', ', $skipped) . "."
        : '';
}
