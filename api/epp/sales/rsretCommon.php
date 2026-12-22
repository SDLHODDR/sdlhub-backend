<?php
/*
 * Sales > Transaction > Sale Return (Retail Sales) (old so_return_retail.php + so_return_sv.php?retailSaleReturn). No task.
 *
 * A retail invoice (BCS_SO_ONLINE.INVOICE_NO, made by Retail Sales) is shown as the old page did; Return takes the whole
 * invoice back in one go and authorizes it at once, as the old page:
 *   BCS_SO_RETURN (series SR, TRAN_TYPE OR, Complete) with one line per invoice lot line, back to bin CAYURVED, tax S-RET
 *   on the order date; BCS_SO_ONLINE.SRET_NO = the return; then the Sale Return authorizing (stock back, credit note
 *   'CRNRCP' with its "so_cr_note" task, the S-RET gentran), without the cash discount debit note or S4 (as the old page).
 *
 * Not carried over (old bugs): the invoice could be returned twice when two people pressed Return together (the online
 * lines are now locked first); every line had line number 1 in the credit note too (kept: the old Sale Return does the
 * same); the credit note's approver was picked by the stock cost (now by the credit note's amount, as Sale Return).
 */

require_once __DIR__ . "/sretCommon.php";
require_once __DIR__ . "/retailCommon.php";

const EPP_RSR_PROC = 'so_return_retail.php';
const EPP_RSR_SCREEN = 'Sale Return (Retail Sales)';
const EPP_RSR_FROM = '2022-04-01'; // the old picker's first date

function eppRsrAccess(string $empCode, bool $needEdit = false): string
{
    return eppItemAccess($empCode, EPP_RSR_PROC, EPP_RSR_SCREEN, null, $needEdit);
}

const EPP_RSR_PICK = 100;  // invoices the picker opens with (there are tens of thousands)
const EPP_RSR_FOUND = 50;  // invoices a search returns

/**
 * The site's retail invoices not yet returned, latest first: [{value, label}]. Without $q the latest EPP_RSR_PICK (plus
 * $keep); with $q (invoice no, web order no or customer, any part) the first EPP_RSR_FOUND that match.
 */
function eppRsrInvoices(string $site, string $keep = '', string $q = ''): array
{
    [, , $to] = eppPoYear();
    $q = mb_strtoupper(trim($q));
    $b = [':p_site' => $site, ':p_to' => $to === '' ? null : $to, ':p_keep' => $keep === '' ? null : $keep];
    $find = '';
    if ($q !== '') {
        $find = " AND (UPPER(O.INVOICE_NO) LIKE :p_q OR UPPER(O.TRAN_NO) LIKE :p_q OR UPPER(O.CUST_NAME) LIKE :p_q)";
        $b[':p_q'] = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
        $find = str_replace('LIKE :p_q', "LIKE :p_q ESCAPE '\\'", $find);
    }
    $max = $q === '' ? EPP_RSR_PICK : EPP_RSR_FOUND;
    return eppPoOptions(
        "SELECT V, D FROM (
            SELECT O.INVOICE_NO AS V, O.INVOICE_NO || ' - ' || MIN(O.TRAN_NO) || ' - ' || MIN(O.CUST_NAME) AS D
              FROM BCS_SO_ONLINE O
             WHERE O.SITE_CODE = :p_site AND O.INVOICE_NO IS NOT NULL
               AND ((O.SRET_NO IS NULL AND O.TRAN_DATE BETWEEN DATE '" . EPP_RSR_FROM . "' AND TO_DATE(NVL(:p_to, '3000-03-31'), 'YYYY-MM-DD'){$find})
                    OR O.INVOICE_NO = :p_keep)
             GROUP BY O.INVOICE_NO
             ORDER BY CASE WHEN O.INVOICE_NO = :p_keep THEN 0 ELSE 1 END, MAX(O.TRAN_DATE) DESC, O.INVOICE_NO DESC)
          WHERE ROWNUM <= {$max}",
        $b
    );
}

