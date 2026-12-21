<?php
/*
 * Sales > Transaction > Retail Sales (old sales_order_retail.php + sales_order_retail_lot.php + the getRetailData /
 * saveLot / createRetailSO / createRetailInvoice parts of sales_order_sv.php). No task: it saves and posts straight away.
 *
 *   BCS_SO_ONLINE      the web-shop order lines (TRAN_NO = the web order, REF_ITEMID = its SKU), with the sale order and
 *                      invoice made from them
 *   BCS_SO_ONLINE_LOT  the lots picked for a line (REF_ID = BCS_SO_ONLINE.ID); they must add up to its quantity
 *
 * Get Data pulls yesterday's and today's web orders (EPP_RTL_API) into BCS_SO_ONLINE for the chosen company's items (combos split
 * into their items, GST taken out of the GST-inclusive payable amount); lines that already have a sale order aren't
 * changed. Create Sale Order makes one EO order (type 5RT, already despatched) per web order and item series for the
 * customer RETAIL SALES; Create Invoice makes, per order, the EI despatch and its invoice with all postings (stock
 * allocated and issued from bin CAYURVED, tax, S-DSP / S-INV gentran, receivable, IBCA) through eppSdpPost.
 *
 * Everything works on the chosen company: Get Data brings the web orders in for it (the items set up there), and a
 * web order already brought in at another company is left out, so it can't be invoiced twice.
 *
 * Not carried over (old bugs): a line with two lots was ordered twice (the order query joined the lots); declarations
 * were added once per invoice line; the despatch currency was the site code. The commented-out push of invoice numbers
 * back to the web shop (vaidyaseva) stays out.
 */

require_once __DIR__ . "/despCommon.php";
require_once __DIR__ . "/despPost.php";

const EPP_RTL_PROC = 'sales_order_retail.php';
const EPP_RTL_SCREEN = 'Retail Sales';
const EPP_RTL_CUST = '1E00395';        // RETAIL SALES, billed on every retail order
const EPP_RTL_BIN = 'CAYURVED';        // the bin the retail stock is picked from
const EPP_RTL_ORDER_TYPE = '5RT';
const EPP_RTL_ORDER_CAT = 'EO';
const EPP_RTL_API = 'https://server.sdlindia.com/api/orders-report';

/* Tax environment by GST type (Maharashtra: CGST-SGST, else IGST) and GST %. */
const EPP_RTL_TAX_ENV = [
    'IGST'      => ['5' => '5S029', '12' => '5S013'],
    'CGST-SGST' => ['5' => '5S025', '12' => '5S009'],
];

/* Combo SKUs: their items, quantity per combo and the price that shares the combo's amount. */
const EPP_RTL_COMBOS = [
    '987665788' => [['1TRD0012', 1, 230], ['1G00000019', 1, 103]],
    '986924857' => [['1TRD0012', 1, 230], ['1TRL0013', 1, 85]],
    '78778894'  => [['1TRS0011', 1, 152], ['1TRM0008', 1, 98]],
    '747748848' => [['1TRD0012', 1, 230], ['1A00000103', 1, 271]],
    '987656789' => [['1M00000063', 1, 168], ['1T00000037', 1, 145]],
    '14082601'  => [['1N00000015', 1, 346], ['1J00000025', 1, 190], ['1K00000080', 1, 190]],
    '14082602'  => [['1P00000183', 1, 460], ['1P00000216', 1, 240]],
    '14082603'  => [['1TRS0009', 1, 947], ['1A00000051', 1, 182]],
    '14082604'  => [['1TRS0005', 1, 323], ['1G00000019', 1, 103], ['1S00000391', 1, 1595]],
];

/* SKUs sold in packs of 5: the web quantity × 5. */
const EPP_RTL_PACK5 = ['070361424', '070359424'];

function eppRtlAccess(string $empCode, bool $needEdit = false): string
{
    return eppItemAccess($empCode, EPP_RTL_PROC, EPP_RTL_SCREEN, null, $needEdit);
}

/** The page's date: today, or the EPP year's last day when the year is over (as the old page). */
function eppRtlDate(): string
{
    [, , $to] = eppPoYear();
    $today = date('Y-m-d');
    return $to !== '' && $today > $to ? $to : $today;
}

/** The approved location of an item at the site. */
function eppRtlLoc(string $item, string $site): string
{
    static $cache = [];
    $k = "{$site}|{$item}";
    if (!isset($cache[$k])) {
        $cache[$k] = eppSoT(multiRec(
            "SELECT MAX(LOC_CODE_APRV) AS L FROM BCS_SITE_ITEMS WHERE ITEM_CODE = :p_i AND SITE_CODE = :p_s",
            [':p_i' => $item, ':p_s' => $site]
        )[0]['L'] ?? '');
    }
    return $cache[$k];
}

/** store_bin_proc.get_bin_stock of a lot in the retail bin. */
function eppRtlBinStock(string $dateIso, string $item, string $site, string $lot): float
{
    $loc = eppRtlLoc($item, $site);
    if ($loc === '') {
        return 0.0;
    }
    return (float)eppPoNumText(multiRec(
        "SELECT " . eppSdpNumSql("store_bin_proc.get_bin_stock(TO_DATE(:p_date, 'YYYY-MM-DD'), :p_item, :p_site, :p_lot, :p_bin, :p_loc)") . " AS B FROM DUAL",
        [':p_date' => $dateIso, ':p_item' => $item, ':p_site' => $site, ':p_lot' => $lot, ':p_bin' => EPP_RTL_BIN, ':p_loc' => $loc]
    )[0]['B'] ?? '');
}

/* ---------------------------------------------------------------- the list */

/**
 * The web orders of the date, plus every one not yet invoiced: [{tranNo, date, custName, state, net, lines: [{id, itemCode,
 * descr, qty, rate, netAmt, saleOrder, invoiceNo, sretNo, crNo, lots: [{lotNo, qty, short}], lotQty}]}], and the counts
 * the buttons need. A lot is short when the bin's stock doesn't cover what the open lines picked from it.
 */
