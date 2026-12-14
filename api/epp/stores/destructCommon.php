<?php
/*
 * EPP > Stores > Transaction > Destruction Stock (old stock_transfer.php / stock_transfer_sv.php /
 * stock_transfer_details.php flag=Destruction): moves stock that is to be destroyed from the site item's approved
 * location to its loss location, lot by lot and bin by bin.
 *
 *   BCS_STOCK_DESTRUCT          the destruction: TRAN_ID (utility_proc.get_tranId(site, year, 'SD')), TRAN_DATE, SITE_CODE,
 *                               ITEM_SER, REMARKS, CONFIRMED N new / T sent for authorization / Y authorized, CONF_DATE,
 *                               CHG_ON / CHG_BY (who made it), TASK_ID.
 *   BCS_STOCK_DESTRUCT_DETAILS  its lines, one per item + lot + bin: UNIT, LOC_CODE_FROM (approved) / LOC_CODE_TO (loss),
 *                               QUANTITY, ACT_QTY, RATE (the lot's), MRP_RATE, REASON, ASON_BAL (the bin's stock on the
 *                               date), AMOUNT (quantity x rate), MFG_DATE / EXP_DATE.
 *
 * Flow, as the old page: save the header (date, item series, remark); pick an item and tick its lots / bins with stock
 * on the date, with the quantity, actual quantity and reason; Send For Authorization raises the "stock_destruction"
 * task. Authorizing moves the stock (store_bin_proc.trf_item_stock, 'X-DST') and, when the item series has a loss
 * account, posts the accounts (bcs_gentran.manual_gentran: inventory credited line by line, loss debited the total).
 * Rejecting sets it back to New.
 *
 * Not carried over from the old page:
 * - saving an item's lots deleted that item's lines from every destruction; deleting a line deleted that item / lot from
 *   every destruction;
 * - the quantity is checked against the bin's stock on the server too (the old page only coloured it red); an item
 *   without a loss location can't be added (the stock had nowhere to go);
 * - a destruction can only change while New; the date must be in the chosen year and not after today.
 */

require_once __DIR__ . "/adjIssueCommon.php"; // eppAdi* helpers (site, year, item series, items, lots, stock calls)

const EPP_SDS_PROC = 'stock_transfer.php';
const EPP_SDS_SCREEN = 'Destruction Stock';
const EPP_SDS_TASK = 'stock_destruction';
const EPP_SDS_SERIES = 'SD';
const EPP_SDS_REF = 'X-DST';
const EPP_SDS_REASON_MAX = 100;

/** 'edit' for users with the screen, 'view' for authorizers of the task; stops otherwise. */
function eppSdsAccess(string $empCode, bool $needEdit = false): string
{
    return eppItemAccess($empCode, EPP_SDS_PROC, EPP_SDS_SCREEN, EPP_SDS_TASK, $needEdit);
}