/** How many retail invoices of the site aren't returned yet (the picker's count). */
function eppRsrPendingCount(string $site): int
{
    [, , $to] = eppPoYear();
    return (int)(multiRec(
        "SELECT COUNT(DISTINCT O.INVOICE_NO) AS N FROM BCS_SO_ONLINE O
          WHERE O.SITE_CODE = :p_site AND O.INVOICE_NO IS NOT NULL AND O.SRET_NO IS NULL
            AND O.TRAN_DATE BETWEEN DATE '" . EPP_RSR_FROM . "' AND TO_DATE(NVL(:p_to, '3000-03-31'), 'YYYY-MM-DD')",
        [':p_site' => $site, ':p_to' => $to === '' ? null : $to]
    )[0]['N'] ?? 0);
}

/** The site's retail returns (month list / table view), as Sale Return's rows. */
function eppRsrRows(string $site, string $month = ''): array
{
    $retail = "R.TRAN_TYPE = 'OR'"; // retail returns (old so_return_sv.php: TRAN_TYPE OR; Sale Return makes SR)
    if ($month !== '') {
        return eppSrtRows(
            "R.SITE_CODE = :p_site AND TRUNC(R.TRAN_DATE, 'MM') = TO_DATE(:p_mon, 'YYYY-MM') AND {$retail}",
            [':p_site' => $site, ':p_mon' => $month]
        );
    }
    [, $fr, $to] = eppPoYear();
    if ($fr === '' || $to === '') {
        return [];
    }
    return eppSrtRows(
        "R.SITE_CODE = :p_site AND R.TRAN_DATE BETWEEN TO_DATE(:p_fr, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD') AND {$retail}",
        [':p_site' => $site, ':p_fr' => $fr, ':p_to' => $to],
        true
    );
}

/** Any return of the invoice not cancelled (when the online lines carry no SRET_NO), or ''. */
function eppRsrReturnOf(string $inv): string
{
    $r = multiRec(
        "SELECT MAX(R.TRAN_ID) AS T FROM BCS_SO_RETURN R WHERE R.INVOICE_ID = :p_inv AND NVL(R.STATUS, 'N') <> 'X'",
        [':p_inv' => $inv]
    );
    return eppSoT($r[0]['T'] ?? '');
}

/**
 * A retail invoice of the site as the old page showed it: {invoiceId, invDate, online {tranNo, more, date, custName, state},
 * soNo, soDate, billTo {name, lines[], gstState, gstCode, gstNo, panNo}, lines [{lotNo, itemCode, descr, free, mrp, rate,
 * qty, scheme, amount}], gross, taxes, rounding, total, ret|null, canReturn}; null when it isn't one.
 */