function eppRtlLoad(string $site, string $dateIso): array
{
    $in = "SELECT X.TRAN_NO FROM BCS_SO_ONLINE X WHERE X.SITE_CODE = :p_site AND (X.TRAN_DATE = TO_DATE(:p_date, 'YYYY-MM-DD') OR X.INVOICE_NO IS NULL)";
    $b = [':p_site' => $site, ':p_date' => $dateIso];
    $rows = multiRec(
        "SELECT TO_CHAR(O.ID) AS ID, O.TRAN_NO, TO_CHAR(O.ORD_CMPLDATE, 'YYYY-MM-DD') AS DT, O.CUST_NAME, O.STATE_NAME, O.ITEM_CODE,
                I.DESCR, " . eppSdpNumSql('O.QUANTITY') . " AS QTY, " . eppSdpNumSql('O.RATE') . " AS RATE,
                " . eppSdpNumSql('NVL(O.NET_AMT, 0)') . " AS NET, O.SALE_ORDER, O.INVOICE_NO, O.SRET_NO,
                (SELECT MAX(D.TRAN_ID) FROM BCS_DRCR_RCP D WHERE D.SRETURN_NO = O.SRET_NO) AS CR_NO
           FROM BCS_SO_ONLINE O LEFT JOIN BCS_ITEM I ON I.ITEM_CODE = O.ITEM_CODE
          WHERE O.SITE_CODE = :p_site AND O.TRAN_NO IN ({$in})
          ORDER BY O.TRAN_NO, O.ID",
        $b
    ) ?: [];
    $lots = [];
    foreach (multiRec(
        "SELECT TO_CHAR(L.REF_ID) AS REF, L.LOT_NO, " . eppSdpNumSql('L.QUANTITY') . " AS QTY
           FROM BCS_SO_ONLINE_LOT L JOIN BCS_SO_ONLINE O ON O.ID = L.REF_ID
          WHERE O.SITE_CODE = :p_site AND O.TRAN_NO IN ({$in})
          ORDER BY L.REF_ID, L.LOT_NO",
        $b
    ) ?: [] as $l) {
        $lots[(string)$l['REF']][] = ['lotNo' => eppSoT($l['LOT_NO']), 'qty' => (float)eppPoNumText($l['QTY'])];
    }

    // What the open (not invoiced) lines picked, per item and lot, against the bin's stock.
    $picked = [];
    foreach ($rows as $r) {
        if (eppSoT($r['INVOICE_NO']) !== '') {
            continue;
        }
        foreach ($lots[(string)$r['ID']] ?? [] as $l) {
            $k = eppSoT($r['ITEM_CODE']) . '|' . $l['lotNo'];
            $picked[$k] = ($picked[$k] ?? 0.0) + $l['qty'];
        }
    }
    $short = [];
    foreach ($picked as $k => $q) {
        [$item, $lot] = explode('|', $k, 2);
        $short[$k] = eppRtlBinStock($dateIso, $item, $site, $lot) + 0.0005 < $q;
    }

    $orders = [];
    $counts = ['lines' => 0, 'toOrder' => 0, 'noLots' => 0, 'toInvoice' => 0, 'shortLots' => 0];
    foreach ($rows as $r) {
        $t = eppSoT($r['TRAN_NO']);
        if (!isset($orders[$t])) {
            $orders[$t] = [
                'tranNo' => $t, 'date' => (string)$r['DT'], 'custName' => eppSoT($r['CUST_NAME']), 'state' => eppSoT($r['STATE_NAME']),
                'net' => 0.0, 'lines' => [],
            ];
        }
        $id = (string)$r['ID'];
        $item = eppSoT($r['ITEM_CODE']);
        $inv = eppSoT($r['INVOICE_NO']);
        $so = eppSoT($r['SALE_ORDER']);
        $lineLots = array_map(fn($l) => [
            'lotNo' => $l['lotNo'], 'qty' => eppSdpQty($l['qty']), 'short' => $inv === '' && ($short["{$item}|{$l['lotNo']}"] ?? false),
        ], $lots[$id] ?? []);
        $lotQty = array_sum(array_map(fn($l) => $l['qty'], $lots[$id] ?? []));
        $qty = (float)eppPoNumText($r['QTY']);
        $net = (float)eppPoNumText($r['NET']);
        $orders[$t]['net'] += $net;
        $orders[$t]['lines'][] = [
            'id' => $id, 'itemCode' => $item, 'descr' => eppSoT($r['DESCR']), 'qty' => eppSdpQty($qty),
            'rate' => eppSdpMoney(eppPoNumText($r['RATE'])), 'netAmt' => eppSdpMoney($net), 'saleOrder' => $so, 'invoiceNo' => $inv,
            'sretNo' => eppSoT($r['SRET_NO']), 'crNo' => eppSoT($r['CR_NO']), 'lots' => $lineLots,
            'lotsOk' => abs($lotQty - $qty) < 0.0005, 'canPick' => $so === '' && $inv === '',
        ];
        $counts['lines']++;
        if ($so === '') {
            $counts[$lineLots ? 'toOrder' : 'noLots']++;
        } elseif ($inv === '' && $lineLots) {
            $counts['toInvoice']++;
        }
        $counts['shortLots'] += count(array_filter($lineLots, fn($l) => $l['short']));
    }
    return [
        'orders' => array_values(array_map(fn($o) => ['net' => eppSdpMoney($o['net'])] + $o, $orders)),
        'counts' => $counts,
    ];
}

/** One line of the site (or stops). */
function eppRtlLine(string $id, string $site): array
{
    $r = ctype_digit($id) ? (multiRec(
        "SELECT TO_CHAR(O.ID) AS ID, O.TRAN_NO, O.CUST_NAME, O.STATE_NAME, O.ITEM_CODE, I.DESCR, " . eppSdpNumSql('O.QUANTITY') . " AS QTY,
                O.SALE_ORDER, O.INVOICE_NO
           FROM BCS_SO_ONLINE O LEFT JOIN BCS_ITEM I ON I.ITEM_CODE = O.ITEM_CODE
          WHERE O.ID = TO_NUMBER(:p_id) AND O.SITE_CODE = :p_site",
        [':p_id' => $id, ':p_site' => $site]
    )[0] ?? null) : null;
    if (!$r) {
        apiResponse(false, "This retail line wasn't found for the chosen company.", null, 404);
    }
    return $r;
}

/**
 * The lot popup: the item's lots in the retail bin, less what the other lines without a sale order picked, with the
 * line's own lots: {line: {...}, lots: [{lotNo, balance, qty, rate, mfgDate, expDate}]}.
 */
function eppRtlLots(string $id, string $site, string $dateIso): array
{
    $r = eppRtlLine($id, $site);
    $item = eppSoT($r['ITEM_CODE']);
    $loc = eppRtlLoc($item, $site);
    $mine = [];
    foreach (multiRec(
        "SELECT LOT_NO, " . eppSdpNumSql('QUANTITY') . " AS QTY FROM BCS_SO_ONLINE_LOT WHERE REF_ID = TO_NUMBER(:p_id)",
        [':p_id' => $id]
    ) ?: [] as $l) {
        $mine[eppSoT($l['LOT_NO'])] = (float)eppPoNumText($l['QTY']);
    }
    $list = array_keys($mine);
    if ($loc !== '') {
        $list = array_merge($list, eppAdiProcList(
            "store_bin_proc.get_item_lotnos(TO_DATE(:p_date, 'YYYY-MM-DD'), :p_item, :p_site, :p_loc)",
            [':p_date' => $dateIso, ':p_item' => $item, ':p_site' => $site, ':p_loc' => $loc]
        ));
    }
    $list = array_values(array_unique(array_filter($list, fn($x) => $x !== '')));
    sort($list);
    $lots = [];
    foreach ($list as $lot) {
        $others = (float)eppPoNumText(multiRec(
            "SELECT " . eppSdpNumSql('NVL(SUM(L.QUANTITY), 0)') . " AS Q
               FROM BCS_SO_ONLINE O JOIN BCS_SO_ONLINE_LOT L ON O.ID = L.REF_ID
              WHERE O.SALE_ORDER IS NULL AND O.SITE_CODE = :p_site AND L.LOT_NO = :p_lot AND L.ITEM_CODE = :p_item
                AND L.REF_ID <> TO_NUMBER(:p_id)",
            [':p_site' => $site, ':p_lot' => $lot, ':p_item' => $item, ':p_id' => $id]
        )[0]['Q'] ?? '');
        $bal = round(eppRtlBinStock($dateIso, $item, $site, $lot) - $others, 3);
        if ($bal <= 0 && !isset($mine[$lot])) {
            continue;
        }
        $stk = multiRec(
            "SELECT * FROM (SELECT " . eppSdpNumSql('RATE') . " AS RATE, TO_CHAR(MFG_DATE, 'YYYY-MM-DD') AS MFG, TO_CHAR(EXP_DATE, 'YYYY-MM-DD') AS EXP
                              FROM BCS_STOCK_BALANCE
                             WHERE ITEM_CODE = :p_item AND LOT_NO = :p_lot AND SITE_CODE = :p_site AND LOC_CODE = :p_loc
                             ORDER BY ASON_DATE DESC)
              WHERE ROWNUM = 1",
            [':p_item' => $item, ':p_lot' => $lot, ':p_site' => $site, ':p_loc' => $loc]
        )[0] ?? [];
        $lots[] = [
            'lotNo' => $lot, 'balance' => eppSdpQty(max(0.0, $bal)), 'qty' => isset($mine[$lot]) ? eppSdpQty($mine[$lot]) : '',
            'rate' => eppPoNumText($stk['RATE'] ?? ''), 'mfgDate' => (string)($stk['MFG'] ?? ''), 'expDate' => (string)($stk['EXP'] ?? ''),
        ];
    }
    return [
        'line' => [
            'id' => $id, 'tranNo' => eppSoT($r['TRAN_NO']), 'custName' => eppSoT($r['CUST_NAME']), 'state' => eppSoT($r['STATE_NAME']),
            'itemCode' => $item, 'descr' => eppSoT($r['DESCR']), 'qty' => eppSdpQty(eppPoNumText($r['QTY'])),
            'canPick' => eppSoT($r['SALE_ORDER']) === '' && eppSoT($r['INVOICE_NO']) === '',
        ],
        'lots' => $lots,
    ];
}

