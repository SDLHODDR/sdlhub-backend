<?php
/*
 * EPP > Stores > Transaction > Consumption Return (old cons_order_return.php / cons_order_sv.php saveReturn, sendReturn,
 * authReturn): takes stock issued for consumption back into the site's approved location, by order, lot and bin.
 *
 *   BCS_CONS_ISSUE          shared with Consumption Issue. A return: TRAN_ID (utility_proc.get_tranId(site, year, 'RC')),
 *                           TRAN_TYPE 'R', ISSUE_DATE (the return's date), SITE_CODE, ITEM_SER, REMARKS, NET_AMT, EMP_CODE /
 *                           DEPT_CODE (who made it), CONFIRMED N new / T sent for authorization / Y authorized, CONF_DATE,
 *                           TASK_ID, CHG_ON / CHG_BY. CONS_ORDER: the order returned from (one per return, as the existing
 *                           returns; the old code here put it on the lines, where this database has no such column).
 *   BCS_CONS_ISSUE_DETAILS  its lines, one per lot + bin + rate of one item: ITEM_CODE, UNIT, LOC_CODE (the site item's
 *                           approved location), LOT_NO, BIN_NO, QUANTITY, RATE (the issue's), AMOUNT / NET_AMT
 *                           (quantity x rate).
 *
 * Flow, as the old page: pick an item that was issued (confirmed issues since 01-Apr-2017), enter the date and remark, tick
 * the issued lots of one order and enter the quantity returned: at most what was issued less what other returns already have. Send
 * For Authorization raises the "co_isret_conf" task (no stock is allocated). Authorizing posts the accounts
 * (bcs_gentran.gentran 'C-IRTN', with the item series' BCS_ACCT_INST accounts), takes the quantity off the order's issued
 * quantity, puts the stock in (store_bin_proc.upd_stock_bal_recp 'C-IRTN') and confirms it; rejecting sets it back to New.
 *
 * The menu and the task open edit_cons_order_return.php, which isn't in the old code we have. The old cons_return.php used
 * BCS_CONS_RETURN, which doesn't exist.
 *
 * Not carried over from the old page:
 * - NET_AMT was always saved empty (its total read a field the form doesn't have); now the lines' total;
 * - issues still to be authorized could be returned; a return could be changed after it was sent;
 * - the quantity limit was only checked in the browser: now on the server too, on save and again on authorizing;
 * - the date must be in the chosen year, not after today and not before the lot was issued.
 */

require_once __DIR__ . "/adjIssueCommon.php"; // eppAdi* helpers (site, year, dates, quantities, failures)

// The menu's file name, matched with LIKE: edit_cons_order_return.php (as the task's PROG_URL), or cons_order_return.php.
const EPP_CRT_PROC = '%cons%return.php';
const EPP_CRT_SCREEN = 'Consumption Return';
const EPP_CRT_TASK = 'co_isret_conf';
const EPP_CRT_SERIES = 'RC';
const EPP_CRT_REF = 'C-IRTN';
const EPP_CRT_REMARKS_MAX = 60;
/** Issues before this date can't be returned (as the old page). */
const EPP_CRT_ISSUED_FROM = '2017-04-01';

/** 'edit' for users with the screen, 'view' for authorizers of the task; stops otherwise. */
function eppCrtAccess(string $empCode, bool $needEdit = false): string
{
    return eppItemAccess($empCode, EPP_CRT_PROC, EPP_CRT_SCREEN, EPP_CRT_TASK, $needEdit);
}

/** A number as text with a decimal point, for reading. */
function eppCrtNumSql(string $col): string
{
    return "TO_CHAR({$col}, 'TM9', 'NLS_NUMERIC_CHARACTERS=''.,''')";
}

/** A number bind with up to 6 decimals (the rates' precision here). */
function eppCrtBindSql(string $bind): string
{
    return "TO_NUMBER({$bind}, '999999999999999D999999', 'NLS_NUMERIC_CHARACTERS=''.,''')";
}