/** The site's destructions of the chosen year for the picker, latest first: [{value, label}]. */
function eppSdsList(string $site): array
{
    [, $fr, $to] = eppAdiYear();
    if ($fr === '' || $to === '') {
        return [];
    }
    return array_map(fn($r) => [
        'value' => trim((string)$r['TRAN_ID']),
        'label' => trim((string)$r['TRAN_ID']) . ' - ' . $r['DT'] . ' - ' . trim((string)$r['ITEM_SER'])
            . ' - ' . trim((string)$r['REMARKS']),
    ], multiRec(
        "SELECT TRAN_ID, TO_CHAR(TRAN_DATE, 'DD-Mon-YYYY') AS DT, ITEM_SER, REMARKS
           FROM BCS_STOCK_DESTRUCT
          WHERE SITE_CODE = :p_site
            AND TRAN_DATE BETWEEN TO_DATE(:p_fr, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD')
          ORDER BY TRAN_ID DESC",
        [':p_site' => $site, ':p_fr' => $fr, ':p_to' => $to]
    ) ?: []);
}

/** The site's destructions of a month (the list), latest first. */
function eppSdsMonth(string $site, string $month): array
{
    return array_map(fn($r) => [
        'tranId'     => trim((string)$r['TRAN_ID']),
        'date'       => (string)$r['DT'],
        'itemSer'    => trim((string)$r['ITEM_SER']) . ($r['SER_DESCR'] ? ' - ' . trim((string)$r['SER_DESCR']) : ''),
        'remarks'    => trim((string)$r['REMARKS']),
        'lines'      => (int)$r['LINES'],
        'amount'     => eppPoNumText($r['AMT']) ?: '0',
        'madeBy'     => trim((string)($r['BY_NAME'] ?? '')),
        'status'     => trim((string)$r['ST']),
        'statusText' => EPP_ADI_STATUS[trim((string)$r['ST'])] ?? trim((string)$r['ST']),
    ], multiRec(
        "SELECT A.TRAN_ID, TO_CHAR(A.TRAN_DATE, 'YYYY-MM-DD') AS DT, A.ITEM_SER, A.REMARKS, NVL(TRIM(A.CONFIRMED), 'N') AS ST,
                (SELECT MAX(I.DESCR) FROM BCS_ITEMSER I WHERE I.ITEM_SER = A.ITEM_SER) AS SER_DESCR,
                (SELECT COUNT(*) FROM BCS_STOCK_DESTRUCT_DETAILS D WHERE D.TRAN_ID = A.TRAN_ID) AS LINES,
                (SELECT TO_CHAR(NVL(SUM(NVL(D.AMOUNT, D.QUANTITY * D.RATE)), 0), 'TM9', 'NLS_NUMERIC_CHARACTERS=''.,''')
                   FROM BCS_STOCK_DESTRUCT_DETAILS D WHERE D.TRAN_ID = A.TRAN_ID) AS AMT,
                NVL(GET_EMP_NAME(A.CHG_BY), A.CHG_BY) AS BY_NAME
           FROM BCS_STOCK_DESTRUCT A
          WHERE A.SITE_CODE = :p_site AND TRUNC(A.TRAN_DATE, 'MM') = TO_DATE(:p_mon, 'YYYY-MM')
          ORDER BY A.TRAN_DATE DESC, A.TRAN_ID DESC",
        [':p_site' => $site, ':p_mon' => $month]
    ) ?: []);
}

/** The destruction's header row, or null. */
function eppSdsRow(string $id): ?array
{
    if ($id === '') {
        return null;
    }
    $rows = multiRec(
        "SELECT A.TRAN_ID, A.SITE_CODE, A.ITEM_SER, A.REMARKS, A.CHG_BY, NVL(TRIM(A.CONFIRMED), 'N') AS STATUS,
                TO_CHAR(A.TRAN_DATE, 'YYYY-MM-DD') AS DT_ISO, TO_CHAR(A.TRAN_DATE, 'DD-Mon-YYYY') AS DT_TXT,
                NVL(GET_EMP_NAME(A.CHG_BY), A.CHG_BY) AS BY_NAME,
                (SELECT MAX(I.DESCR) FROM BCS_ITEMSER I WHERE I.ITEM_SER = A.ITEM_SER) AS SER_DESCR
           FROM BCS_STOCK_DESTRUCT A
          WHERE A.TRAN_ID = :p_id",
        [':p_id' => $id]
    );
    return $rows[0] ?? null;
}

/** The destruction if the company's and still New; stops otherwise. */
function eppSdsEditable(string $id, string $site): array
{
    $a = eppSdsRow($id);
    if (!$a || trim((string)$a['SITE_CODE']) !== $site) {
        apiResponse(false, "This destruction wasn't found for the chosen company.", null, 404);
    }
    if ($a['STATUS'] !== 'N') {
        $what = EPP_ADI_STATUS[$a['STATUS']] ?? $a['STATUS'];
        apiResponse(false, "This destruction is {$what} and can't be changed.", null, 409);
    }
    return $a;
}

/** Locks the destruction's row for the rest of the transaction (two users changing it at once). */
function eppSdsLock(string $id): void
{
    $b = [':p_id' => $id];
    eppTaskExec("UPDATE BCS_STOCK_DESTRUCT SET TRAN_ID = TRAN_ID WHERE TRAN_ID = :p_id", $b);
}

/** The destruction's lines (raw), for the stock calls and the popup. */
function eppSdsRawLines(string $id): array
{
    $n = fn($c) => "TO_CHAR({$c}, 'TM9', 'NLS_NUMERIC_CHARACTERS=''.,''')";
    return multiRec(
        "SELECT ITEM_CODE, LOT_NO, NVL(BIN_NO, 'NA') AS BIN_NO, LOC_CODE_FROM, LOC_CODE_TO, REASON,
                {$n('QUANTITY')} AS QTY, {$n('NVL(ACT_QTY, 0)')} AS ACT_QTY, {$n('NVL(RATE, 0)')} AS RATE,
                TO_CHAR(MFG_DATE, 'YYYY-MM-DD') AS MFG, TO_CHAR(EXP_DATE, 'YYYY-MM-DD') AS EXP
           FROM BCS_STOCK_DESTRUCT_DETAILS WHERE TRAN_ID = :p_id
          ORDER BY ITEM_CODE, LOT_NO, BIN_NO",
        [':p_id' => $id]
    ) ?: [];
}

/** The destruction's lines for the screen. */
function eppSdsLines(string $id): array
{
    $n = fn($c) => "TO_CHAR({$c}, 'TM9', 'NLS_NUMERIC_CHARACTERS=''.,''')";
    return array_map(fn($r) => [
        'itemCode'  => trim((string)$r['ITEM_CODE']),
        'descr'     => trim((string)$r['DESCR']),
        'unit'      => trim((string)$r['UNIT']),
        'lot'       => trim((string)$r['LOT_NO']),
        'bin'       => trim((string)$r['BIN']),
        'balance'   => eppPoNumText($r['BAL']),
        'quantity'  => eppPoNumText($r['QTY']),
        'actQty'    => eppPoNumText($r['ACT_QTY']),
        'rate'      => eppPoNumText($r['RATE']),
        'mrp'       => eppPoNumText($r['MRP']),
        'amount'    => eppPoNumText($r['AMT']),
        'mrpAmount' => eppPoNumText($r['MRP_AMT']),
        'mfgDate'   => (string)$r['MFG'],
        'expDate'   => (string)$r['EXP'],
        'reason'    => trim((string)$r['REASON']),
    ], multiRec(
        "SELECT D.ITEM_CODE, I.DESCR, D.UNIT, D.LOT_NO, NVL(D.BIN_NO, 'NA') AS BIN, D.REASON,
                {$n('D.ASON_BAL')} AS BAL, {$n('D.QUANTITY')} AS QTY, {$n('D.ACT_QTY')} AS ACT_QTY, {$n('D.RATE')} AS RATE,
                {$n('D.MRP_RATE')} AS MRP, {$n('NVL(D.AMOUNT, D.QUANTITY * D.RATE)')} AS AMT,
                {$n('D.QUANTITY * NVL(D.MRP_RATE, 0)')} AS MRP_AMT,
                TO_CHAR(D.MFG_DATE, 'YYYY-MM-DD') AS MFG, TO_CHAR(D.EXP_DATE, 'YYYY-MM-DD') AS EXP
           FROM BCS_STOCK_DESTRUCT_DETAILS D JOIN BCS_ITEM I ON I.ITEM_CODE = D.ITEM_CODE
          WHERE D.TRAN_ID = :p_id
          ORDER BY I.DESCR, D.ITEM_CODE, D.LOT_NO, D.BIN_NO",
        [':p_id' => $id]
    ) ?: []);
}

/** { adj, lines } for the screen (the same shape as the adjustments, so the page can share their parts), or null. */
function eppSdsLoad(string $id): ?array
{
    $a = eppSdsRow($id);
    if (!$a) {
        return null;
    }
    $ser = trim((string)$a['ITEM_SER']);
    return [
        'adj' => [
            'tranId'      => trim((string)$a['TRAN_ID']),
            'site'        => trim((string)$a['SITE_CODE']),
            'tranDate'    => (string)$a['DT_ISO'],
            'itemSer'     => $ser,
            'itemSerName' => $a['SER_DESCR'] ? $ser . ' - ' . trim((string)$a['SER_DESCR']) : $ser,
            'remarks'     => trim((string)$a['REMARKS']),
            'madeBy'      => trim((string)($a['BY_NAME'] ?? '')),
            'status'      => $a['STATUS'],
            'statusText'  => EPP_ADI_STATUS[$a['STATUS']] ?? $a['STATUS'],
        ],
        'lines' => eppSdsLines($id),
    ];
}

/** The site item's unit, approved and loss locations: [unit, from, to]; stops when it isn't the site's item of the series. */
function eppSdsSiteItem(array $a, string $item): array
{
    $r = multiRec(
        "SELECT UNIT, LOC_CODE_APRV, LOC_CODE_LOSS FROM BCS_SITE_ITEMS WHERE ITEM_CODE = :p_item AND SITE_CODE = :p_site AND ITEM_SER = :p_ser",
        [':p_item' => $item, ':p_site' => trim((string)$a['SITE_CODE']), ':p_ser' => trim((string)$a['ITEM_SER'])]
    );
    if (!$r) {
        apiResponse(false, "{$item} isn't an item of this company's item series " . trim((string)$a['ITEM_SER']) . ".", null, 400);
    }
    return [trim((string)$r[0]['UNIT']), trim((string)$r[0]['LOC_CODE_APRV']), trim((string)$r[0]['LOC_CODE_LOSS'])];
}

/** The MRP price list of the site's finance entity (BCS_FINENT_PARAMS MRP_PLIST), '' when none. */
function eppSdsMrpList(string $site): string
{
    $r = multiRec(
        "SELECT MAX(P.PARAM_VALUE) AS PL
           FROM BCS_FINENT_PARAMS P JOIN BCS_SITE S ON S.FIN_ENTITY = P.FIN_ENTITY
          WHERE P.PARAM_NAME = 'MRP_PLIST' AND S.SITE_CODE = :p_site",
        [':p_site' => $site]
    );
    return trim((string)($r[0]['PL'] ?? ''));
}

/**
 * The item's lots and bins with stock on the date at its approved location, as the old popup:
 * [{ lot, bin, balance, rate, mrp, mfgDate, expDate, locked }]. mrp: utility_proc.get_item_price on the MRP price
 * list (the rate when none); locked: the bin has stock movements after the date, so it can't be picked.
 */
function eppSdsItemLots(string $dateIso, string $item, string $site, string $loc): array
{
    $plist = eppSdsMrpList($site);
    $rows = [];
    foreach (eppAdiItemLots($dateIso, $item, $site, $loc) as $r) {
        $mrp = '';
        if ($plist !== '') {
            $m = multiRec(
                "SELECT TO_CHAR(utility_proc.get_item_price(:p_pl, :p_item, :p_lot), 'TM9', 'NLS_NUMERIC_CHARACTERS=''.,''') AS M FROM DUAL",
                [':p_pl' => $plist, ':p_item' => $item, ':p_lot' => $r['lot']]
            );
            $mrp = eppPoNumText($m[0]['M'] ?? '');
        }
        $later = multiRec(
            "SELECT COUNT(*) AS N FROM BCS_STOCK_BALANCE
              WHERE SITE_CODE = :p_site AND ITEM_CODE = :p_item AND LOT_NO = :p_lot AND NVL(BIN_NO, 'NA') = :p_bin
                AND NVL(LOC_CODE, '#') = NVL(:p_loc, '#') AND ASON_DATE > TO_DATE(:p_date, 'YYYY-MM-DD')",
            [':p_site' => $site, ':p_item' => $item, ':p_lot' => $r['lot'], ':p_bin' => $r['bin'],
             ':p_loc' => $loc === '' ? null : $loc, ':p_date' => $dateIso]
        );
        $rows[] = $r + [
            'mrp'    => ((float)$mrp > 0 ? $mrp : $r['rate']),
            'locked' => (int)($later[0]['N'] ?? 0) > 0,
        ];
    }
    return $rows;
}

/** Stops unless the task may be decided now: pending, from the destruction's company. */
function eppSdsCheckDecide(string $id): void
{
    $a = eppSdsRow($id);
    if (!$a) {
        apiResponse(false, "This destruction no longer exists.", null, 404);
    }
    if ($a['STATUS'] !== 'T') {
        $what = EPP_ADI_STATUS[$a['STATUS']] ?? $a['STATUS'];
        apiResponse(false, "This destruction is {$what}, not pending authorization.", null, 409);
    }
    $site = trim((string)$a['SITE_CODE']);
    if ($site !== eppTaskSite()) {
        apiResponse(false, "This destruction belongs to {$site}. Please choose that company to authorize it.", null, 400);
    }
}

/** One bcs_gentran.manual_gentran posting ('C' credit / 'D' debit); stops when it fails. */
function eppSdsGentran(string $id, string $dateIso, string $site, array $cur, string $narr, string $empCode,
                       string $acct, string $cctr, string $amount, string $dc): void
{
    $num = fn($b) => eppItemNumSql($b);
    $res = eppPurPlsql(
        "DECLARE l_exp VARCHAR2(20); l_res NUMBER;
         BEGIN
             bcs_gentran.manual_gentran(:p_ref, :p_id, TO_DATE(:p_date, 'YYYY-MM-DD'), :p_site, NULL, NULL, NULL, NULL, NULL,
                                        :p_curr, {$num(':p_exch')}, :p_narr, :p_user, :p_acct, :p_cctr, {$num(':p_amt')},
                                        :p_dc, 'Y', l_exp, l_res);
             :o_res := TO_CHAR(l_res);
         END;",
        [
            ':p_ref' => EPP_SDS_REF, ':p_id' => $id, ':p_date' => $dateIso, ':p_site' => $site,
            ':p_curr' => $cur['curr'], ':p_exch' => $cur['exch'], ':p_narr' => mb_substr($narr, 0, 100),
            ':p_user' => mb_substr(mb_strtoupper($empCode), 0, 10), ':p_acct' => $acct, ':p_cctr' => $cctr === '' ? null : $cctr,
            ':p_amt' => $amount, ':p_dc' => $dc,
        ],
        [':o_res']
    );
    if (trim((string)$res[':o_res']) === '-1') {
        eppAdiFail($dc === 'C' ? "Unable to post the inventory account." : "Unable to post the loss account.");
    }
}

/**
 * The "stock_destruction" task was decided (as the old page). Authorize ('C'): each line's stock moves from the
 * approved to the loss location (trf_item_stock, 'X-DST'); when the item series has a loss account, the inventory
 * account is credited each line's amount and the loss account debited the total; it is confirmed.
 * Reject ('X'): back to New. Runs inside the caller's transaction.
 */
function eppSdsDecided(string $id, string $decision, string $empCode): void
{
    $a = eppSdsRow($id);
    $b = [':p_id' => $id];
    if ($decision !== 'C') {
        eppTaskExec("UPDATE BCS_STOCK_DESTRUCT SET CONFIRMED = 'N' WHERE TRAN_ID = :p_id", $b);
        return;
    }
    $site = trim((string)$a['SITE_CODE']);
    $date = (string)$a['DT_ISO'];
    $num = fn($x) => eppItemNumSql($x);

    $ser = multiRec(
        "SELECT ACCT_CODE_IN, CCTR_CODE_IN, ACCT_CODE_LOSS, CCTR_CODE_LOSS FROM BCS_ITEMSER WHERE ITEM_SER = :p_ser",
        [':p_ser' => trim((string)$a['ITEM_SER'])]
    )[0] ?? [];
    $lossAcct = trim((string)($ser['ACCT_CODE_LOSS'] ?? ''));
    $cur = ['curr' => null, 'exch' => '1'];
    if ($lossAcct !== '' && trim((string)($ser['ACCT_CODE_IN'] ?? '')) === '') {
        eppAdiFail("Item series " . trim((string)$a['ITEM_SER']) . " has a loss account but no inventory account.");
    }
    if ($lossAcct !== '') {
        // The company's currency and its standard exchange rate (as the old login's session values).
        $c = multiRec(
            "SELECT F.CURR_CODE, TO_CHAR(NVL(C.STD_EXCHRT, 1), 'TM9', 'NLS_NUMERIC_CHARACTERS=''.,''') AS RATE
               FROM BCS_SITE S JOIN BCS_FINENT F ON F.FIN_ENTITY = S.FIN_ENTITY
               LEFT JOIN BCS_CURRENCY C ON C.CURR_CODE = F.CURR_CODE
              WHERE S.SITE_CODE = :p_site",
            [':p_site' => $site]
        )[0] ?? [];
        $cur = ['curr' => trim((string)($c['CURR_CODE'] ?? '')) ?: null, 'exch' => eppPoNumText($c['RATE'] ?? '') ?: '1'];
    }

    $total = 0.0;
    $narr = trim((string)$a['REMARKS']);
    foreach (eppSdsRawLines($id) as $l) {
        $item = trim((string)$l['ITEM_CODE']);
        $lot = trim((string)$l['LOT_NO']);
        $bin = trim((string)$l['BIN_NO']);
        $qty = eppPoNumText($l['QTY']);
        $rate = eppPoNumText($l['RATE']) ?: '0';
        $res = eppPurPlsql(
            "BEGIN :o_k := TO_CHAR(store_bin_proc.trf_item_stock(TO_DATE(:p_date, 'YYYY-MM-DD'), :p_item, :p_site, :p_lot, :p_lot,
                 :p_bin, {$num(':p_qty')}, 0, :p_from, :p_to, '" . EPP_SDS_REF . "', :p_id, {$num(':p_rate')},
                 TO_DATE(:p_mfg, 'YYYY-MM-DD'), TO_DATE(:p_exp, 'YYYY-MM-DD'))); END;",
            [
                ':p_date' => $date, ':p_item' => $item, ':p_site' => $site, ':p_lot' => $lot, ':p_bin' => $bin, ':p_qty' => $qty,
                ':p_from' => trim((string)$l['LOC_CODE_FROM']) ?: null, ':p_to' => trim((string)$l['LOC_CODE_TO']) ?: null,
                ':p_id' => $id, ':p_rate' => $rate,
                ':p_mfg' => (string)$l['MFG'] === '' ? null : (string)$l['MFG'],
                ':p_exp' => (string)$l['EXP'] === '' ? null : (string)$l['EXP'],
            ],
            [':o_k']
        );
        $k = trim((string)$res[':o_k']);
        if ($k === '-1') {
            eppAdiFail("Unable to move the stock of {$item} (lot {$lot}, bin {$bin}).");
        }
        if ($k === '-8' || $k === '-9') {
            eppAdiFail("The stock of {$item} (lot {$lot}, bin {$bin}) would go negative.");
        }

        $amt = round((float)$qty * (float)$rate, 2);
        $total += $amt;
        if ($lossAcct !== '' && $amt > 0) {
            $why = trim((string)$l['REASON']) ?: $narr;
            eppSdsGentran($id, $date, $site, $cur, $why, $empCode, trim((string)($ser['ACCT_CODE_IN'] ?? '')),
                trim((string)($ser['CCTR_CODE_IN'] ?? '')), number_format($amt, 2, '.', ''), 'C');
        }
    }
    if ($lossAcct !== '' && $total > 0) {
        eppSdsGentran($id, $date, $site, $cur, $narr, $empCode, $lossAcct, trim((string)($ser['CCTR_CODE_LOSS'] ?? '')),
            number_format($total, 2, '.', ''), 'D');
    }
    eppTaskExec("UPDATE BCS_STOCK_DESTRUCT SET CONFIRMED = 'Y', CONF_DATE = SYSDATE WHERE TRAN_ID = :p_id", $b);
}