/** Saves a line's lots (they must add up to its quantity, each within its balance). */
function eppRtlSaveLots(string $id, array $in, string $site, string $dateIso, string $by): void
{
    $popup = eppRtlLots($id, $site, $dateIso);
    if (!$popup['line']['canPick']) {
        apiResponse(false, "This line already has a sale order; its lots can't change.", null, 409);
    }
    $bal = array_column($popup['lots'], 'balance', 'lotNo');
    $want = [];
    $sum = 0.0;
    foreach ($in as $x) {
        $lot = trim((string)($x['lotNo'] ?? ''));
        $q = is_numeric($x['qty'] ?? null) ? round((float)$x['qty'], 3) : 0.0;
        if ($q <= 0) {
            continue;
        }
        if (!isset($bal[$lot])) {
            apiResponse(false, "Lot {$lot} has no stock in bin " . EPP_RTL_BIN . " now. Please reopen the lots.", null, 400);
        }
        // The balance shown already leaves out what the other open lines picked (this line's own lots are in it).
        if ($q > (float)$bal[$lot] + 0.0005) {
            apiResponse(false, "Lot {$lot}: the balance is {$bal[$lot]}.", null, 400);
        }
        $want[$lot] = ($want[$lot] ?? 0.0) + $q;
        $sum += $q;
    }
    $need = (float)$popup['line']['qty'];
    if (abs($sum - $need) > 0.0005) {
        apiResponse(false, "The lots must add up to the order quantity {$popup['line']['qty']} (" . eppSdpQty($sum) . " entered).", null, 400);
    }
    $line = $popup['line'];
    $b = [':p_id' => $id];
    eppTaskExec("DELETE FROM BCS_SO_ONLINE_LOT WHERE REF_ID = TO_NUMBER(:p_id)", $b);
    foreach ($want as $lot => $q) {
        $ib = [':p_id' => $id, ':p_lot' => (string)$lot, ':p_qty' => eppSdpN($q, 3), ':p_tran' => $line['tranNo'], ':p_item' => $line['itemCode'], ':p_by' => $by];
        eppTaskExec(
            "INSERT INTO BCS_SO_ONLINE_LOT (REF_ID, LOT_NO, QUANTITY, TRAN_NO, ITEM_CODE, CHG_ON, CHG_BY)
             VALUES (TO_NUMBER(:p_id), :p_lot, " . eppItemNumSql(':p_qty') . ", :p_tran, :p_item, SYSDATE, :p_by)",
            $ib
        );
    }
}

/* ---------------------------------------------------------------- Get Data */

/** The web shop's orders of yesterday and today (array), or stops with the reason. */
function eppRtlApiOrders(): array
{
    if (!function_exists('curl_init')) {
        apiResponse(false, "The server can't call the web shop (PHP curl is missing).", null, 500);
    }
    $url = EPP_RTL_API . '?startDate=' . date('Y-m-d', strtotime('-1 day')) . '&endDate=' . date('Y-m-d');
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 15, CURLOPT_TIMEOUT => 60]);
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($body === false || $code < 200 || $code >= 300) {
        error_log("eppRtlApiOrders: {$url} -> HTTP {$code} {$err}");
        apiResponse(false, "The web shop didn't answer (" . ($err !== '' ? $err : "HTTP {$code}") . "). Please try again later.", null, 502);
    }
    $json = json_decode((string)$body, true);
    if (!is_array($json)) {
        error_log("eppRtlApiOrders: not JSON: " . substr((string)$body, 0, 300));
        apiResponse(false, "The web shop's answer couldn't be read. Please try again later.", null, 502);
    }
    return is_array($json['data'] ?? null) ? $json['data'] : [];
}

/** An item set up at the site (BCS_SITE_ITEMS), or ''. */
function eppRtlSiteItem(string $item, string $site): string
{
    static $cache = [];
    $k = "{$site}|{$item}";
    if (!isset($cache[$k])) {
        $cache[$k] = $item === '' ? '' : eppSoT(multiRec(
            "SELECT MAX(S.ITEM_CODE) AS I FROM BCS_SITE_ITEMS S JOIN BCS_ITEM I ON I.ITEM_CODE = S.ITEM_CODE
              WHERE S.SITE_CODE = :p_s AND S.ITEM_CODE = :p_i",
            [':p_s' => $site, ':p_i' => $item]
        )[0]['I'] ?? '');
    }
    return $cache[$k];
}

/** The web item's EPP item: its eppItemCode, else the item whose PHY_ATTRIB_1 is the SKU. */
function eppRtlItemOf(array $it, string $sku): string
{
    $epp = trim((string)($it['variant']['eppItemCode'] ?? ''));
    if ($epp !== '' && strtolower($epp) !== 'null') {
        $code = eppSoT(multiRec("SELECT MAX(ITEM_CODE) AS I FROM BCS_ITEM WHERE ITEM_CODE = :p_i", [':p_i' => $epp])[0]['I'] ?? '');
        if ($code !== '') {
            return $code;
        }
    }
    if ($sku === '') {
        return '';
    }
    return eppSoT(multiRec("SELECT MAX(ITEM_CODE) AS I FROM BCS_ITEM WHERE PHY_ATTRIB_1 = :p_s", [':p_s' => $sku])[0]['I'] ?? '');
}

/** Writes one web line (new, or the existing one while it has no sale order). Returns 1 when new. */
function eppRtlUpsert(array $v, string $site, string $by): int
{
    $num = fn($b) => eppItemNumSql($b);
    $sku = ctype_digit($v['sku']) ? $v['sku'] : '';
    $old = multiRec(
        "SELECT TO_CHAR(ID) AS ID, SALE_ORDER FROM BCS_SO_ONLINE
          WHERE TRAN_NO = :p_tran AND ITEM_CODE = :p_item AND SITE_CODE = :p_site AND NVL(REF_ITEMID, 0) = TO_NUMBER(:p_sku)",
        [':p_tran' => $v['tran'], ':p_item' => $v['item'], ':p_site' => $site, ':p_sku' => $sku === '' ? '0' : $sku]
    )[0] ?? null;
    $b = [
        ':p_date' => $v['date'], ':p_cust' => $v['cust'], ':p_state' => $v['state'], ':p_qty' => eppSdpN($v['qty'], 3),
        ':p_rate' => eppSdpN($v['rate'], 2), ':p_disc' => eppSdpN($v['disc'], 2), ':p_env' => $v['env'] ?: null, ':p_gst' => $v['gst'],
        ':p_net' => eppSdpN($v['net'], 2), ':p_cmpl' => $v['cmpl'] ?: null, ':p_by' => $by,
    ];
    if ($old) {
        if (eppSoT($old['SALE_ORDER']) !== '') {
            return 0;
        }
        $b[':p_id'] = (string)$old['ID'];
        eppTaskExec(
            "UPDATE BCS_SO_ONLINE
                SET TRAN_DATE = TO_DATE(:p_date, 'YYYY-MM-DD'), CUST_NAME = :p_cust, STATE_NAME = :p_state, QUANTITY = {$num(':p_qty')},
                    RATE = {$num(':p_rate')}, DISC_PERC = {$num(':p_disc')}, TAX_ENV = :p_env, GST_FLAG = :p_gst, NET_AMT = {$num(':p_net')},
                    ORD_CMPLDATE = TO_DATE(:p_cmpl, 'YYYY-MM-DD'), CHG_ON = SYSDATE, CHG_BY = :p_by
              WHERE ID = TO_NUMBER(:p_id)",
            $b
        );
        return 0;
    }
    $b += [':p_tran' => $v['tran'], ':p_site' => $site, ':p_item' => $v['item'], ':p_sku' => $sku === '' ? null : $sku];
    eppTaskExec(
        "INSERT INTO BCS_SO_ONLINE (TRAN_NO, TRAN_DATE, CUST_NAME, SITE_CODE, STATE_NAME, ITEM_CODE, QUANTITY, RATE, DISC_PERC, TAX_ENV,
                                    GST_FLAG, NET_AMT, ORD_CMPLDATE, REF_ITEMID, CHG_ON, CHG_BY)
         VALUES (:p_tran, TO_DATE(:p_date, 'YYYY-MM-DD'), :p_cust, :p_site, :p_state, :p_item, {$num(':p_qty')}, {$num(':p_rate')},
                 {$num(':p_disc')}, :p_env, :p_gst, {$num(':p_net')}, TO_DATE(:p_cmpl, 'YYYY-MM-DD'), TO_NUMBER(:p_sku), SYSDATE, :p_by)",
        $b
    );
    return 1;
}