/** The site's items with confirmed consumption issues: [{value, label}]. */
function eppCrtItems(string $site): array
{
    return array_map(fn($r) => [
        'value' => trim((string)$r['ITEM_CODE']),
        'label' => trim((string)$r['ITEM_CODE']) . ' - ' . trim((string)$r['DESCR']),
    ], multiRec(
        "SELECT DISTINCT D.ITEM_CODE, I.DESCR
           FROM BCS_CONS_ISSUE_DETAILS D
           JOIN BCS_CONS_ISSUE C ON C.TRAN_ID = D.TRAN_ID
           JOIN BCS_ITEM I ON I.ITEM_CODE = D.ITEM_CODE
          WHERE NVL(C.TRAN_TYPE, 'I') = 'I' AND C.CONFIRMED = 'Y' AND C.SITE_CODE = :p_site
            AND C.ISSUE_DATE >= TO_DATE(:p_from, 'YYYY-MM-DD')
          ORDER BY I.DESCR, D.ITEM_CODE",
        [':p_site' => $site, ':p_from' => EPP_CRT_ISSUED_FROM]
    ) ?: []);
}

/** The site's returns of the chosen year for the picker, latest first: [{value, label}]. */
function eppCrtList(string $site): array
{
    [, $fr, $to] = eppAdiYear();
    if ($fr === '' || $to === '') {
        return [];
    }
    return array_map(fn($r) => [
        'value' => trim((string)$r['TRAN_ID']),
        'label' => trim((string)$r['TRAN_ID']) . ' - ' . trim((string)$r['ITEM_CODE']) . ' - ' . trim((string)$r['DESCR']),
    ], multiRec(
        "SELECT R.TRAN_ID, R.ITEM_CODE, (SELECT MAX(I.DESCR) FROM BCS_ITEM I WHERE I.ITEM_CODE = R.ITEM_CODE) AS DESCR
           FROM (SELECT C.TRAN_ID, MAX(D.ITEM_CODE) AS ITEM_CODE
                   FROM BCS_CONS_ISSUE C JOIN BCS_CONS_ISSUE_DETAILS D ON D.TRAN_ID = C.TRAN_ID
                  WHERE C.SITE_CODE = :p_site AND C.TRAN_TYPE = 'R'
                    AND C.ISSUE_DATE BETWEEN TO_DATE(:p_fr, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD')
                  GROUP BY C.TRAN_ID) R
          ORDER BY R.TRAN_ID DESC",
        [':p_site' => $site, ':p_fr' => $fr, ':p_to' => $to]
    ) ?: []);
}

/** The site's returns of a month (the list), latest first. */
function eppCrtMonth(string $site, string $month): array
{
    $n = fn($c) => eppCrtNumSql($c);
    return array_map(fn($r) => [
        'tranId'     => trim((string)$r['TRAN_ID']),
        'date'       => (string)$r['DT'],
        'consOrder'  => trim((string)$r['CONS_ORDER']),
        'item'       => trim(trim((string)$r['ITEM_CODE']) . ' - ' . trim((string)$r['DESCR']), ' -'),
        'remarks'    => trim((string)$r['REMARKS']),
        'lines'      => (int)$r['LINES'],
        'quantity'   => eppPoNumText($r['QTY']) ?: '0',
        'amount'     => eppPoNumText($r['AMT']) ?: '0',
        'madeBy'     => trim((string)($r['BY_NAME'] ?? '')),
        'status'     => trim((string)$r['ST']),
        'statusText' => EPP_ADI_STATUS[trim((string)$r['ST'])] ?? trim((string)$r['ST']),
    ], multiRec(
        "SELECT C.TRAN_ID, TO_CHAR(C.ISSUE_DATE, 'YYYY-MM-DD') AS DT, C.CONS_ORDER, C.REMARKS, NVL(TRIM(C.CONFIRMED), 'N') AS ST,
                T.ITEM_CODE, (SELECT MAX(I.DESCR) FROM BCS_ITEM I WHERE I.ITEM_CODE = T.ITEM_CODE) AS DESCR,
                NVL(T.LINES, 0) AS LINES, {$n('T.QTY')} AS QTY, {$n('T.AMT')} AS AMT,
                NVL(GET_EMP_NAME(C.EMP_CODE), C.EMP_CODE) AS BY_NAME
           FROM BCS_CONS_ISSUE C
           LEFT JOIN (SELECT D.TRAN_ID, MAX(D.ITEM_CODE) AS ITEM_CODE, COUNT(*) AS LINES, SUM(D.QUANTITY) AS QTY,
                             SUM(ROUND(D.QUANTITY * NVL(D.RATE, 0), 2)) AS AMT
                        FROM BCS_CONS_ISSUE_DETAILS D
                        JOIN BCS_CONS_ISSUE H ON H.TRAN_ID = D.TRAN_ID
                       WHERE H.SITE_CODE = :p_site AND H.TRAN_TYPE = 'R' AND TRUNC(H.ISSUE_DATE, 'MM') = TO_DATE(:p_mon, 'YYYY-MM')
                       GROUP BY D.TRAN_ID) T ON T.TRAN_ID = C.TRAN_ID
          WHERE C.SITE_CODE = :p_site AND C.TRAN_TYPE = 'R' AND TRUNC(C.ISSUE_DATE, 'MM') = TO_DATE(:p_mon, 'YYYY-MM')
          ORDER BY C.ISSUE_DATE DESC, C.TRAN_ID DESC",
        [':p_site' => $site, ':p_mon' => $month]
    ) ?: []);
}

/** The return's header row (with its item), or null. */
function eppCrtRow(string $id): ?array
{
    if ($id === '') {
        return null;
    }
    $rows = multiRec(
        "SELECT C.TRAN_ID, C.SITE_CODE, C.CONS_ORDER, C.ITEM_SER, C.REMARKS, NVL(TRIM(C.CONFIRMED), 'N') AS STATUS,
                TO_CHAR(C.ISSUE_DATE, 'YYYY-MM-DD') AS DT_ISO, NVL(GET_EMP_NAME(C.EMP_CODE), C.EMP_CODE) AS BY_NAME,
                (SELECT MAX(D.ITEM_CODE) FROM BCS_CONS_ISSUE_DETAILS D WHERE D.TRAN_ID = C.TRAN_ID) AS ITEM_CODE,
                (SELECT MAX(I.DESCR) FROM BCS_CONS_ISSUE_DETAILS D JOIN BCS_ITEM I ON I.ITEM_CODE = D.ITEM_CODE
                  WHERE D.TRAN_ID = C.TRAN_ID) AS ITEM_DESCR
           FROM BCS_CONS_ISSUE C
          WHERE C.TRAN_ID = :p_id AND C.TRAN_TYPE = 'R'",
        [':p_id' => $id]
    );
    return $rows[0] ?? null;
}

/** The return if the company's and still New; stops otherwise. */
function eppCrtEditable(string $id, string $site): array
{
    $a = eppCrtRow($id);
    if (!$a || trim((string)$a['SITE_CODE']) !== $site) {
        apiResponse(false, "This consumption return wasn't found for the chosen company.", null, 404);
    }
    if ($a['STATUS'] !== 'N') {
        $what = EPP_ADI_STATUS[$a['STATUS']] ?? $a['STATUS'];
        apiResponse(false, "This consumption return is {$what} and can't be changed.", null, 409);
    }
    return $a;
}

/** A line's key: order, lot, bin and rate (the same lot can be issued at two rates). */
function eppCrtKey(string $order, string $lot, string $bin, string $rate): string
{
    return implode('|', [$order, $lot, $bin, $rate]);
}

/**
 * The item's issued lots that can be returned (as the old page), by order, lot, bin and rate, latest order first:
 * key => { key, consOrder, orderDate, itemSer, lot, bin, rate, issued, issuedOn (first issue), oldReturn (other returns,
 * whatever their status), maxReturn, quantity (this return's) }.
 */
function eppCrtIssued(string $site, string $item, string $id = ''): array
{
    $n = fn($c) => eppCrtNumSql($c);
    $rows = multiRec(
        "SELECT X.CONS_ORDER, TO_CHAR(O.ORDER_DATE, 'YYYY-MM-DD') AS ORD_DT, O.ITEM_SER, X.LOT_NO, X.BIN_NO, X.ISS_DT,
                {$n('X.RATE')} AS RATE, {$n('X.QTY')} AS QTY, {$n('NVL(R.OTHER_QTY, 0)')} AS OTHER_QTY,
                {$n('NVL(R.THIS_QTY, 0)')} AS THIS_QTY
           FROM (SELECT C.CONS_ORDER, D.LOT_NO, NVL(D.BIN_NO, 'NA') AS BIN_NO, ROUND(NVL(D.RATE, 0), 6) AS RATE,
                        SUM(D.QUANTITY) AS QTY, TO_CHAR(MIN(C.ISSUE_DATE), 'YYYY-MM-DD') AS ISS_DT
                   FROM BCS_CONS_ISSUE_DETAILS D JOIN BCS_CONS_ISSUE C ON C.TRAN_ID = D.TRAN_ID
                  WHERE NVL(C.TRAN_TYPE, 'I') = 'I' AND C.CONFIRMED = 'Y' AND C.SITE_CODE = :p_site AND D.ITEM_CODE = :p_item
                    AND C.ISSUE_DATE >= TO_DATE(:p_from, 'YYYY-MM-DD')
                  GROUP BY C.CONS_ORDER, D.LOT_NO, NVL(D.BIN_NO, 'NA'), ROUND(NVL(D.RATE, 0), 6)) X
           JOIN BCS_CONS_ORDER O ON O.CONS_ORDER = X.CONS_ORDER
           LEFT JOIN (SELECT C.CONS_ORDER, D.LOT_NO, NVL(D.BIN_NO, 'NA') AS BIN_NO, ROUND(NVL(D.RATE, 0), 6) AS RATE,
                             SUM(CASE WHEN C.TRAN_ID = NVL(:p_id, '#') THEN 0 ELSE D.QUANTITY END) AS OTHER_QTY,
                             SUM(CASE WHEN C.TRAN_ID = NVL(:p_id, '#') THEN D.QUANTITY ELSE 0 END) AS THIS_QTY
                        FROM BCS_CONS_ISSUE_DETAILS D JOIN BCS_CONS_ISSUE C ON C.TRAN_ID = D.TRAN_ID
                       WHERE C.TRAN_TYPE = 'R' AND C.SITE_CODE = :p_site AND D.ITEM_CODE = :p_item
                       GROUP BY C.CONS_ORDER, D.LOT_NO, NVL(D.BIN_NO, 'NA'), ROUND(NVL(D.RATE, 0), 6)) R
             ON R.CONS_ORDER = X.CONS_ORDER AND R.LOT_NO = X.LOT_NO AND R.BIN_NO = X.BIN_NO AND R.RATE = X.RATE
          ORDER BY O.ORDER_DATE DESC, X.CONS_ORDER DESC, X.LOT_NO, X.BIN_NO, X.RATE",
        [':p_site' => $site, ':p_item' => $item, ':p_from' => EPP_CRT_ISSUED_FROM, ':p_id' => $id === '' ? null : $id]
    ) ?: [];
    $out = [];
    foreach ($rows as $r) {
        $order = trim((string)$r['CONS_ORDER']);
        $lot = trim((string)$r['LOT_NO']);
        $bin = trim((string)$r['BIN_NO']);
        $rate = eppPoNumText($r['RATE']) ?: '0';
        $key = eppCrtKey($order, $lot, $bin, $rate);
        $issued = eppPoNumText($r['QTY']) ?: '0';
        $other = eppPoNumText($r['OTHER_QTY']) ?: '0';
        $mine = eppPoNumText($r['THIS_QTY']);
        $out[$key] = [
            'key'       => $key,
            'consOrder' => $order,
            'orderDate' => (string)$r['ORD_DT'],
            'itemSer'   => trim((string)$r['ITEM_SER']),
            'lot'       => $lot,
            'bin'       => $bin,
            'rate'      => $rate,
            'issued'    => $issued,
            'issuedOn'  => (string)$r['ISS_DT'],
            'oldReturn' => $other,
            'maxReturn' => number_format(max(0, round((float)$issued - (float)$other, 3)), 3, '.', ''),
            'quantity'  => (float)$mine > 0 ? $mine : '',
        ];
    }
    return $out;
}

/** The return's saved lines (raw). */
function eppCrtRawLines(string $id): array
{
    $n = fn($c) => eppCrtNumSql($c);
    return multiRec(
        "SELECT C.CONS_ORDER, D.ITEM_CODE, D.UNIT, D.LOC_CODE, D.LOT_NO, NVL(D.BIN_NO, 'NA') AS BIN_NO, O.ITEM_SER,
                TO_CHAR(O.ORDER_DATE, 'YYYY-MM-DD') AS ORD_DT, {$n('D.QUANTITY')} AS QTY,
                {$n('ROUND(NVL(D.RATE, 0), 6)')} AS RATE
           FROM BCS_CONS_ISSUE_DETAILS D
           JOIN BCS_CONS_ISSUE C ON C.TRAN_ID = D.TRAN_ID
           LEFT JOIN BCS_CONS_ORDER O ON O.CONS_ORDER = C.CONS_ORDER
          WHERE D.TRAN_ID = :p_id
          ORDER BY D.LOT_NO, D.BIN_NO",
        [':p_id' => $id]
    ) ?: [];
}

/**
 * { ret, lines } for the screen, or null. While New the lines are all the item's issued lots (with this return's quantity);
 * once sent, only its own.
 */
function eppCrtLoad(string $id): ?array
{
    $a = eppCrtRow($id);
    if (!$a) {
        return null;
    }
    $site = trim((string)$a['SITE_CODE']);
    $item = trim((string)$a['ITEM_CODE']);
    $issued = $item !== '' ? eppCrtIssued($site, $item, $id) : [];
    if ($a['STATUS'] === 'N') {
        $lines = array_values($issued);
    } else {
        $lines = [];
        foreach (eppCrtRawLines($id) as $l) {
            $rate = eppPoNumText($l['RATE']) ?: '0';
            $key = eppCrtKey(trim((string)$l['CONS_ORDER']), trim((string)$l['LOT_NO']), trim((string)$l['BIN_NO']), $rate);
            $from = $issued[$key] ?? [];
            $lines[] = [
                'key'       => $key . '|' . count($lines),
                'consOrder' => trim((string)$l['CONS_ORDER']),
                'orderDate' => (string)$l['ORD_DT'],
                'itemSer'   => trim((string)$l['ITEM_SER']),
                'lot'       => trim((string)$l['LOT_NO']),
                'bin'       => trim((string)$l['BIN_NO']),
                'rate'      => $rate,
                'issued'    => $from['issued'] ?? '',
                'issuedOn'  => $from['issuedOn'] ?? '',
                'oldReturn' => $from['oldReturn'] ?? '',
                'maxReturn' => $from['maxReturn'] ?? '',
                'quantity'  => eppPoNumText($l['QTY']),
            ];
        }
    }
    return [
        'ret' => [
            'tranId'     => trim((string)$a['TRAN_ID']),
            'site'       => $site,
            'tranDate'   => (string)$a['DT_ISO'],
            'consOrder'  => trim((string)$a['CONS_ORDER']),
            'itemCode'   => $item,
            'itemName'   => trim($item . ' - ' . trim((string)$a['ITEM_DESCR']), ' -'),
            'remarks'    => trim((string)$a['REMARKS']),
            'madeBy'     => trim((string)($a['BY_NAME'] ?? '')),
            'status'     => $a['STATUS'],
            'statusText' => EPP_ADI_STATUS[$a['STATUS']] ?? $a['STATUS'],
        ],
        'lines' => $lines,
    ];
}

/**
 * Locks the item's lines of these consumption orders for the rest of the transaction, so two returns can't both take
 * the last of an issued quantity. (Oracle returns the committed rows to the checks that follow.)
 */
function eppCrtLockOrders(array $orders, string $item): void
{
    $orders = array_unique($orders);
    sort($orders); // the same order everywhere, so two users can't block each other
    foreach ($orders as $o) {
        $b = [':p_no' => $o, ':p_item' => $item];
        eppTaskExec("UPDATE BCS_CONS_ORDER_DETAILS SET ITEM_CODE = ITEM_CODE WHERE CONS_ORDER = :p_no AND ITEM_CODE = :p_item", $b);
    }
}

/** Stops unless the "co_isret_conf" task may be decided now: pending, from the return's company. */
function eppCrtCheckDecide(string $id): void
{
    $a = eppCrtRow($id);
    if (!$a) {
        apiResponse(false, "This consumption return no longer exists.", null, 404);
    }
    if ($a['STATUS'] !== 'T') {
        $what = EPP_ADI_STATUS[$a['STATUS']] ?? $a['STATUS'];
        apiResponse(false, "This consumption return is {$what}, not pending authorization.", null, 409);
    }
    $site = trim((string)$a['SITE_CODE']);
    if ($site !== eppTaskSite()) {
        apiResponse(false, "This consumption return belongs to {$site}. Please choose that company to authorize it.", null, 400);
    }
}

/**
 * Posts the return's amount (bcs_gentran.gentran 'C-IRTN', as the old page): each parameter P2..P20 the item series has an
 * account for (BCS_ACCT_INST) gets the amount, P1 their total. Stops when it fails.
 */
function eppCrtPost(string $id, string $dateIso, string $site, string $itemSer, float $amount, string $empCode): void
{
    $inst = array_map(fn($r) => strtoupper(trim((string)$r['PARAM_ID'])), multiRec(
        "SELECT DISTINCT PARAM_ID FROM BCS_ACCT_INST WHERE TRAN_REF = '" . EPP_CRT_REF . "' AND SITE_CODE = :p_site AND ITEM_SER = :p_ser",
        [':p_site' => $site, ':p_ser' => $itemSer]
    ) ?: []);
    if (count($inst) < 2) {
        eppAdiFail("The account instruction (" . EPP_CRT_REF . ") isn't defined for item series {$itemSer} at {$site}.");
    }
    $year = eppAdiYear()[0];
    $prd = trim((string)(multiRec(
        "SELECT P.CODE FROM BCS_PERIOD P WHERE TO_DATE(:p_date, 'YYYY-MM-DD') BETWEEN P.FR_DATE AND P.TO_DATE AND P.ACCT_PRD = :p_yr AND ROWNUM = 1",
        [':p_date' => $dateIso, ':p_yr' => $year]
    )[0]['CODE'] ?? ''));
    if ($prd === '') {
        eppAdiFail("No accounting period of year {$year} covers the return's date. Please choose the EPP year of the return.");
    }
    $curr = trim((string)(multiRec(
        "SELECT F.CURR_CODE FROM BCS_SITE S JOIN BCS_FINENT F ON F.FIN_ENTITY = S.FIN_ENTITY WHERE S.SITE_CODE = :p_site",
        [':p_site' => $site]
    )[0]['CURR_CODE'] ?? ''));

    $binds = [
        ':p_id' => $id, ':p_date' => $dateIso, ':p_site' => $site, ':p_ser' => $itemSer, ':p_yr' => $year, ':p_prd' => $prd,
        ':p_curr' => $curr, ':p_user' => mb_substr(mb_strtoupper($empCode), 0, 10),
    ];
    $args = [];
    $total = 0.0;
    for ($i = 2; $i <= 20; $i++) {
        $amt = in_array("P{$i}", $inst, true) ? $amount : 0.0;
        $total += $amt;
        $args[$i] = eppItemNumSql(":p_v{$i}");
        $binds[":p_v{$i}"] = number_format($amt, 2, '.', '');
    }
    $binds[':p_v1'] = number_format($total, 2, '.', '');
    $res = eppPurPlsql(
        "DECLARE l_res NUMBER;
         BEGIN
             bcs_gentran.gentran('" . EPP_CRT_REF . "', :p_id, TO_DATE(:p_date, 'YYYY-MM-DD'), :p_site, :p_ser, :p_yr, :p_prd,
                                 NULL, NULL, :p_curr, NULL, NULL, :p_user, " . eppItemNumSql(':p_v1') . ", " . implode(', ', $args) . ", l_res);
             :o_res := TO_CHAR(l_res);
         END;",
        $binds,
        [':o_res']
    );
    $k = trim((string)$res[':o_res']);
    if ($k !== '1') {
        eppAdiFail($k === '-1' ? "The accounts weren't posted: debit and credit don't tally (" . EPP_CRT_REF . ")." : "The accounts weren't posted (" . EPP_CRT_REF . ").");
    }
}

/** The lot's manufacturing and expiry dates from its latest stock balance: [mfg, exp] (YYYY-MM-DD or null). */
function eppCrtLotDates(string $site, string $item, string $lot): array
{
    $r = multiRec(
        "SELECT * FROM (
            SELECT TO_CHAR(MFG_DATE, 'YYYY-MM-DD') AS MFG, TO_CHAR(EXP_DATE, 'YYYY-MM-DD') AS EXP
              FROM BCS_STOCK_BALANCE
             WHERE ITEM_CODE = :p_item AND LOT_NO = :p_lot AND SITE_CODE = :p_site
             ORDER BY NVL2(EXP_DATE, 0, 1), ASON_DATE DESC)
          WHERE ROWNUM = 1",
        [':p_item' => $item, ':p_lot' => $lot, ':p_site' => $site]
    )[0] ?? [];
    return [($r['MFG'] ?? '') ?: null, ($r['EXP'] ?? '') ?: null];
}