function eppRsrLoad(string $inv, string $site): ?array
{
    $o = multiRec(
        "SELECT MIN(TRAN_NO) AS TRAN_NO, COUNT(DISTINCT TRAN_NO) AS N, TO_CHAR(MIN(TRAN_DATE), 'YYYY-MM-DD') AS DT, MIN(CUST_NAME) AS CN,
                MIN(STATE_NAME) AS ST, MAX(SRET_NO) AS SRET
           FROM BCS_SO_ONLINE WHERE INVOICE_NO = :p_inv AND SITE_CODE = :p_site",
        [':p_inv' => $inv, ':p_site' => $site]
    )[0] ?? [];
    if (eppSoT($o['TRAN_NO'] ?? '') === '') {
        return null;
    }
    $i = multiRec(
        "SELECT I.INVOICE_ID, TO_CHAR(I.TRAN_DATE, 'YYYY-MM-DD') AS INV_ISO, I.SALE_ORDER, TO_CHAR(S.ORDER_DATE, 'YYYY-MM-DD') AS SO_ISO,
                I.CUST_CODE, I.CONFIRMED, D.GST_NO, " . eppSdpNumSql('NVL(I.ROUND_ADJ, 0)') . " AS RND, S.PRICE_LIST_CLG
           FROM BCS_SO_INVOICE I
           JOIN BCS_SO_DESPATCH D ON D.DESP_ID = I.INVOICE_ID
           LEFT JOIN BCS_SALES_ORDER S ON S.SALE_ORDER = I.SALE_ORDER
          WHERE I.INVOICE_ID = :p_inv AND I.SITE_CODE = :p_site",
        [':p_inv' => $inv, ':p_site' => $site]
    )[0] ?? null;
    if (!$i) {
        return null;
    }
    $cust = eppSoT($i['CUST_CODE']);
    $c = multiRec(
        "SELECT C.CUST_NAME, C.PAN_NO, A.ADDR1, A.ADDR2, A.ADDR3, A.CITY, A.PIN, A.TELE1, A.TELE2, A.TELE3
           FROM BCS_CUSTOMER C
           LEFT JOIN (SELECT * FROM BCS_CUSTOMER_ADDR WHERE CUST_CODE = :p_c AND ROWNUM = 1) A ON A.CUST_CODE = C.CUST_CODE
          WHERE C.CUST_CODE = :p_c",
        [':p_c' => $cust]
    )[0] ?? [];
    $g = multiRec(
        "SELECT * FROM (SELECT G.GSTAT_CODE, G.GSTAT_DESC FROM BCS_SITE_CUSTOMER C JOIN BCS_GST_STATES G ON G.GSTAT_CODE = C.GST_STATE_CODE
                         WHERE C.SITE_CODE = :p_site AND C.CUST_CODE = :p_c)
          WHERE ROWNUM = 1",
        [':p_site' => $site, ':p_c' => $cust]
    )[0] ?? [];
    $t = fn($k) => eppSoT($c[$k] ?? '');
    $tel = implode(', ', array_filter([$t('TELE1'), $t('TELE2'), $t('TELE3')]));
    $cityLine = trim(implode(', ', array_filter([$t('CITY'), $t('PIN')])) . ($tel !== '' ? ". Tel : {$tel}" : ''));

    $soIso = (string)$i['SO_ISO'];
    $lines = array_map(function ($r) {
        $qty = (float)eppPoNumText($r['QTY']);
        $rate = (float)eppPoNumText($r['RATE']);
        $sch = (float)eppPoNumText($r['SCH']);
        return [
            'id' => (string)$r['ID'], 'lotNo' => eppSoT($r['LOT_NO']), 'itemCode' => eppSoT($r['ITEM_CODE']), 'descr' => eppSoT($r['DESCR']),
            'free' => eppSoT($r['LINE_TYPE']) === 'F', 'mrp' => eppSdpMoney(eppPoNumText($r['MRP'])), 'rate' => eppSdpMoney($rate),
            'qty' => eppSdpQty($qty), 'scheme' => eppSdpMoney($sch), 'amount' => eppSdpMoney(round($qty * $rate, 2) - $sch),
        ];
    }, multiRec(
        "SELECT TO_CHAR(D.ID) AS ID, D.LOT_NO, D.ITEM_CODE, I.DESCR, D.LINE_TYPE, " . eppSdpNumSql('NVL(D.RATE_STDUOM, 0)') . " AS RATE,
                " . eppSdpNumSql('D.QUANTITY') . " AS QTY, " . eppSdpNumSql('NVL(D.SCHEME_DISC, 0)') . " AS SCH,
                " . eppSdpNumSql("NVL((SELECT MAX(P.RATE) FROM BCS_PRICE_LIST_DETAILS P
                                        WHERE P.PRICE_LIST = :p_pl AND P.ITEM_CODE = D.ITEM_CODE AND SYSDATE BETWEEN P.EFF_FROM AND P.EFF_TO
                                          AND D.LOT_NO BETWEEN P.LOT_NO_FROM AND P.LOT_NO_TO), 0)") . " AS MRP
           FROM BCS_DESPATCH_DETAILS D LEFT JOIN BCS_ITEM I ON I.ITEM_CODE = D.ITEM_CODE
          WHERE D.DESP_ID = :p_inv
          ORDER BY D.ID",
        [':p_inv' => $inv, ':p_pl' => eppSoT($i['PRICE_LIST_CLG']) ?: null]
    ) ?: []);
    $gross = round(array_sum(array_map(fn($l) => (float)$l['amount'], $lines)), 2);
    $taxes = array_values(array_filter(eppSdpTaxes($inv, $soIso), fn($x) => !$x['notInTotal'])); // old: TAX_FORM Y only
    $tax = round(array_sum(array_map(fn($x) => (float)str_replace(',', '', $x['amount']), $taxes)), 2);
    $rnd = round((float)eppPoNumText($i['RND']), 2);

    $ret = null;
    $retId = eppSoT($o['SRET'] ?? '') ?: eppRsrReturnOf($inv);
    if ($retId !== '') {
        $r = eppSrtRow($retId);
        $cr = multiRec("SELECT TRAN_ID, CONFIRMED FROM BCS_DRCR_RCP WHERE SRETURN_NO = :p_id ORDER BY TRAN_ID DESC", [':p_id' => $retId])[0] ?? [];
        $ret = $r ? [
            'id' => eppSoT($r['TRAN_ID']), 'tranDate' => (string)$r['TRAN_ISO'], 'status' => $r['ST'],
            'statusText' => EPP_SRT_STATUS[$r['ST']] ?? $r['ST'], 'netAmt' => eppSdpMoney(eppPoNumText($r['NET'])),
            'crNo' => eppSoT($cr['TRAN_ID'] ?? ''), 'crConfirmed' => eppSoT($cr['CONFIRMED'] ?? '') === 'Y',
        ] : ['id' => $retId, 'tranDate' => '', 'status' => '', 'statusText' => '', 'netAmt' => '', 'crNo' => '', 'crConfirmed' => false];
    }
    return [
        'invoiceId' => eppSoT($i['INVOICE_ID']), 'invDate' => (string)$i['INV_ISO'],
        'online' => [
            'tranNo' => eppSoT($o['TRAN_NO']), 'more' => max(0, (int)$o['N'] - 1), 'date' => (string)$o['DT'],
            'custName' => eppSoT($o['CN']), 'state' => eppSoT($o['ST']),
        ],
        'soNo' => eppSoT($i['SALE_ORDER']), 'soDate' => $soIso,
        'billTo' => [
            'name' => $t('CUST_NAME'), 'lines' => array_values(array_filter([$t('ADDR1'), $t('ADDR2'), $t('ADDR3'), $cityLine])),
            'gstState' => eppSoT($g['GSTAT_DESC'] ?? ''), 'gstCode' => eppSoT($g['GSTAT_CODE'] ?? ''), 'gstNo' => eppSoT($i['GST_NO']),
            'panNo' => $t('PAN_NO'),
        ],
        'lines' => $lines, 'gross' => eppSdpMoney($gross), 'taxes' => $taxes,
        'rounding' => eppSdpMoney($rnd), 'total' => eppSdpMoney($gross + $tax + $rnd),
        'ret' => $ret, 'canReturn' => $ret === null && eppSoT($i['CONFIRMED']) === 'Y' && $lines !== [],
    ];
}