/**
 * Get Data: the web orders into BCS_SO_ONLINE (as the old getRetailData). Returns {orders, added}. Cancelled orders,
 * lines without a quantity or amount, items not set up at the site, and web orders already brought in at another
 * company (they're counted in `elsewhere`) are skipped.
 */
function eppRtlFetch(array $data, string $site, string $dateIso, string $by): array
{
    $added = 0;
    $seen = 0;
    $elsewhere = [];
    foreach ($data as $d) {
        $tran = mb_substr(trim((string)($d['orderNumber'] ?? '')), 0, 50);
        if ($tran === '' || in_array(strtolower(trim((string)($d['currentStatus'] ?? ''))), ['cancelled', 'canceled'], true)) {
            continue;
        }
        $other = eppSoT(multiRec(
            "SELECT MAX(SITE_CODE) AS S FROM BCS_SO_ONLINE WHERE TRAN_NO = :p_tran AND SITE_CODE <> :p_site",
            [':p_tran' => $tran, ':p_site' => $site]
        )[0]['S'] ?? '');
        if ($other !== '') {
            $elsewhere[$other] = ($elsewhere[$other] ?? 0) + 1;
            continue;
        }
        $seen++;
        $cmpl = '';
        $created = trim((string)($d['createdAt'] ?? ''));
        if ($created !== '' && ($t = strtotime(substr(str_replace('T', ' ', $created), 0, 19))) !== false) {
            $cmpl = date('Y-m-d', $t);
        }
        $cust = mb_substr(mb_strtoupper(trim((string)($d['billing']['name'] ?? ''))), 0, 200);
        $state = mb_substr(mb_strtoupper(trim((string)($d['billing']['state'] ?? ''))), 0, 100);
        $gst = in_array($state, ['MH', 'MAHARASHTRA'], true) ? 'CGST-SGST' : 'IGST';
        $disc = (float)($d['pricing']['slabDiscountPercent'] ?? 0);
        foreach ((array)($d['items'] ?? []) as $it) {
            $sku = trim((string)($it['skuCode'] ?? ''));
            $qty = (int)($it['quantity'] ?? 0);
            $pay = (float)($it['payableAmount'] ?? 0); // GST inclusive
            if ($qty <= 0 || $pay <= 0) {
                continue;
            }
            $rate = (float)(($it['gstPercent'] ?? '') !== '' ? $it['gstPercent'] : 5);
            $pct = rtrim(rtrim(number_format($rate, 2, '.', ''), '0'), '.');
            $base = [
                'tran' => $tran, 'date' => $dateIso, 'cust' => $cust, 'state' => $state, 'disc' => $disc, 'gst' => $gst,
                'env' => EPP_RTL_TAX_ENV[$gst][$pct] ?? '', 'cmpl' => $cmpl, 'sku' => $sku,
            ];
            $parts = [];
            if ($sku !== '' && isset(EPP_RTL_COMBOS[$sku])) {
                $total = array_sum(array_map(fn($c) => $c[1] * $c[2], EPP_RTL_COMBOS[$sku]));
                foreach (EPP_RTL_COMBOS[$sku] as [$code, $per, $price]) {
                    $share = round($pay * ($price * $per) / $total, 2);
                    $parts[] = [$code, $qty * $per, $share];
                }
            } else {
                $parts[] = [eppRtlItemOf($it, $sku), in_array($sku, EPP_RTL_PACK5, true) ? $qty * 5 : $qty, round($pay, 2)];
            }
            foreach ($parts as [$code, $q, $net]) {
                $item = eppRtlSiteItem($code, $site);
                $lineRate = $q > 0 ? round(round($net / (1 + $rate / 100), 2) / $q, 2) : 0;
                if ($item === '' || $q <= 0 || $net <= 0 || $lineRate <= 0) {
                    continue;
                }
                $added += eppRtlUpsert($base + ['item' => $item, 'qty' => $q, 'rate' => $lineRate, 'net' => $net], $site, $by);
            }
        }
        $ub = [':p_date' => $dateIso, ':p_tran' => $tran, ':p_site' => $site];
        eppTaskExec(
            "UPDATE BCS_SO_ONLINE SET TRAN_DATE = TO_DATE(:p_date, 'YYYY-MM-DD') WHERE TRAN_NO = :p_tran AND SITE_CODE = :p_site AND INVOICE_NO IS NULL",
            $ub
        );
    }
    return ['orders' => $seen, 'added' => $added, 'elsewhere' => $elsewhere];
}

/* ---------------------------------------------------------------- Create Sale Order / Invoice */

/**
 * Create Sale Order: one EO order (type 5RT, authorized and despatched: STATUS C, SO_ITEMS QTY_DESP set) per web order
 * and item series, for the lines with lots and no order. Returns the orders made.
 */