/**
 * The "co_isret_conf" task was decided (as the old page). Reject ('X'): back to New. Authorize ('C'): the quantities are
 * checked again, the accounts posted, each line taken off its order's issued quantity and its stock received, and the
 * return confirmed. Runs inside the caller's transaction.
 */
function eppCrtDecided(string $id, string $decision, string $empCode): void
{
    $a = eppCrtRow($id);
    $b = [':p_id' => $id];
    if ($decision !== 'C') {
        eppTaskExec("UPDATE BCS_CONS_ISSUE SET CONFIRMED = 'N' WHERE TRAN_ID = :p_id AND TRAN_TYPE = 'R' AND CONFIRMED = 'T'", $b);
        return;
    }
    // Only one of two authorizers gets past this.
    if (eppTaskExec("UPDATE BCS_CONS_ISSUE SET CONFIRMED = 'Y', CONF_DATE = SYSDATE WHERE TRAN_ID = :p_id AND TRAN_TYPE = 'R' AND CONFIRMED = 'T'", $b) !== 1) {
        eppAdiFail("This consumption return isn't pending authorization any more.");
    }
    $site = trim((string)$a['SITE_CODE']);
    $date = (string)$a['DT_ISO'];
    $item = trim((string)$a['ITEM_CODE']);
    $lines = eppCrtRawLines($id);
    if (!$lines) {
        eppAdiFail("This consumption return has no lines.");
    }

    eppCrtLockOrders(array_map(fn($l) => trim((string)$l['CONS_ORDER']), $lines), $item);
    $issued = eppCrtIssued($site, $item, $id);
    $amount = 0.0;
    foreach ($lines as $l) {
        $key = eppCrtKey(trim((string)$l['CONS_ORDER']), trim((string)$l['LOT_NO']), trim((string)$l['BIN_NO']), eppPoNumText($l['RATE']) ?: '0');
        $from = $issued[$key] ?? null;
        // This return's whole quantity on the key, in case it has the same lot twice.
        if (!$from || round((float)$from['quantity'], 3) > (float)$from['maxReturn']) {
            eppAdiFail("Order " . trim((string)$l['CONS_ORDER']) . ", lot " . trim((string)$l['LOT_NO']) . ": only "
                . ($from['maxReturn'] ?? '0.000') . " can be returned.");
        }
        $amount += round((float)$l['QTY'] * (float)eppPoNumText($l['RATE']), 2);
    }

    eppCrtPost($id, $date, $site, trim((string)$lines[0]['ITEM_SER']), round($amount, 2), $empCode);

    $q = eppItemNumSql(':p_qty');
    $rt = eppCrtBindSql(':p_rate');
    foreach ($lines as $l) {
        $order = trim((string)$l['CONS_ORDER']);
        $lot = trim((string)$l['LOT_NO']);
        $bin = trim((string)$l['BIN_NO']);
        $qty = eppPoNumText($l['QTY']);
        $ob = [':p_qty' => $qty, ':p_no' => $order, ':p_item' => $item];
        eppTaskExec(
            "UPDATE BCS_CONS_ORDER_DETAILS SET ISSUE_QTY = NVL(ISSUE_QTY, 0) - {$q} WHERE CONS_ORDER = :p_no AND ITEM_CODE = :p_item",
            $ob
        );
        [$mfg, $exp] = eppCrtLotDates($site, $item, $lot);
        $res = eppPurPlsql(
            "BEGIN :o_k := TO_CHAR(store_bin_proc.upd_stock_bal_recp(TO_DATE(:p_date, 'YYYY-MM-DD'), :p_item, :p_site, :p_lot, :p_bin,
                 {$q}, :p_loc, '" . EPP_CRT_REF . "', :p_id, {$rt}, TO_DATE(:p_mfg, 'YYYY-MM-DD'), TO_DATE(:p_exp, 'YYYY-MM-DD'))); END;",
            [
                ':p_date' => $date, ':p_item' => $item, ':p_site' => $site, ':p_lot' => $lot, ':p_bin' => $bin, ':p_qty' => $qty,
                ':p_loc' => trim((string)$l['LOC_CODE']) ?: null, ':p_id' => $id, ':p_rate' => eppPoNumText($l['RATE']) ?: '0',
                ':p_mfg' => $mfg, ':p_exp' => $exp,
            ],
            [':o_k']
        );
        $k = trim((string)$res[':o_k']);
        if (in_array($k, ['-1', '-8', '-9'], true)) {
            eppAdiFail("Unable to receive the stock of {$item} (lot {$lot}, bin {$bin}).");
        }
    }
}