/** Return: the whole invoice back and authorized at once (one transaction). Returns {id, crNo}. */
function eppRsrReturn(string $inv, string $site, string $empCode): array
{
    $num = fn($b) => eppItemNumSql($b);
    $by = eppSoBy($empCode);
    // Lock the invoice's online lines so it can't be returned twice at the same time.
    multiRec("SELECT ID FROM BCS_SO_ONLINE WHERE INVOICE_NO = :p_inv AND SITE_CODE = :p_site FOR UPDATE", [':p_inv' => $inv, ':p_site' => $site]);
    $d = eppRsrLoad($inv, $site);
    if (!$d) {
        apiResponse(false, "Invoice {$inv} isn't a retail invoice of this company.", null, 404);
    }
    if ($d['ret']) {
        apiResponse(false, "Invoice {$inv} has already been returned ({$d['ret']['id']}).", null, 409);
    }
    if (!$d['canReturn']) {
        apiResponse(false, "Invoice {$inv} isn't authorized or has no lines; it can't be returned.", null, 400);
    }
    $date = eppSdpToday();
    if ($date === '') {
        apiResponse(false, "Today isn't in the EPP year chosen; a return can't be made in it.", null, 400);
    }
    $h = multiRec(
        "SELECT I.CUST_CODE, S.ITEM_SER, S.PRICE_LIST, S.PRICE_LIST_CLG, I.CURR_CODE, TO_CHAR(I.EXCH_RATE) AS RT, I.LR_NO,
                TO_CHAR(I.LR_DATE, 'YYYY-MM-DD') AS LR_ISO, I.LORRY_NO, D.REMARKS
           FROM BCS_SO_INVOICE I JOIN BCS_SALES_ORDER S ON S.SALE_ORDER = I.SALE_ORDER
           LEFT JOIN BCS_SO_DESPATCH D ON D.DESP_ID = I.INVOICE_ID
          WHERE I.INVOICE_ID = :p_inv",
        [':p_inv' => $inv]
    )[0] ?? [];

    $id = eppSdpNeedId($site, 'SR');
    $b = [
        ':p_id' => $id, ':p_date' => $date, ':p_inv' => $inv, ':p_cust' => eppSoT($h['CUST_CODE'] ?? '') ?: null,
        ':p_ser' => eppSoT($h['ITEM_SER'] ?? '') ?: null, ':p_site' => $site,
        ':p_rem' => mb_substr(eppSoT($h['REMARKS'] ?? ''), 0, 60) ?: null, // the online order no, as the old page
        ':p_curr' => eppSoT($h['CURR_CODE'] ?? '') ?: null, ':p_rt' => eppPoNumText($h['RT'] ?? '') ?: '1',
        ':p_lr' => eppSoT($h['LR_NO'] ?? '') ?: null, ':p_lrd' => ($h['LR_ISO'] ?? '') ?: null, ':p_lorry' => eppSoT($h['LORRY_NO'] ?? '') ?: null,
        ':p_pl' => eppSoT($h['PRICE_LIST'] ?? '') ?: null, ':p_plc' => eppSoT($h['PRICE_LIST_CLG'] ?? '') ?: null, ':p_by' => $by,
    ];
    eppTaskExec(
        "INSERT INTO BCS_SO_RETURN (TRAN_ID, TRAN_DATE, TRAN_TYPE, EFF_DATE, INVOICE_ID, CUST_CODE, ITEM_SER, RET_OPT, SITE_CODE, REMARKS,
                                    CURR_CODE, EXCH_RATE, NET_AMT, LR_NO, LR_DATE, LORRY_NO, PRICE_LIST, CONFIRMED, TAX_AMT, STATUS,
                                    PRICE_LIST_CLG, CHG_ON, CHG_BY)
         VALUES (:p_id, TO_DATE(:p_date, 'YYYY-MM-DD'), 'OR', TO_DATE(:p_date, 'YYYY-MM-DD'), :p_inv, :p_cust, :p_ser, 'C', :p_site, :p_rem,
                 :p_curr, {$num(':p_rt')}, 0, :p_lr, TO_DATE(:p_lrd, 'YYYY-MM-DD'), :p_lorry, :p_pl, 'N', 0, 'T', :p_plc, SYSDATE, :p_by)",
        $b
    );
    [$fe] = eppSoFin($site);
    foreach (eppSrtInvLots($inv) as $lot) {
        if ($lot['qty'] > 0) {
            eppSrtAddLine($id, $inv, $lot, $lot['qty'], EPP_RTL_BIN, $d['soDate'], $fe, $by);
        }
    }
    eppSrtUpdateAmt($id);
    $ub = [':p_id' => $id, ':p_inv' => $inv, ':p_site' => $site];
    eppTaskExec("UPDATE BCS_SO_ONLINE SET SRET_NO = :p_id WHERE INVOICE_NO = :p_inv AND SITE_CODE = :p_site AND SRET_NO IS NULL", $ub);

    eppSrtAuthorize($id, $empCode, '', true);
    $cr = eppSoT(multiRec("SELECT MAX(TRAN_ID) AS T FROM BCS_DRCR_RCP WHERE SRETURN_NO = :p_id", [':p_id' => $id])[0]['T'] ?? '');
    return ['id' => $id, 'crNo' => $cr];
}