function eppRtlCreateSo(string $site, string $by): array
{
    $num = fn($b) => eppItemNumSql($b);
    $cust = EPP_RTL_CUST;
    $groups = [];
    foreach (multiRec(
        "SELECT TO_CHAR(O.ID) AS ID, O.TRAN_NO, TO_CHAR(O.TRAN_DATE, 'YYYY-MM-DD') AS DT, O.CUST_NAME, O.ITEM_CODE,
                " . eppSdpNumSql('O.QUANTITY') . " AS QTY, O.TAX_ENV, S.ITEM_SER, S.UNIT, S.TAX_CHAP
           FROM BCS_SO_ONLINE O JOIN BCS_SITE_ITEMS S ON S.ITEM_CODE = O.ITEM_CODE AND S.SITE_CODE = O.SITE_CODE
          WHERE O.SALE_ORDER IS NULL AND O.SITE_CODE = :p_site AND EXISTS (SELECT 1 FROM BCS_SO_ONLINE_LOT L WHERE L.REF_ID = O.ID)
          ORDER BY O.TRAN_NO, O.ID",
        [':p_site' => $site]
    ) ?: [] as $r) {
        $groups[eppSoT($r['ITEM_SER']) . '|' . eppSoT($r['TRAN_NO'])][] = $r;
    }
    if (!$groups) {
        apiResponse(false, "No lines are waiting for a sale order (lines need their lots picked first).", null, 409);
    }
    $c = multiRec("SELECT CR_TERM FROM BCS_CUSTOMER WHERE CUST_CODE = :p_c", [':p_c' => $cust])[0] ?? [];
    $sc = multiRec(
        "SELECT PRICE_LIST, PRICE_LIST_CLG, TAX_CLASS FROM BCS_SITE_CUSTOMER WHERE CUST_CODE = :p_c AND SITE_CODE = :p_s",
        [':p_c' => $cust, ':p_s' => $site]
    )[0] ?? null;
    if (!$sc) {
        apiResponse(false, "Customer {$cust} isn't set up for {$site} (BCS_SITE_CUSTOMER).", null, 409);
    }
    $addr = multiRec(
        "SELECT * FROM (SELECT ADDR1, ADDR2, ADDR3, CITY, EMAIL_ADDR, PIN, STATE_CODE, TELE1, TELE2, TELE3, COUNT_CODE
                          FROM BCS_CUSTOMER_ADDR WHERE CUST_CODE = :p_c ORDER BY NVL(BILL_ADDR_FLAG, 'N') DESC, ID) WHERE ROWNUM = 1",
        [':p_c' => $cust]
    )[0] ?? [];
    [, $curr] = eppSoFin($site);
    $made = [];
    foreach ($groups as $key => $lines) {
        [$itemSer] = explode('|', $key, 2);
        $first = $lines[0];
        $soNo = eppSdpNeedId($site, EPP_RTL_ORDER_CAT);
        $hb = [
            ':p_so' => $soNo, ':p_type' => EPP_RTL_ORDER_TYPE, ':p_cat' => EPP_RTL_ORDER_CAT, ':p_date' => (string)$first['DT'], ':p_cust' => $cust,
            ':p_ser' => $itemSer ?: null, ':p_pord' => mb_substr(eppSoT($first['TRAN_NO']), 0, eppSoSize('CUST_PORD', 50)),
            ':p_pl' => eppSoT($sc['PRICE_LIST']) ?: null, ':p_plc' => eppSoT($sc['PRICE_LIST_CLG']) ?: null,
            ':p_cr' => eppSoT($c['CR_TERM'] ?? '') ?: null, ':p_site' => $site, ':p_curr' => $curr ?: 'INR',
            ':p_rem' => mb_substr(eppSoT($first['CUST_NAME']), 0, eppSoSize('REMARKS', 100)) ?: null,
            ':p_a1' => eppSoT($addr['ADDR1'] ?? '') ?: null, ':p_a2' => eppSoT($addr['ADDR2'] ?? '') ?: null, ':p_a3' => eppSoT($addr['ADDR3'] ?? '') ?: null,
            ':p_t1' => eppSoT($addr['TELE1'] ?? '') ?: null, ':p_t2' => eppSoT($addr['TELE2'] ?? '') ?: null, ':p_t3' => eppSoT($addr['TELE3'] ?? '') ?: null,
            ':p_mail' => trim((string)($addr['EMAIL_ADDR'] ?? '')) ?: null, ':p_city' => eppSoT($addr['CITY'] ?? '') ?: null,
            ':p_st' => eppSoT($addr['STATE_CODE'] ?? '') ?: null, ':p_cnt' => eppSoT($addr['COUNT_CODE'] ?? '') ?: null,
            ':p_pin' => eppSoT($addr['PIN'] ?? '') ?: null, ':p_by' => $by,
        ];
        eppTaskExec(
            "INSERT INTO BCS_SALES_ORDER (SALE_ORDER, ORDER_TYPE, ORDER_CAT, ORDER_DATE, CUST_CODE, CUST_CODE_DLV, CUST_CODE_BIL, ITEM_SER,
                                          CUST_PORD, PORD_DATE, PRICE_LIST, CR_TERM, SITE_CODE, CONFIRMED, CONF_DATE, CURR_CODE, EXCH_RATE,
                                          REMARKS, DLV_ADD1, DLV_ADD2, DLV_ADD3, DLV_TELE1, DLV_TELE2, DLV_TELE3, DLV_EMAIL, DLV_CITY,
                                          STATE_CODE_DLV, COUNT_CODE_DLV, DLV_PIN, STATUS, SITE_CODE_SHIP, STATUS_DATE, PRICE_LIST_CLG,
                                          CHG_ON, CHG_BY)
             VALUES (:p_so, :p_type, :p_cat, TO_DATE(:p_date, 'YYYY-MM-DD'), :p_cust, :p_cust, :p_cust, :p_ser, :p_pord,
                     TO_DATE(:p_date, 'YYYY-MM-DD'), :p_pl, :p_cr, :p_site, 'Y', SYSDATE, :p_curr, 1, :p_rem, :p_a1, :p_a2, :p_a3,
                     :p_t1, :p_t2, :p_t3, :p_mail, :p_city, :p_st, :p_cnt, :p_pin, 'C', :p_site, SYSDATE, :p_plc, SYSDATE, :p_by)",
            $hb
        );
        foreach ($lines as $l) {
            $db = [
                ':p_so' => $soNo, ':p_item' => eppSoT($l['ITEM_CODE']), ':p_site' => $site, ':p_qty' => eppPoNumText($l['QTY']),
                ':p_unit' => eppSoT($l['UNIT']) ?: null, ':p_cls' => eppSoT($sc['TAX_CLASS']) ?: null, ':p_chap' => eppSoT($l['TAX_CHAP']) ?: null,
                ':p_env' => eppSoT($l['TAX_ENV']) ?: null, ':p_by' => $by, ':o_id' => '',
            ];
            eppTaskExec(
                "INSERT INTO BCS_SO_DETAILS (SALE_ORDER, ITEM_CODE, SITE_CODE, QUANTITY, UNIT, TAX_CLASS, TAX_CHAP, TAX_ENV, STATUS, STATUS_DATE,
                                             CHG_ON, CHG_BY)
                 VALUES (:p_so, :p_item, :p_site, {$num(':p_qty')}, :p_unit, :p_cls, :p_chap, :p_env, 'C', SYSDATE, SYSDATE, :p_by)
                 RETURNING TO_CHAR(ID) INTO :o_id",
                $db,
                [':o_id']
            );
            $ib = [
                ':p_so' => $soNo, ':p_site' => $site, ':p_item' => eppSoT($l['ITEM_CODE']), ':p_ref' => (string)$db[':o_id'],
                ':p_qty' => eppPoNumText($l['QTY']), ':p_date' => (string)$first['DT'], ':p_unit' => eppSoT($l['UNIT']) ?: null,
            ];
            eppTaskExec(
                "INSERT INTO BCS_SO_ITEMS (SALE_ORDER, SITE_CODE, SCHEME_CODE, ITEM_FLAG, ITEM_CODE, ITEM_REF, QUANTITY, QTY_DESP, DATE_DESP, UNIT, NATURE)
                 VALUES (:p_so, :p_site, NULL, '.', :p_item, TO_NUMBER(:p_ref), {$num(':p_qty')}, {$num(':p_qty')}, TO_DATE(:p_date, 'YYYY-MM-DD'),
                         :p_unit, 'C')",
                $ib
            );
            $ub = [':p_so' => $soNo, ':p_ser' => $itemSer ?: null, ':p_id' => (string)$l['ID']];
            eppTaskExec("UPDATE BCS_SO_ONLINE SET SALE_ORDER = :p_so, ITEM_SER = :p_ser WHERE ID = TO_NUMBER(:p_id) AND SALE_ORDER IS NULL", $ub);
        }
        $made[] = $soNo;
    }
    return $made;
}

/**
 * Create Invoice: per sale order with lots and no invoice, the EI despatch (authorized, dated today), its lots from bin
 * CAYURVED (tax, allocation) and the invoice with all postings (eppSdpPost: stock issue, S-DSP / S-INV, receivable, IBCA;
 * no S4 or order quantities, as the old page). Returns the invoices made.
 */
function eppRtlCreateInvoice(string $site, string $dateIso, string $empCode): array
{
    $num = fn($b) => eppItemNumSql($b);
    $by = eppSoBy($empCode);
    [$year] = eppPoYear();
    [$fe, $curr, $rt] = eppSoFin($site);
    $orders = array_map(fn($r) => eppSoT($r['SALE_ORDER']), multiRec(
        "SELECT DISTINCT O.SALE_ORDER FROM BCS_SO_ONLINE O
          WHERE O.SITE_CODE = :p_site AND O.SALE_ORDER IS NOT NULL AND O.INVOICE_NO IS NULL
            AND EXISTS (SELECT 1 FROM BCS_SO_ONLINE_LOT L WHERE L.REF_ID = O.ID)
          ORDER BY 1",
        [':p_site' => $site]
    ) ?: []);
    if (!$orders) {
        apiResponse(false, "No sale orders are waiting for an invoice.", null, 409);
    }
    $gst = eppSoT(multiRec("SELECT GST_NO FROM BCS_CUSTOMER WHERE CUST_CODE = :p_c", [':p_c' => EPP_RTL_CUST])[0]['GST_NO'] ?? '');
    $made = [];
    foreach ($orders as $soNo) {
        $so = multiRec(
            "SELECT TO_CHAR(ORDER_DATE, 'YYYY-MM-DD') AS ORD_ISO, PRICE_LIST_CLG FROM BCS_SALES_ORDER WHERE SALE_ORDER = :p_so",
            [':p_so' => $soNo]
        )[0] ?? null;
        if (!$so) {
            eppSdpFail("Sale order {$soNo} wasn't found.");
        }
        $despId = eppSdpNeedId($site, 'EI');
        $hb = [
            ':p_id' => $despId, ':p_date' => $dateIso, ':p_so' => $soNo, ':p_curr' => $curr ?: 'INR', ':p_rt' => $rt ?: '1',
            ':p_by' => $by, ':p_gst' => $gst ?: null,
        ];
        eppTaskExec(
            "INSERT INTO BCS_SO_DESPATCH (DESP_ID, DESP_DATE, EFF_DATE, SITE_CODE, SORD_NO, SORD_DATE, CUST_CODE, CUST_CODE_DLV, DLV_ADD1,
                                          DLV_ADD2, DLV_ADD3, DLV_CITY, DLV_PIN, COUNT_CODE_DLV, STATE_CODE_DLV, DLV_TELE1, DLV_TELE2,
                                          DLV_TELE3, GP_DATE, GR_DATE, REMARKS, CONFIRMED, CONF_DATE, STATUS, NO_ART, CURR_CODE, EXCH_RATE,
                                          TOT_VALUE, INVOICE_NO, CHG_ON, CHG_BY, GST_NO, DLV_GST_NO)
             SELECT :p_id, TO_DATE(:p_date, 'YYYY-MM-DD'), TO_DATE(:p_date, 'YYYY-MM-DD'), S.SITE_CODE, S.SALE_ORDER, S.ORDER_DATE,
                    S.CUST_CODE, S.CUST_CODE_DLV, S.DLV_ADD1, S.DLV_ADD2, S.DLV_ADD3, S.DLV_CITY, S.DLV_PIN, S.COUNT_CODE_DLV,
                    S.STATE_CODE_DLV, S.DLV_TELE1, S.DLV_TELE2, S.DLV_TELE3, S.ORDER_DATE, S.ORDER_DATE, S.CUST_PORD, 'Y', SYSDATE,
                    'C', 1, :p_curr, {$num(':p_rt')}, 0, :p_id, SYSDATE, :p_by, :p_gst, :p_gst
               FROM BCS_SALES_ORDER S WHERE S.SALE_ORDER = :p_so",
            $hb
        );
        $db = [':p_id' => $despId, ':p_site' => $site];
        eppTaskExec(
            "INSERT INTO BCS_TRAN_DECLARATION (TRAN_ID, DESCR, DECL_ID)
             SELECT :p_id, DESCR, ID FROM BCS_SITE_DECLARATION WHERE STATUS = 'A' AND DEFAULT_PRINT = 'Y' AND SITE_CODE = :p_site AND TRAN_REF = 'S-INV'",
            $db
        );
        $ob = [':p_id' => $despId, ':p_so' => $soNo];
        eppTaskExec("UPDATE BCS_SO_ONLINE SET INVOICE_NO = :p_id WHERE SALE_ORDER = :p_so AND INVOICE_NO IS NULL", $ob);

        foreach (multiRec(
            "SELECT O.ITEM_CODE, L.LOT_NO, " . eppSdpNumSql('L.QUANTITY') . " AS QTY, " . eppSdpNumSql('O.RATE') . " AS RATE,
                    " . eppSdpNumSql('NVL(O.RATE_CLG, 0)') . " AS CLG, O.TAX_ENV,
                    (SELECT TO_CHAR(MAX(D.ID)) FROM BCS_SO_DETAILS D WHERE D.SALE_ORDER = O.SALE_ORDER AND D.ITEM_CODE = O.ITEM_CODE) AS SODET,
                    (SELECT MAX(D.TAX_CHAP) FROM BCS_SO_DETAILS D WHERE D.SALE_ORDER = O.SALE_ORDER AND D.ITEM_CODE = O.ITEM_CODE) AS CHAP,
                    (SELECT MAX(D.TAX_CLASS) FROM BCS_SO_DETAILS D WHERE D.SALE_ORDER = O.SALE_ORDER AND D.ITEM_CODE = O.ITEM_CODE) AS CLS,
                    (SELECT MAX(S.UNIT) FROM BCS_SITE_ITEMS S WHERE S.ITEM_CODE = O.ITEM_CODE AND S.SITE_CODE = O.SITE_CODE) AS UNIT
               FROM BCS_SO_ONLINE O JOIN BCS_SO_ONLINE_LOT L ON O.ID = L.REF_ID
              WHERE O.SALE_ORDER = :p_so
              ORDER BY O.ID, L.LOT_NO",
            [':p_so' => $soNo]
        ) ?: [] as $l) {
            $item = eppSoT($l['ITEM_CODE']);
            $lot = eppSoT($l['LOT_NO']);
            $q = (float)eppPoNumText($l['QTY']);
            $rate = (float)eppPoNumText($l['RATE']);
            $loc = eppRtlLoc($item, $site);
            $clgRate = eppSdpLotPrice(eppSoT($so['PRICE_LIST_CLG']), $item, $lot);
            $lb = [
                ':p_id' => $despId, ':p_so' => $soNo, ':p_item' => $item, ':p_lot' => $lot, ':p_bin' => EPP_RTL_BIN, ':p_qty' => eppSdpN($q, 3),
                ':p_loc' => $loc ?: null, ':p_unit' => eppSoT($l['UNIT']) ?: null, ':p_rate' => eppSdpN($rate, 2), ':p_site' => $site,
                ':p_date' => $dateIso, ':p_by' => $by, ':p_clg' => eppSdpN($clgRate), ':p_sodet' => (string)$l['SODET'], ':o_id' => '',
            ];
            $bal = fn($c) => "(SELECT MAX(B.{$c}) KEEP (DENSE_RANK LAST ORDER BY B.ASON_DATE) FROM BCS_STOCK_BALANCE B
                                WHERE B.LOT_NO = :p_lot AND B.ITEM_CODE = :p_item AND B.SITE_CODE = :p_site AND B.ASON_DATE <= TO_DATE(:p_date, 'YYYY-MM-DD'))";
            eppTaskExec(
                "INSERT INTO BCS_DESPATCH_DETAILS (DESP_ID, SORD_NO, ITEM_CODE_ORD, ITEM_CODE, LOT_NO, BIN_NO, QUANTITY_ORD, QUANTITY, LOC_CODE,
                                                   STATUS, UNIT_STD, UNIT, QUANTITY_STDUOM, RATE_STDUOM, INVOICE_ID, NO_ART, SITE_CODE, MFG_DATE,
                                                   EXP_DATE, CHG_DATE, CHG_USER, SITE_CODE_MFG, RATE_CLG, TAX_AMT, DISC_AMT, RATE_STD, COST_RATE,
                                                   LINE_TYPE, SCHEME_DISC, SODET_ID)
                 VALUES (:p_id, :p_so, :p_item, :p_item, :p_lot, :p_bin, {$num(':p_qty')}, {$num(':p_qty')}, :p_loc, 'C', :p_unit, :p_unit,
                         {$num(':p_qty')}, {$num(':p_rate')}, :p_id, 0, :p_site, {$bal('MFG_DATE')}, {$bal('EXP_DATE')}, SYSDATE, :p_by,
                         :p_site, {$num(':p_clg')}, 0, 0, {$num(':p_rate')}, {$bal('RATE')}, 'C', 0, TO_NUMBER(:p_sodet))
                 RETURNING TO_CHAR(ID) INTO :o_id",
                $lb,
                [':o_id']
            );
            $detId = (string)$lb[':o_id'];
            // As the old page: tax on the despatch date, the clearing amount from the web line's clearing rate.
            $tax = eppSdpTaxIns($despId, $dateIso, $item, $lot, $fe, eppSoT($l['CHAP']), eppSoT($l['CLS']), eppSoT($l['TAX_ENV']),
                round($rate * $q, 2), round((float)eppPoNumText($l['CLG']) * $q, 2), $detId, $by);
            if ($tax === null) {
                eppSdpFail("The tax of {$item} (lot {$lot}, order {$soNo}) couldn't be worked out.");
            }
            $tb = [':p_tax' => eppSdpN($tax, 2), ':p_det' => $detId];
            eppTaskExec("UPDATE BCS_DESPATCH_DETAILS SET TAX_AMT = {$num(':p_tax')} WHERE ID = TO_NUMBER(:p_det)", $tb);
            eppSdpStock('alloc', $dateIso, $item, $site, $lot, EPP_RTL_BIN, $q, $loc, $despId, 'S-INV');
        }
        eppSdpPost($despId, [
            'site' => $site, 'fe' => $fe, 'year' => $year, 'by' => $by, 'empCode' => $empCode,
            'rnd' => null, 'credit' => [], 'retail' => true,
        ]);
        $made[] = $despId;
    }
    return $made;
}

/* ---------------------------------------------------------------- Retail Sales Order (old retail_order.php) */

/*
 * Bulk Retail Sales Order: web orders keyed in by hand into BCS_SO_ONLINE (one item and batch per entry), for when
 * Get Data can't bring them in. They then go through Retail Sales (lots, sale order, invoice) like the others.
 *
 *   price  the kind's fixed web price (MSY / MSBY), else the batch's 1GMRP trade price × 0.8 (FN_SDL_GET_BATCH_TP)
 *   rate   price less OVD %, without the tax: price × (1 - ovd/100) / (1 + tax/100)
 *   net    qty × price × (1 - ovd/100) (tax inclusive); RATE_CLG = the price
 *
 * Not carried over: the unused "Spl Discount" field, the state glued onto the customer name, and the list showing every
 * company's open lines.
 */
const EPP_RTO_PROC = 'retail_order.php';
const EPP_RTO_SCREEN = 'Retail Sales Order';
const EPP_RTO_LOC = 'FRSH';                       // the batches offered (as the old page)
const EPP_RTO_ITEM_SERS = ['MG', 'EX', 'TR'];
const EPP_RTO_TP_LIST = '1GMRP';
const EPP_RTO_KINDS = [
    'msy150'  => ['label' => 'MSY 150', 'price' => 1950],
    'msy30'   => ['label' => 'MSY 30', 'price' => 2250],
    'msby150' => ['label' => 'MSBY 150', 'price' => 1950],
    'msby30'  => ['label' => 'MSBY 30', 'price' => 2250],
    'pottali' => ['label' => 'Pottali', 'price' => null],
    'cayprd'  => ['label' => 'CAy Product', 'price' => null],
];
const EPP_RTO_STATES = [
    'Andhra Pradesh', 'Arunachal Pradesh', 'Assam', 'Bihar', 'Chhattisgarh', 'Goa', 'Gujarat', 'Haryana', 'Himachal Pradesh',
    'Jharkhand', 'Karnataka', 'Kerala', 'Madhya Pradesh', 'Maharashtra', 'Manipur', 'Meghalaya', 'Mizoram', 'Nagaland', 'Odisha',
    'Punjab', 'Rajasthan', 'Sikkim', 'Tamil Nadu', 'Telangana', 'Tripura', 'Uttarakhand', 'Uttar Pradesh', 'West Bengal',
    'Andaman and Nicobar Islands', 'Chandigarh', 'Dadra and Nagar Haveli and Daman and Diu', 'Delhi', 'Jammu and Kashmir', 'Ladakh',
    'Lakshadweep', 'Puducherry',
];

function eppRtoAccess(string $empCode, bool $needEdit = false): string
{
    return eppItemAccess($empCode, EPP_RTO_PROC, EPP_RTO_SCREEN, null, $needEdit);
}

/** GST type of a state (Maharashtra: CGST-SGST, else IGST). */
function eppRtoGst(string $state): string
{
    return in_array(mb_strtoupper(trim($state)), ['MH', 'MAHARASHTRA'], true) ? 'CGST-SGST' : 'IGST';
}

/** The items that can be keyed in: [{value, label}]. */
function eppRtoItems(string $site): array
{
    $sers = implode(', ', array_map(fn($s) => "'{$s}'", EPP_RTO_ITEM_SERS));
    return array_map(fn($r) => ['value' => eppSoT($r['V']), 'label' => eppSoT($r['V']) . ' - ' . eppSoT($r['D'])], multiRec(
        "SELECT A.ITEM_CODE AS V, B.DESCR AS D FROM BCS_SITE_ITEMS A JOIN BCS_ITEM B ON B.ITEM_CODE = A.ITEM_CODE
          WHERE B.STATUS = 'A' AND A.SITE_CODE = :p_site AND B.ITEM_SER IN ({$sers})
          ORDER BY B.DESCR, A.ITEM_CODE",
        [':p_site' => $site]
    ) ?: []);
}

/** An item's batches at FRSH with their trade price: [{lotNo, tp}]. */
function eppRtoLots(string $site, string $item, string $dateIso): array
{
    $lots = eppAdiProcList(
        "store_bin_proc.get_item_lotnos(TO_DATE(:p_date, 'YYYY-MM-DD'), :p_item, :p_site, :p_loc)",
        [':p_date' => $dateIso, ':p_item' => $item, ':p_site' => $site, ':p_loc' => EPP_RTO_LOC]
    );
    return array_map(fn($lot) => ['lotNo' => $lot, 'tp' => eppPoNumText(multiRec(
        "SELECT " . eppSdpNumSql('FN_SDL_GET_BATCH_TP(:p_pl, :p_item, :p_lot)') . " AS TP FROM DUAL",
        [':p_pl' => EPP_RTO_TP_LIST, ':p_item' => $item, ':p_lot' => $lot]
    )[0]['TP'] ?? '')], $lots);
}

/** The open lines keyed in or brought in at the site (no sale order, no invoice), newest first. */
function eppRtoPending(string $site): array
{
    return array_map(fn($r) => [
        'id' => (string)$r['ID'], 'tranNo' => eppSoT($r['TRAN_NO']), 'date' => (string)$r['DT'], 'custName' => eppSoT($r['CUST_NAME']),
        'state' => eppSoT($r['STATE_NAME']), 'itemCode' => eppSoT($r['ITEM_CODE']), 'descr' => eppSoT($r['DESCR']),
        'lotNo' => eppSoT($r['LOT_NO']), 'qty' => eppSdpQty(eppPoNumText($r['QTY'])), 'ovd' => eppPoNumText($r['OVD']),
        'rate' => eppSdpMoney(eppPoNumText($r['RATE'])), 'netAmt' => eppSdpMoney(eppPoNumText($r['NET'])),
    ], multiRec(
        "SELECT TO_CHAR(O.ID) AS ID, O.TRAN_NO, TO_CHAR(O.TRAN_DATE, 'YYYY-MM-DD') AS DT, O.CUST_NAME, O.STATE_NAME, O.ITEM_CODE, I.DESCR,
                O.LOT_NO, " . eppSdpNumSql('O.QUANTITY') . " AS QTY, " . eppSdpNumSql('NVL(O.DISC_PERC, 0)') . " AS OVD,
                " . eppSdpNumSql('O.RATE') . " AS RATE, " . eppSdpNumSql('NVL(O.NET_AMT, 0)') . " AS NET
           FROM BCS_SO_ONLINE O LEFT JOIN BCS_ITEM I ON I.ITEM_CODE = O.ITEM_CODE
          WHERE O.SITE_CODE = :p_site AND O.SALE_ORDER IS NULL AND O.INVOICE_NO IS NULL
          ORDER BY O.ID DESC",
        [':p_site' => $site]
    ) ?: []);
}

/** The price, rate and net of an entry (see the top). */
function eppRtoAmounts(?float $fixed, float $tp, float $qty, float $ovd, float $tax): array
{
    $price = $fixed ?? round($tp * 0.8, 2);
    $after = $price * (1 - $ovd / 100);
    return ['price' => $price, 'rate' => round($after / (1 + $tax / 100), 2), 'net' => round($qty * $after, 2)];
}

/** Checks and saves one entry; stops with the field errors. */
function eppRtoSave(array $in, string $site, string $dateIso, string $by): void
{
    $num = fn($b) => eppItemNumSql($b);
    $e = [];
    $tran = mb_strtoupper(trim((string)($in['tranNo'] ?? '')));
    $cust = mb_strtoupper(trim(preg_replace('/\s+/u', ' ', (string)($in['custName'] ?? ''))));
    $state = trim((string)($in['state'] ?? ''));
    $item = trim((string)($in['itemCode'] ?? ''));
    $lot = trim((string)($in['lotNo'] ?? ''));
    $kind = (string)($in['kind'] ?? '');
    $qtyIn = trim((string)($in['qty'] ?? ''));
    $ovdIn = trim((string)($in['ovd'] ?? ''));
    $taxIn = (string)($in['tax'] ?? '');

    if ($tran === '') {
        $e['tranNo'] = "Please enter the order ID.";
    } elseif (mb_strlen($tran) > 50) {
        $e['tranNo'] = "The order ID can be 50 characters at most.";
    }
    if ($cust === '') {
        $e['custName'] = "Please enter the customer name.";
    } elseif (mb_strlen($cust) > 200) {
        $e['custName'] = "The name can be 200 characters at most.";
    }
    if (!in_array($state, EPP_RTO_STATES, true)) {
        $e['state'] = "Please select the state.";
    }
    $items = array_column(eppRtoItems($site), 'label', 'value');
    $tp = null;
    if (!isset($items[$item])) {
        $e['itemCode'] = "Please select an item of this company (series " . implode(', ', EPP_RTO_ITEM_SERS) . ").";
    } elseif ($lot === '') {
        $e['lotNo'] = "Please select the batch.";
    } else {
        $lots = array_column(eppRtoLots($site, $item, $dateIso), 'tp', 'lotNo');
        if (!array_key_exists($lot, $lots)) {
            $e['lotNo'] = "Batch {$lot} has no stock at " . EPP_RTO_LOC . " now.";
        } else {
            $tp = (float)($lots[$lot] ?: 0);
        }
    }
    if (!is_numeric($qtyIn) || (float)$qtyIn <= 0) {
        $e['qty'] = "Please enter the quantity.";
    } elseif (round((float)$qtyIn, 3) != (float)$qtyIn) {
        $e['qty'] = "The quantity can have 3 decimals at most.";
    }
    if (!is_numeric($ovdIn) || (float)$ovdIn < 0 || (float)$ovdIn >= 100) {
        $e['ovd'] = "Please enter the OVD % (0 to 99.99).";
    }
    if (!in_array($taxIn, ['5', '12'], true)) {
        $e['tax'] = "Please select the tax %.";
    }
    if (!isset(EPP_RTO_KINDS[$kind])) {
        $e['kind'] = "Please choose the product kind.";
    }
    $fixed = isset(EPP_RTO_KINDS[$kind]) ? EPP_RTO_KINDS[$kind]['price'] : null;
    if (!$e && $fixed === null && $tp <= 0) {
        $e['lotNo'] = "Batch {$lot} has no " . EPP_RTO_TP_LIST . " trade price.";
    }
    if (!$e) {
        $done = eppSoT(multiRec(
            "SELECT MAX(NVL(INVOICE_NO, SALE_ORDER)) AS D FROM BCS_SO_ONLINE
              WHERE TRAN_NO = :p_tran AND (SALE_ORDER IS NOT NULL OR INVOICE_NO IS NOT NULL)",
            [':p_tran' => $tran]
        )[0]['D'] ?? '');
        $other = eppSoT(multiRec(
            "SELECT MAX(SITE_CODE) AS S FROM BCS_SO_ONLINE WHERE TRAN_NO = :p_tran AND SITE_CODE <> :p_site",
            [':p_tran' => $tran, ':p_site' => $site]
        )[0]['S'] ?? '');
        if ($done !== '') {
            $e['tranNo'] = "Order {$tran} already has sale order / invoice {$done}; items can't be added to it.";
        } elseif ($other !== '') {
            $e['tranNo'] = "Order {$tran} was already brought in at {$other}.";
        }
    }
    if ($e) {
        apiResponse(false, reset($e), null, 400, $e);
    }

    $qty = round((float)$qtyIn, 3);
    $tax = (float)$taxIn;
    $gst = eppRtoGst($state);
    $a = eppRtoAmounts($fixed === null ? null : (float)$fixed, (float)$tp, $qty, round((float)$ovdIn, 2), $tax);
    $ser = eppSoT(multiRec(
        "SELECT MAX(ITEM_SER) AS S FROM BCS_SITE_ITEMS WHERE ITEM_CODE = :p_i AND SITE_CODE = :p_s",
        [':p_i' => $item, ':p_s' => $site]
    )[0]['S'] ?? '');
    $b = [
        ':p_tran' => $tran, ':p_date' => $dateIso, ':p_site' => $site, ':p_cust' => $cust, ':p_state' => mb_strtoupper($state),
        ':p_item' => $item, ':p_ser' => $ser ?: null, ':p_qty' => eppSdpN($qty, 3), ':p_rate' => eppSdpN($a['rate'], 2),
        ':p_clg' => eppSdpN($a['price'], 2), ':p_ovd' => eppSdpN((float)$ovdIn, 2), ':p_lot' => $lot,
        ':p_env' => EPP_RTL_TAX_ENV[$gst][$taxIn], ':p_gst' => $gst, ':p_net' => eppSdpN($a['net'], 2), ':p_by' => $by,
    ];
    eppTaskExec(
        "INSERT INTO BCS_SO_ONLINE (TRAN_NO, TRAN_DATE, SITE_CODE, CUST_NAME, STATE_NAME, ITEM_CODE, ITEM_SER, QUANTITY, RATE, RATE_CLG,
                                    DISC_PERC, LOT_NO, TAX_ENV, GST_FLAG, NET_AMT, CHG_ON, CHG_BY)
         VALUES (:p_tran, TO_DATE(:p_date, 'YYYY-MM-DD'), :p_site, :p_cust, :p_state, :p_item, :p_ser, {$num(':p_qty')}, {$num(':p_rate')},
                 {$num(':p_clg')}, {$num(':p_ovd')}, :p_lot, :p_env, :p_gst, {$num(':p_net')}, SYSDATE, :p_by)",
        $b
    );
}

/** Deletes an open line of the site (and the lots picked for it on Retail Sales). */
function eppRtoDelete(string $id, string $site): void
{
    $r = ctype_digit($id) ? (multiRec(
        "SELECT SALE_ORDER, INVOICE_NO FROM BCS_SO_ONLINE WHERE ID = TO_NUMBER(:p_id) AND SITE_CODE = :p_site",
        [':p_id' => $id, ':p_site' => $site]
    )[0] ?? null) : null;
    if (!$r) {
        apiResponse(false, "This line wasn't found for the chosen company.", null, 404);
    }
    if (eppSoT($r['SALE_ORDER']) !== '' || eppSoT($r['INVOICE_NO']) !== '') {
        apiResponse(false, "This line already has a sale order; it can't be deleted.", null, 409);
    }
    $b = [':p_id' => $id];
    eppTaskExec("DELETE FROM BCS_SO_ONLINE_LOT WHERE REF_ID = TO_NUMBER(:p_id)", $b);
    $b = [':p_id' => $id];
    eppTaskExec("DELETE FROM BCS_SO_ONLINE WHERE ID = TO_NUMBER(:p_id) AND SALE_ORDER IS NULL AND INVOICE_NO IS NULL", $b);
}
