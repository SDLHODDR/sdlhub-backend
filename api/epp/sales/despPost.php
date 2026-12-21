<?php
/*
 * SO Despatch: authorizing a despatch (old so_despatch_sv.php?auth), inside decideEppTask.php's transaction.
 *
 * 1. The despatch is authorized (CONFIRMED Y, STATUS C) and posted as its invoice (eppSdpPost):
 *    - BCS_SO_INVOICE / BCS_SO_INVOICE_DETAILS, the stock issued (store_bin_proc.upd_stock_bal 'S-DSP' per lot / bin);
 *    - the order's despatched quantities (BCS_SO_ITEMS QTY_DESP, charged and free), its lines and the order closed
 *      when despatched in full, the customer's S4 despatch total (BCS_S4_DATA TOT_DESP);
 *    - GL: bcs_gentran.gentran 'S-DSP' (cost) and 'S-INV' (getInv_Param_Val; rounding p19 / p20);
 *    - the receivable (BCS_RECEIVABLES, RR) with the division;
 *    - when the customer is collected at another site (BCS_SITE_CUSTOMER SITE_CODE_RCP): the inter-branch collection
 *      (bcs_gentran.ibca_rcp_gentran) and the customer's open credit notes adjusted there (IR / RJ, as the Summary).
 * 2. Tasks "e_invoice" (B2B / EXPWOP customers) and "invoice_amd", for the division.
 * 3. An order made from a purchase order (ORDER_MODE A / P, eppSdpChain): at the purchase order's site the goods
 *    receipt (GRN, stock in), its voucher, payable and GL ('P-RCP', 'VOUCH', inter-branch payment), and for mode A
 *    the despatch (and, unless a proforma order, the invoice) of the sale order the purchase order was made for.
 *
 * Not carried over from the old page:
 * - an invoice line's tax chapter / class / environment come from its own order line (SODET_ID), not the item's first;
 * - an order line counts only authorized despatches towards being despatched in full (cancelled ones counted);
 * - a purchase order line closes when its delivered quantity reaches the ordered quantity (the old check compared
 *   it with the quantity just received, so a partial receipt closed it);
 * - the chained despatch takes its final number at once (the old page used a temporary number, then renumbered);
 * - debit notes are left out (the old list was switched off).
 */

require_once __DIR__ . "/despCommon.php";
require_once __DIR__ . "/../purchase/prcCommon.php"; // eppPrcTax, eppPrcStockIn

/** A new number, or stops when the series isn't set up. */
function eppSdpNeedId(string $site, string $ref): string
{
    $no = eppSdpNewId($site, $ref);
    if ($no === '') {
        eppSdpFail(eppSdpSeriesMissing($site, $ref));
    }
    return $no;
}

/** The period (BCS_PERIOD CODE) of the year covering the date; stops when none. */
function eppSdpPeriod(string $dateIso, string $year): string
{
    $prd = eppSoT(multiRec(
        "SELECT MAX(CODE) AS C FROM BCS_PERIOD WHERE TO_DATE(:p_d, 'YYYY-MM-DD') BETWEEN FR_DATE AND TO_DATE AND ACCT_PRD = :p_y",
        [':p_d' => $dateIso, ':p_y' => $year]
    )[0]['C'] ?? '');
    if ($prd === '') {
        eppSdpFail("No accounting period of year {$year} covers {$dateIso}.");
    }
    return $prd;
}

/** bcs_gentran.getInv_Param_Val: p6..p20 as text (null as 0); stops on -1. */
function eppSdpParams(string $ser, string $id, string $site, string $itemSer, string $type): array
{
    $names = array_map(fn($i) => "v{$i}", range(6, 20));
    $declare = implode(' ', array_map(fn($n) => "{$n} NUMBER;", $names));
    $outs = implode(' ', array_map(fn($i) => ":o_p{$i} := TO_CHAR(NVL(v{$i}, 0), 'TM9', 'NLS_NUMERIC_CHARACTERS=''.,''');", range(6, 20)));
    $res = eppPurPlsql(
        "DECLARE {$declare} vret NUMBER;
         BEGIN
           bcs_gentran.getInv_Param_Val(:p_ser, :p_id, :p_site, :p_iser, :p_type, " . implode(', ', $names) . ", vret);
           :o_ret := TO_CHAR(vret);
           {$outs}
         END;",
        [':p_ser' => $ser, ':p_id' => $id, ':p_site' => $site, ':p_iser' => $itemSer, ':p_type' => $type],
        array_merge([':o_ret'], array_map(fn($i) => ":o_p{$i}", range(6, 20)))
    );
    if ((string)$res[':o_ret'] === '-1') {
        eppSdpFail("Unable to read the GL posting values ({$ser} {$id}).");
    }
    $out = [];
    foreach (range(6, 20) as $i) {
        $out[$i] = eppPoNumText($res[":o_p{$i}"]) ?: '0';
    }
    return $out;
}

/**
 * bcs_gentran.gentran. $a: ser, id, date, site, itemSer, year, prd, sundry, sundryType, curr, type, remark, user,
 * p (1..20 => amount text; missing ones null). Stops unless it returns 1.
 */
function eppSdpGentran(array $a): void
{
    $binds = [
        ':p_ser' => $a['ser'], ':p_id' => $a['id'], ':p_date' => $a['date'], ':p_site' => $a['site'], ':p_iser' => $a['itemSer'],
        ':p_year' => $a['year'], ':p_prd' => $a['prd'], ':p_sund' => $a['sundry'] ?? null, ':p_stype' => $a['sundryType'] ?? null,
        ':p_curr' => $a['curr'] ?? null, ':p_type' => $a['type'] ?? null, ':p_rem' => $a['remark'] ?? null, ':p_user' => $a['user'],
    ];
    $amounts = [];
    foreach (range(1, 20) as $i) {
        if (isset($a['p'][$i]) && $a['p'][$i] !== '') {
            $binds[":p_a{$i}"] = $a['p'][$i];
            $amounts[] = eppItemNumSql(":p_a{$i}");
        } else {
            $amounts[] = 'NULL';
        }
    }
    $res = eppPurPlsql(
        "DECLARE vret NUMBER;
         BEGIN
           bcs_gentran.gentran(:p_ser, :p_id, TO_DATE(:p_date, 'YYYY-MM-DD'), :p_site, :p_iser, :p_year, :p_prd, :p_sund, :p_stype,
                               :p_curr, :p_type, :p_rem, :p_user, " . implode(', ', $amounts) . ", vret);
           :o_ret := TO_CHAR(vret);
         END;",
        $binds,
        [':o_ret']
    );
    $ret = (string)$res[':o_ret'];
    if ($ret !== '1') {
        eppSdpFail($ret === '-1'
            ? "GL posting failed: debit and credit don't tally ({$a['ser']} {$a['id']})."
            : "GL posting failed ({$a['ser']} {$a['id']}).");
    }
}

/**
 * Raises (or opens again) a task as the old generateTask: by task type, record and site; created on the despatch date,
 * with the division as its group text.
 */
function eppSdpRaiseTask(string $group, string $tranCode, string $desc, string $site, string $grpDesc, string $dateIso, string $empCode): void
{
    $master = eppTaskMaster($group);
    if (!$master) {
        eppSdpFail("The \"{$group}\" task isn't set up (BCS_TASK_MASTER).");
    }
    $by = eppSoBy($empCode);
    $code = mb_strtoupper($tranCode);
    $b = [
        ':p_tid' => (string)$master['ID'], ':p_by' => $by, ':p_date' => $dateIso, ':p_days' => (string)(int)($master['EXPIRY_DAYS'] ?? 0),
        ':p_code' => $code, ':p_desc' => mb_substr(mb_strtoupper($desc), 0, 120), ':p_grp' => mb_strtoupper($grpDesc) ?: null,
        ':p_site' => $site, ':p_new' => '',
    ];
    $id = (string)(multiRec(
        "SELECT TO_CHAR(MAX(ID)) AS ID FROM BCS_USER_TASKS WHERE TASK_ID = :p_tid AND TRAN_CODE = :p_code AND SITE_CODE = :p_site",
        [':p_tid' => (string)$master['ID'], ':p_code' => $code, ':p_site' => $site]
    )[0]['ID'] ?? '');
    if ($id !== '') {
        $u = $b + [':p_id' => $id];
        unset($u[':p_new'], $u[':p_tid'], $u[':p_code'], $u[':p_site']);
        eppTaskExec(
            "UPDATE BCS_USER_TASKS SET CREATED_ON = TO_DATE(:p_date, 'YYYY-MM-DD'), CREATED_BY = :p_by,
                    EXPIRE_ON = TO_DATE(:p_date, 'YYYY-MM-DD') + TO_NUMBER(:p_days), STATUS = 'O', TRAN_DESC = :p_desc,
                    TASK_GRP_DESC = :p_grp, REF_TASK_ID = NULL, EMP_CODE_FOR = NULL, REMARKS = NULL
              WHERE ID = TO_NUMBER(:p_id)",
            $u
        );
    } else {
        eppTaskExec(
            "INSERT INTO BCS_USER_TASKS (TASK_ID, CREATED_ON, CREATED_BY, EXPIRE_ON, STATUS, TRAN_CODE, TASK_TYPE, TRAN_DESC, TASK_GRP_DESC, SITE_CODE)
             VALUES (:p_tid, TO_DATE(:p_date, 'YYYY-MM-DD'), :p_by, TO_DATE(:p_date, 'YYYY-MM-DD') + TO_NUMBER(:p_days), 'O', :p_code, 'A',
                     :p_desc, :p_grp, :p_site)
             RETURNING TO_CHAR(ID) INTO :p_new",
            $b,
            [':p_new']
        );
        $id = (string)$b[':p_new'];
    }
    eppTaskLog($id, (string)$master['ID'], $code, $site, 'O', null, $empCode);
}

/** The invoice's division: the order's, else the customer's item division when the items share one, else SDL. */
function eppSdpDivision(string $despId, string $orderDivsn, string $cust): string
{
    if ($orderDivsn !== '') {
        return $orderDivsn;
    }
    $rows = multiRec(
        "SELECT ITM.DIVSN AS DV FROM BCS_DESPATCH_DETAILS D JOIN BCS_CUSTOMER_ITEM_DIVSN ITM ON D.ITEM_CODE = ITM.ITEM_CODE
          WHERE D.INVOICE_ID = :p_id AND ITM.SUNDRY_CODE = :p_cust GROUP BY ITM.DIVSN",
        [':p_id' => $despId, ':p_cust' => $cust]
    ) ?: [];
    return count($rows) === 1 ? eppSoT($rows[0]['DV']) : 'SDL';
}

/**
 * Posts an authorized despatch as its invoice (step 1 at the top). $o: site, fe, year, by, empCode, rnd (the rounding;
 * null: worked out from the amounts), crTermOfCustomer (the chained invoice takes the customer's credit term),
 * credit (credit note numbers to adjust; null: the open ones, as the Summary).
 * Returns {so, cust, divsn, net}.
 */
function eppSdpPost(string $despId, array $o): array
{
    $site = $o['site'];
    $fe = $o['fe'];
    $by = $o['by'];
    $num = fn($b) => eppItemNumSql($b);
    $d = eppSdpRow($despId);
    $dateIso = (string)$d['DESP_ISO'];
    $so = multiRec("SELECT S.*, TO_CHAR(S.EXCH_RATE) AS EXCH_TXT FROM BCS_SALES_ORDER S WHERE S.SALE_ORDER = :p_so", [':p_so' => eppSoT($d['SORD_NO'])])[0] ?? null;
    if (!$so) {
        eppSdpFail("Sale order " . eppSoT($d['SORD_NO']) . " wasn't found.");
    }
    $soNo = eppSoT($so['SALE_ORDER']);
    $cust = multiRec("SELECT * FROM BCS_CUSTOMER WHERE CUST_CODE = :p_c", [':p_c' => eppSoT($so['CUST_CODE'])])[0] ?? [];
    $crTerm = !empty($o['crTermOfCustomer']) ? eppSoT($cust['CR_TERM'] ?? '') : eppSoT($so['CR_TERM']);
    $crDays = (string)(int)(multiRec("SELECT CR_DAYS FROM BCS_CREDIT_TERMS WHERE CR_TERM = :p_t", [':p_t' => $crTerm])[0]['CR_DAYS'] ?? 0);
    $prd = eppSdpPeriod($dateIso, $o['year']);
    $itemSer = eppSoT($so['ITEM_SER']);
    $ordType = eppSoT($so['ORDER_TYPE']);
    $curr = eppSoT($so['CURR_CODE']);
    $rate = eppPoNumText($so['EXCH_TXT']) ?: '1';

    // The invoice and its lines.
    $ib = [
        ':p_id' => $despId, ':p_date' => $dateIso, ':p_fe' => $fe, ':p_so' => $soNo, ':p_site' => $site,
        ':p_cust' => eppSoT($so['CUST_CODE']), ':p_bil' => eppSoT($so['CUST_CODE_BIL']) ?: null,
        ':p_ar' => eppSoT($cust['ACCT_CODE_AR'] ?? '') ?: null, ':p_cc' => eppSoT($cust['CCTR_CODE_AR'] ?? '') ?: null,
        ':p_cr' => $crTerm ?: null, ':p_days' => $crDays, ':p_tcls' => eppSoT($so['TAX_CLASS']) ?: null,
        ':p_curr' => $curr ?: null, ':p_rt' => $rate, ':p_ser' => $itemSer ?: null, ':p_by' => $by,
    ];
    eppTaskExec(
        "INSERT INTO BCS_SO_INVOICE (INVOICE_ID, TRAN_DATE, FIN_ENTITY, EFF_DATE, SALE_ORDER, DESP_ID, DESP_DATE, SITE_CODE, CUST_CODE,
                                     CUST_CODE_BIL, ACCT_CODE_AR, CCTR_CODE_AR, CR_TERM, CR_DAYS, DUE_DATE, TAX_CLASS, INV_AMT, TAX_AMT,
                                     NET_AMT, CURR_CODE, EXCH_RATE, CONFIRMED, ITEM_SER, CONF_DATE, NO_ART, CHG_ON, CHG_BY)
         SELECT :p_id, TO_DATE(:p_date, 'YYYY-MM-DD'), :p_fe, TO_DATE(:p_date, 'YYYY-MM-DD'), :p_so, :p_id, TO_DATE(:p_date, 'YYYY-MM-DD'),
                :p_site, :p_cust, :p_bil, :p_ar, :p_cc, :p_cr, TO_NUMBER(:p_days), TO_DATE(:p_date, 'YYYY-MM-DD') + TO_NUMBER(:p_days),
                :p_tcls, 0, 0, 0, :p_curr, {$num(':p_rt')}, 'Y', :p_ser, SYSDATE, D.NO_ART, SYSDATE, :p_by
           FROM BCS_SO_DESPATCH D WHERE D.DESP_ID = :p_id",
        $ib
    );
    $descrSize = eppSdpSize('BCS_SO_INVOICE_DETAILS', 'ITEM_DESCR', 40);
    $lb = [':p_id' => $despId, ':p_so' => $soNo, ':p_by' => $by];
    eppTaskExec(
        "INSERT INTO BCS_SO_INVOICE_DETAILS (INVOICE_ID, LINE_NO, SORD_LINE_NO, ITEM_CODE, ITEM_DESCR, QUANTITY, UNIT, RATE, UNIT_RATE,
                                             TAX_CLASS, TAX_CHAP, TAX_ENV, TAX_AMT, NET_AMT, RATE_STDUOM, SORD_NO, NO_ART, RATE_CLG,
                                             CHG_DATE, CHG_USER)
         SELECT :p_id, A.ID, A.SODET_ID, A.ITEM_CODE, SUBSTR(I.DESCR, 1, {$descrSize}), A.QUANTITY, A.UNIT,
                CASE WHEN A.LINE_TYPE = 'F' THEN 0 ELSE NVL(A.RATE_STDUOM, 0) END, A.UNIT, S.TAX_CLASS, S.TAX_CHAP, S.TAX_ENV, A.TAX_AMT,
                A.QUANTITY * CASE WHEN A.LINE_TYPE = 'F' THEN 0 ELSE NVL(A.RATE_STDUOM, 0) END - NVL(A.SCHEME_DISC, 0) + NVL(A.TAX_AMT, 0),
                CASE WHEN A.LINE_TYPE = 'F' THEN 0 ELSE NVL(A.RATE_STDUOM, 0) END, :p_so, A.NO_ART, A.RATE_CLG, SYSDATE, :p_by
           FROM BCS_DESPATCH_DETAILS A
           LEFT JOIN BCS_ITEM I ON I.ITEM_CODE = A.ITEM_CODE
           LEFT JOIN BCS_SO_DETAILS S ON S.ID = A.SODET_ID
          WHERE A.DESP_ID = :p_id",
        $lb
    );
    $sum = multiRec(
        "SELECT " . eppSdpNumSql("NVL(SUM(ROUND(A.QUANTITY * CASE WHEN A.LINE_TYPE = 'F' THEN 0 ELSE NVL(A.RATE_STDUOM, 0) END, 2) - NVL(A.SCHEME_DISC, 0)), 0)") . " AS INV,
                " . eppSdpNumSql('NVL(SUM(A.TAX_AMT), 0)') . " AS TAX,
                " . eppSdpNumSql("NVL(SUM(A.QUANTITY * CASE WHEN A.LINE_TYPE = 'F' THEN 0 ELSE NVL(A.RATE_STDUOM, 0) END - NVL(A.SCHEME_DISC, 0) + NVL(A.TAX_AMT, 0)), 0)") . " AS TOT,
                " . eppSdpNumSql('NVL(SUM(A.QUANTITY * NVL(A.COST_RATE, 0)), 0)') . " AS COST
           FROM BCS_DESPATCH_DETAILS A WHERE A.DESP_ID = :p_id",
        [':p_id' => $despId]
    )[0] ?? [];
    $inv = round((float)eppPoNumText($sum['INV'] ?? '0'), 2);
    $tax = round((float)eppPoNumText($sum['TAX'] ?? '0'), 2);
    $tot = round((float)eppPoNumText($sum['TOT'] ?? '0'), 2);
    $cost = round((float)eppPoNumText($sum['COST'] ?? '0'), 2);
    $rnd = $o['rnd'] ?? round(round($inv + $tax) - ($inv + $tax), 2);

    // The stock goes out.
    foreach (multiRec(
        "SELECT ITEM_CODE, LOT_NO, BIN_NO, LOC_CODE, " . eppSdpNumSql('QUANTITY') . " AS QTY FROM BCS_DESPATCH_DETAILS WHERE DESP_ID = :p_id ORDER BY ID",
        [':p_id' => $despId]
    ) ?: [] as $r) {
        eppSdpStock('issue', $dateIso, eppSoT($r['ITEM_CODE']), $site, eppSoT($r['LOT_NO']), eppSoT($r['BIN_NO']),
            (float)eppPoNumText($r['QTY']), eppSoT($r['LOC_CODE']), $despId);
    }

    $cash = multiRec(
        "SELECT ACCT_CODE, " . eppSdpNumSql('SUM(ABS(TAX_AMT))') . " AS AMT FROM BCS_TAX_TRAN
          WHERE TRAN_ID = :p_id AND TAX_FORM = 'N' GROUP BY ACCT_CODE ORDER BY ACCT_CODE",
        [':p_id' => $despId]
    )[0] ?? [];
    $cashAmt = eppPoNumText($cash['AMT'] ?? '');
    $ub = [
        ':p_inv' => eppSdpN($inv, 2), ':p_tax' => eppSdpN($tax, 2), ':p_net' => eppSdpN($inv + $tax, 2), ':p_rnd' => eppSdpN($rnd, 2),
        ':p_disc' => $cashAmt === '' ? null : $cashAmt, ':p_date' => $dateIso, ':p_id' => $despId,
    ];
    eppTaskExec(
        "UPDATE BCS_SO_INVOICE
            SET INV_AMT = {$num(':p_inv')}, TAX_AMT = {$num(':p_tax')}, NET_AMT = {$num(':p_net')}, ROUND_ADJ = {$num(':p_rnd')},
                DISC_AMT = {$num(':p_disc')}, CONFIRMED = 'Y',
                CONF_DATE = TO_DATE(:p_date, 'YYYY-MM-DD') + (TO_NUMBER(TO_CHAR(SYSDATE, 'SSSSS')) / 86400)
          WHERE INVOICE_ID = :p_id",
        $ub
    );

    // The order's despatched quantities: charged, and the scheme's free share. (A retail order is made despatched.)
    foreach (!empty($o['retail']) ? [] : (multiRec(
        "SELECT TO_CHAR(SODET_ID) AS SODET, ITEM_CODE, " . eppSdpNumSql('NVL(RATE_STDUOM, 0)') . " AS RATE,
                " . eppSdpNumSql('SUM(QUANTITY)') . " AS QTY, " . eppSdpNumSql('NVL(SUM(SCHEME_DISC), 0)') . " AS SCHM
           FROM BCS_DESPATCH_DETAILS WHERE DESP_ID = :p_id GROUP BY SODET_ID, ITEM_CODE, RATE_STDUOM",
        [':p_id' => $despId]
    ) ?: []) as $r) {
        $qty = (float)eppPoNumText($r['QTY']);
        $schm = (float)eppPoNumText($r['SCHM']);
        $lineRate = (float)eppPoNumText($r['RATE']);
        $freeQty = $schm > 0 && $lineRate > 0 ? round($schm / $lineRate, 3) : 0.0;
        foreach (['C' => round($qty - $freeQty, 3), 'F' => $freeQty] as $nature => $add) {
            if ($add <= 0) {
                continue;
            }
            $qb = [':p_add' => eppSdpN($add, 3), ':p_date' => $dateIso, ':p_so' => $soNo, ':p_item' => eppSoT($r['ITEM_CODE']),
                   ':p_nat' => $nature, ':p_ref' => (string)$r['SODET']];
            eppTaskExec(
                "UPDATE BCS_SO_ITEMS SET QTY_DESP = NVL(QTY_DESP, 0) + {$num(':p_add')}, DATE_DESP = TO_DATE(:p_date, 'YYYY-MM-DD')
                  WHERE SALE_ORDER = :p_so AND ITEM_CODE = :p_item AND NATURE = :p_nat AND ITEM_REF = :p_ref",
                $qb
            );
        }
    }

    // GL: the stock's cost.
    $base = ['id' => $despId, 'date' => $dateIso, 'site' => $site, 'itemSer' => $itemSer, 'year' => $o['year'], 'prd' => $prd,
             'type' => $ordType, 'user' => $by];
    [, $siteCurr] = eppSoFin($site);
    eppSdpGentran($base + ['ser' => 'S-DSP', 'curr' => $siteCurr, 'p' => [1 => eppSdpN($cost, 2), 2 => eppSdpN($cost, 2)]]);

    $vb = [':p_id' => $despId];
    eppTaskExec("UPDATE BCS_DESPATCH_DETAILS SET INVOICE_ID = :p_id WHERE DESP_ID = :p_id", $vb);
    $vb = [':p_id' => $despId, ':p_tot' => eppSdpN($tot, 2)];
    eppTaskExec("UPDATE BCS_SO_DESPATCH SET TOT_VALUE = {$num(':p_tot')} WHERE DESP_ID = :p_id", $vb);

    // Order lines despatched in full (by authorized despatches) close; the order closes with its last line.
    $open = 0;
    foreach (multiRec(
        "SELECT TO_CHAR(L.ID) AS ID, " . eppSdpNumSql('L.QUANTITY') . " AS QTY,
                (SELECT " . eppSdpNumSql('NVL(SUM(B.QUANTITY), 0)') . " FROM BCS_DESPATCH_DETAILS B JOIN BCS_SO_DESPATCH A ON A.DESP_ID = B.DESP_ID
                  WHERE B.SODET_ID = L.ID AND A.CONFIRMED = 'Y') AS DONE
           FROM BCS_SO_DETAILS L WHERE L.SALE_ORDER = :p_so",
        [':p_so' => $soNo]
    ) ?: [] as $l) {
        if ((float)eppPoNumText($l['DONE']) + 0.0005 < (float)eppPoNumText($l['QTY'])) {
            $open++;
            continue;
        }
        $cb = [':p_line' => (string)$l['ID']];
        eppTaskExec("UPDATE BCS_SO_DETAILS SET STATUS = 'C', STATUS_DATE = SYSDATE WHERE ID = TO_NUMBER(:p_line)", $cb);
        $cb = [':p_line' => (string)$l['ID'], ':p_so' => $soNo];
        eppTaskExec("UPDATE BCS_DESPATCH_DETAILS SET STATUS = 'C' WHERE SORD_NO = :p_so AND SODET_ID = TO_NUMBER(:p_line)", $cb);
    }
    if ($open === 0) {
        $cb = [':p_so' => $soNo];
        eppTaskExec("UPDATE BCS_SALES_ORDER SET STATUS = 'C', STATUS_DATE = SYSDATE WHERE SALE_ORDER = :p_so", $cb);
    }

    // S4: the customer's despatch total of the month (not for retail sales, as the old page).
    $sb = [':p_net' => eppSdpN($inv + $tax, 2), ':p_cust' => eppSoT($so['CUST_CODE']), ':p_prd' => $prd, ':p_fe' => $fe];
    empty($o['retail']) && eppTaskExec(
        "UPDATE BCS_S4_DATA SET TOT_DESP = NVL(TOT_DESP, 0) + {$num(':p_net')} WHERE CUST_CODE = :p_cust AND PRD_CODE = :p_prd AND FIN_ENTITY = :p_fe",
        $sb
    );

    // GL: the invoice.
    $par = eppSdpParams('S-INV', $despId, $site, $itemSer, $ordType);
    $p = [1 => eppSdpN($inv + $tax + $rnd, 2), 2 => eppSdpN($inv, 2)];
    foreach (range(6, 18) as $i) {
        $p[$i] = eppSdpN((float)$par[$i], 2);
    }
    $p[19] = eppSdpN($rnd < 0 ? abs($rnd) : 0, 2);
    $p[20] = eppSdpN($rnd > 0 ? $rnd : 0, 2);
    eppSdpGentran($base + ['ser' => 'S-INV', 'sundry' => eppSoT($d['CUST_CODE']), 'curr' => $curr ?: 'INR', 'p' => $p]);

    $divsn = eppSdpDivision($despId, eppSoT($so['DIVSN']), eppSoT($d['CUST_CODE']));
    $net = round($inv + $tax + $rnd, 2);

    // The receivable.
    $rr = eppSdpNeedId($site, 'RR');
    $rb = [
        ':p_rr' => $rr, ':p_date' => $dateIso, ':p_id' => $despId, ':p_cust' => eppSoT($d['CUST_CODE']),
        ':p_ar' => eppSoT($cust['ACCT_CODE_AR'] ?? '') ?: null, ':p_cc' => eppSoT($cust['CCTR_CODE_AR'] ?? '') ?: null, ':p_fe' => $fe,
        ':p_tot' => eppSdpN($net, 2), ':p_days' => $crDays, ':p_site' => $site, ':p_tax' => eppSdpN($tax, 2),
        ':p_disc' => $cashAmt === '' ? null : $cashAmt, ':p_dacct' => eppSoT($cash['ACCT_CODE'] ?? '') ?: null,
        ':p_curr' => $curr ?: null, ':p_rt' => $rate, ':p_so' => $soNo, ':p_div' => $divsn,
    ];
    eppTaskExec(
        "INSERT INTO BCS_RECEIVABLES (TRAN_ID, TRAN_SER, TRAN_DATE, REF_NO, REF_DATE, CUST_CODE, ACCT_CODE, CCTR_CODE, FIN_ENTITY, TOT_AMT,
                                      ADJ_AMT, STATUS, DUE_DATE, SITE_CODE, STAT_DATE, REF_SER_ORG, TAX_AMT, EFF_DATE, DISCOUNT,
                                      ACCT_CODE_DISC, CURR_CODE, EXCH_RATE, SALE_ORDER, DIVSN)
         VALUES (:p_rr, 'S-INV', TO_DATE(:p_date, 'YYYY-MM-DD'), :p_id, TO_DATE(:p_date, 'YYYY-MM-DD'), :p_cust, :p_ar, :p_cc, :p_fe,
                 {$num(':p_tot')}, 0, 'A', TO_DATE(:p_date, 'YYYY-MM-DD') + TO_NUMBER(:p_days), :p_site, SYSDATE, 'S-INV', {$num(':p_tax')},
                 TO_DATE(:p_date, 'YYYY-MM-DD'), {$num(':p_disc')}, :p_dacct, :p_curr, {$num(':p_rt')}, :p_so, :p_div)",
        $rb
    );

    // Collected at another site: the inter-branch collection, and the credit notes adjusted there.
    $rcpSite = eppSoT(multiRec(
        "SELECT SITE_CODE_RCP FROM BCS_SITE_CUSTOMER WHERE CUST_CODE = :p_c AND SITE_CODE = :p_s",
        [':p_c' => eppSoT($so['CUST_CODE']), ':p_s' => $site]
    )[0]['SITE_CODE_RCP'] ?? '');
    if ($rcpSite !== '' && $rcpSite !== $site) {
        $credit = $o['credit'] ?? array_column(eppSdpCreditNotes($despId, eppSoT($so['CUST_CODE']), $site, $divsn, false, $net), 'refNo');
        eppSdpIbca($despId, $dateIso, $site, $rcpSite, $fe, eppSoT($d['CUST_CODE']), $curr, $credit, $o['year'], $by);
    }

    return ['so' => $so, 'cust' => $cust, 'divsn' => $divsn, 'net' => $net, 'dateIso' => $dateIso];
}

/** The inter-branch collection of an invoice at the collecting site, and the credit notes adjusted against it there. */
function eppSdpIbca(string $despId, string $dateIso, string $site, string $rcpSite, string $fe, string $cust, string $curr, array $credit, string $year, string $by): void
{
    $num = fn($b) => eppItemNumSql($b);
    $res = eppPurPlsql(
        "DECLARE vret NUMBER;
         BEGIN bcs_gentran.ibca_rcp_gentran(:p_fe, :p_site, :p_rcp, :p_cust, :p_id, :p_user, vret); :o_ret := TO_CHAR(vret); END;",
        [':p_fe' => $fe, ':p_site' => $site, ':p_rcp' => $rcpSite, ':p_cust' => $cust, ':p_id' => $despId, ':p_user' => $by],
        [':o_ret']
    );
    if ((string)$res[':o_ret'] === '0') {
        eppSdpFail("The inter-branch collection to {$rcpSite} failed.");
    }
    $rcpInv = multiRec(
        "SELECT TRAN_ID, " . eppSdpNumSql('TOT_AMT') . " AS TOT FROM BCS_RECEIVABLES WHERE REF_NO = :p_id AND SITE_CODE = :p_rcp ORDER BY ID",
        [':p_id' => $despId, ':p_rcp' => $rcpSite]
    )[0] ?? [];
    $acc = multiRec(
        "SELECT ACCT_CODE_PAY, ACCT_CODE_RCP, CCTR_CODE_PAY, CCTR_CODE_RCP FROM BCS_IBCA_RCP_CTRL WHERE SITE_CODE_FROM = :p_s AND SITE_CODE_TO = :p_r",
        [':p_s' => $site, ':p_r' => $rcpSite]
    )[0] ?? [];
    $invTot = (float)eppPoNumText($rcpInv['TOT'] ?? '0');
    $totAdj = 0.0;
    foreach ($credit as $crNo) {
        $cr = multiRec(
            "SELECT TRAN_ID, SUNDRY_CODE, " . eppSdpNumSql('AMOUNT') . " AS AMT FROM BCS_MISC_DRCR_RCP WHERE TRAN_ID = :p_id",
            [':p_id' => $crNo]
        )[0] ?? null;
        if (!$cr) {
            continue;
        }
        $amt = eppPoNumText($cr['AMT']) ?: '0';
        $ir = eppSdpNeedId($site, 'IR');
        $b = [
            ':p_ir' => $ir, ':p_date' => $dateIso, ':p_site' => $site, ':p_fe' => $fe, ':p_rcp' => $rcpSite, ':p_amt' => $amt,
            ':p_curr' => $curr ?: null, ':p_ap' => $acc['ACCT_CODE_PAY'] ?? null, ':p_cp' => $acc['CCTR_CODE_PAY'] ?? null,
            ':p_ar' => $acc['ACCT_CODE_RCP'] ?? null, ':p_cr' => $acc['CCTR_CODE_RCP'] ?? null,
            ':p_rem' => "Auto IBCA of Credit Note " . eppSoT($cr['TRAN_ID']), ':p_by' => $by,
        ];
        eppTaskExec(
            "INSERT INTO BCS_RCP_IBCA (TRAN_ID, TRAN_DATE, EFF_DATE, SITE_CODE_FROM, FIN_ENTITY_FROM, SITE_CODE_TO, FIN_ENTITY_TO, AMOUNT,
                                       CURR_CODE, CONFIRMED, CONF_DATE, ACCT_CODE_IFR, CCTR_CODE_IFR, ACCT_CODE_ITO, CCTR_CODE_ITO, AMOUNT_BC,
                                       TRAN_SER, LINK_TYPE, REMARKS, CHG_ON, CHG_BY)
             VALUES (:p_ir, TO_DATE(:p_date, 'YYYY-MM-DD'), TO_DATE(:p_date, 'YYYY-MM-DD'), :p_site, :p_fe, :p_rcp, :p_fe, {$num(':p_amt')},
                     :p_curr, 'Y', SYSDATE, :p_ap, :p_cp, :p_ar, :p_cr, {$num(':p_amt')}, 'R-IBCA', 'A', :p_rem, SYSDATE, :p_by)",
            $b
        );
        $db = [':p_ir' => $ir, ':p_cr' => eppSoT($cr['TRAN_ID']), ':p_site' => $site, ':p_cust' => eppSoT($cr['SUNDRY_CODE']), ':p_amt' => $amt];
        eppTaskExec(
            "INSERT INTO BCS_RCP_IBCA_DET (TRAN_ID, REF_SER, REF_NO, REF_DATE, CURR_CODE, EXCH_RATE, CUST_CODE, ACCT_CODE, CCTR_CODE, DUE_DATE,
                                           TOT_AMT, DISCOUNT, TAX_AMT, REF_SER_ORG, LINE_NO_REF)
             SELECT :p_ir, 'MDRCRC', R.REF_NO, R.REF_DATE, R.CURR_CODE, R.EXCH_RATE, :p_cust, R.ACCT_CODE, R.CCTR_CODE, R.DUE_DATE,
                    {$num(':p_amt')}, 0, 0, 'MDRCRC', '0'
               FROM BCS_RECEIVABLES R WHERE R.REF_NO = :p_cr AND R.SITE_CODE = :p_site AND ROWNUM = 1",
            $db
        );
        $g = eppPurPlsql(
            "DECLARE vret NUMBER;
             BEGIN
               bcs_gentran.manual_ibca_rcp_gentran(:p_fe, :p_site, :p_rcp, :p_ir, TO_DATE(:p_date, 'YYYY-MM-DD'), :p_cust, :p_cr,
                                                   {$num(':p_amt')}, 'R-IBCA', 'MDRCRC', :p_user, vret);
               :o_ret := TO_CHAR(vret);
             END;",
            [':p_fe' => $fe, ':p_site' => $site, ':p_rcp' => $rcpSite, ':p_ir' => $ir, ':p_date' => $dateIso, ':p_cust' => eppSoT($cr['SUNDRY_CODE']),
             ':p_cr' => eppSoT($cr['TRAN_ID']), ':p_amt' => $amt, ':p_user' => $by],
            [':o_ret']
        );
        if ((string)$g[':o_ret'] === '-1') {
            eppSdpFail("The inter-branch collection of credit note " . eppSoT($cr['TRAN_ID']) . " failed.");
        }
        $note = multiRec(
            "SELECT TO_CHAR(ID) AS ID, TRAN_ID FROM BCS_RECEIVABLES WHERE REF_NO = :p_cr AND SITE_CODE = :p_rcp ORDER BY ID DESC",
            [':p_cr' => eppSoT($cr['TRAN_ID']), ':p_rcp' => $rcpSite]
        )[0] ?? [];
        if (!empty($note['ID'])) {
            $nb = [':p_id' => (string)$note['ID'], ':p_rcp' => $rcpSite];
            eppTaskExec("UPDATE BCS_RECEIVABLES SET ADJ_AMT = TOT_AMT, STATUS = 'C', STAT_DATE = SYSDATE WHERE ID = TO_NUMBER(:p_id) AND SITE_CODE = :p_rcp", $nb);
        }
        $totAdj += (float)$amt;
        foreach ([
            ['MDRCRC', eppSoT($note['TRAN_ID'] ?? ''), $amt, 'S-INV', $despId, '0', $despId],
            ['S-INV', eppSoT($rcpInv['TRAN_ID'] ?? ''), eppSdpN($invTot, 2), 'MDRCRC', eppSoT($cr['TRAN_ID']), eppSdpN($invTot - $totAdj, 2), eppSoT($cr['TRAN_ID'])],
        ] as [$refSer, $refNo, $tot, $adjSer, $adjNo, $netAmt, $rcv]) {
            $jb = [
                ':p_rj' => eppSdpNeedId($rcpSite, 'RJ'), ':p_rs' => $refSer, ':p_rn' => $refNo ?: null, ':p_tot' => $tot, ':p_adj' => $amt,
                ':p_as' => $adjSer, ':p_an' => $adjNo, ':p_net' => $netAmt, ':p_rcv' => $rcv, ':p_by' => $by,
            ];
            eppTaskExec(
                "INSERT INTO BCS_RECEIVABLES_ADJ (TRAN_ID, REF_SER, REF_NO, TOT_AMT, ADJ_AMT, REF_SER_ADJ, REF_NO_ADJ, NET_AMT, TRAN_ID_RCV, CHG_ON, CHG_BY)
                 VALUES (:p_rj, :p_rs, :p_rn, {$num(':p_tot')}, {$num(':p_adj')}, :p_as, :p_an, {$num(':p_net')}, :p_rcv, SYSDATE, :p_by)",
                $jb
            );
        }
    }
    if ($totAdj > 0) {
        $ab = [':p_adj' => eppSdpN($totAdj, 2), ':p_id' => $despId, ':p_rcp' => $rcpSite];
        eppTaskExec(
            "UPDATE BCS_RECEIVABLES SET ADJ_AMT = NVL(ADJ_AMT, 0) + {$num(':p_adj')}, STAT_DATE = SYSDATE WHERE REF_NO = :p_id AND SITE_CODE = :p_rcp",
            $ab
        );
    }
}

/** Authorizes a despatch (see the top of this file). */
function eppSdpAuthorize(string $despId, string $empCode): void
{
    $site = eppTaskSite();
    [$year] = eppPoYear();
    [$fe] = eppSoFin($site);
    $by = eppSoBy($empCode);
    eppSdpLock($despId);
    $d = eppSdpRow($despId);
    $summary = eppSdpSummary($d); // the rounding and credit notes, as the Summary showed them
    $b = [':p_id' => $despId];
    eppTaskExec("UPDATE BCS_SO_DESPATCH SET CONFIRMED = 'Y', CONF_DATE = SYSDATE, STATUS = 'C' WHERE DESP_ID = :p_id AND STATUS = 'T'", $b);

    $post = eppSdpPost($despId, [
        'site' => $site, 'fe' => $fe, 'year' => $year, 'by' => $by, 'empCode' => $empCode,
        'rnd' => $summary['_rnd'], 'credit' => $summary['_credit'],
    ]);
    $so = $post['so'];
    $cust = $post['cust'];
    $dlvName = eppSoT(multiRec("SELECT CUST_NAME FROM BCS_CUSTOMER WHERE CUST_CODE = :p_c", [':p_c' => eppSoT($so['CUST_CODE_DLV'])])[0]['CUST_NAME'] ?? '');
    $desc = eppSoT($cust['CUST_NAME'] ?? '') . (eppSoT($so['CUST_CODE']) !== eppSoT($so['CUST_CODE_DLV']) ? " ({$dlvName})" : '');
    if (in_array(eppSoT($cust['SUPPLY_TYPE'] ?? ''), ['B2B', 'EXPWOP'], true)) {
        eppSdpRaiseTask('e_invoice', $despId, $desc, $site, $post['divsn'], $post['dateIso'], $empCode);
    }
    eppSdpRaiseTask('invoice_amd', $despId, $desc, $site, $post['divsn'], $post['dateIso'], $empCode);

    $mode = eppSoT($so['ORDER_MODE']);
    if ($mode === 'A' || $mode === 'P') {
        eppSdpChain($despId, $so, $mode, $post, $year, $empCode);
    }
}

/**
 * An order made from a purchase order (ORDER_MODE A / P), as the old page: at the purchase order's site the goods receipt
 * of what was despatched (authorized, stock in), its voucher, payable and GL; for mode A also the despatch of the sale
 * order that purchase order was made for (eppSdpChainDespatch).
 */
function eppSdpChain(string $despId, array $so, string $mode, array $post, string $year, string $empCode): void
{
    $site = eppTaskSite();
    $by = eppSoBy($empCode);
    $num = fn($b) => eppItemNumSql($b);
    $dateIso = $post['dateIso'];
    $poNo = eppSoT($so['PURC_ORDER']);
    $po = multiRec(
        "SELECT PURC_ORDER, ITEM_SER, SUPP_CODE, PORD_TYPE, SALE_ORDER, CR_TERM, SITE_CODE_ORD, CURR_CODE, TO_CHAR(EXCH_RATE) AS EXCH_TXT
           FROM BCS_PURCHASE_ORDER WHERE PURC_ORDER = :p_po",
        [':p_po' => $poNo]
    )[0] ?? null;
    if (!$po) {
        eppSdpFail("Purchase order {$poNo} of sale order " . eppSoT($so['SALE_ORDER']) . " wasn't found.");
    }
    $poSite = eppSoT($po['SITE_CODE_ORD']);
    $poSer = eppSoT($po['ITEM_SER']);
    $poType = eppSoT($po['PORD_TYPE']);
    $supp = eppSoT($po['SUPP_CODE']);
    [$poFe] = eppSoFin($poSite);
    [, $curr, $rt] = eppSoFin($site); // the old page's session currency
    $d = eppSdpRow($despId);
    $prd = eppSdpPeriod($dateIso, $year);

    // ---- goods receipt
    $smpl = (string)(multiRec(
        "SELECT PARAM_VALUE FROM BCS_SITE_PARAMS WHERE SITE_CODE = :p_s AND PARAM_NAME = 'SMPL_SER' AND STATUS = 'A'",
        [':p_s' => $poSite]
    )[0]['PARAM_VALUE'] ?? '');
    $grn = eppSdpNeedId($poSite, in_array($poSer, array_map('trim', explode(',', $smpl)), true) ? 'MR' : 'GR');
    $gb = [
        ':p_id' => $grn, ':p_date' => $dateIso, ':p_type' => $poType ?: null, ':p_site' => $poSite, ':p_po' => $poNo, ':p_supp' => $supp,
        ':p_dc' => $despId, ':p_lr' => eppSoT($d['LR_NO']) ?: null, ':p_curr' => eppSoT($po['CURR_CODE']) ?: null,
        ':p_rt' => eppPoNumText($po['EXCH_TXT']) ?: '1', ':p_ser' => $poSer ?: null, ':p_by' => $by,
        ':p_rem' => mb_substr(eppSoT($so['REMARKS']), 0, eppSdpSize('BCS_PO_RECEIPT', 'REMARKS', 100)) ?: null,
    ];
    eppTaskExec(
        "INSERT INTO BCS_PO_RECEIPT (TRAN_ID, TRAN_DATE, EFF_DATE, TRAN_TYPE, SITE_CODE, PURC_ORDER, SUPP_CODE, DC_NO, DC_DATE, AMOUNT, TAX,
                                     NET_AMT, TRAN_SER, LR_NO, CONFIRMED, VOUCH_CREATED, STATUS, CHG_ON, CURR_CODE, EXCH_RATE, ITEM_SER,
                                     CHG_BY, REMARKS, EMP_CODE_APRV, CONF_DATE)
         VALUES (:p_id, TO_DATE(:p_date, 'YYYY-MM-DD'), TO_DATE(:p_date, 'YYYY-MM-DD'), :p_type, :p_site, :p_po, :p_supp, :p_dc,
                 TO_DATE(:p_date, 'YYYY-MM-DD'), 0, 0, 0, 'P-RCP', :p_lr, 'Y', 'Y', 'C', SYSDATE, :p_curr, {$num(':p_rt')}, :p_ser,
                 :p_by, :p_rem, :p_by, SYSDATE)",
        $gb
    );
    foreach (multiRec(
        "SELECT TO_CHAR(PD.ID) AS LINE, PD.ITEM_CODE, DD.LOT_NO, " . eppSdpNumSql('SUM(DD.QUANTITY)') . " AS QTY,
                TO_CHAR(SUM(DD.NO_ART)) AS NOART, TO_CHAR(DD.MFG_DATE, 'YYYY-MM-DD') AS MFG, TO_CHAR(DD.EXP_DATE, 'YYYY-MM-DD') AS EXP,
                " . eppSdpNumSql('MAX(PD.RATE)') . " AS RATE, " . eppSdpNumSql('MAX(PD.RATE_CLG)') . " AS CLG,
                MAX(PD.TAX_CHAP) AS CHAP, MAX(PD.TAX_CLASS) AS CLS, MAX(PD.TAX_ENV) AS ENV, MAX(PD.UNIT) AS UNIT
           FROM BCS_DESPATCH_DETAILS DD JOIN BCS_PO_DETAILS PD ON DD.ITEM_CODE = PD.ITEM_CODE
          WHERE DD.SITE_CODE = :p_site AND PD.PURC_ORDER = :p_po AND DD.DESP_ID = :p_id
          GROUP BY PD.ID, PD.ITEM_CODE, DD.LOT_NO, DD.MFG_DATE, DD.EXP_DATE
          ORDER BY PD.ID",
        [':p_site' => $site, ':p_po' => $poNo, ':p_id' => $despId]
    ) ?: [] as $r) {
        $qty = eppPoNumText($r['QTY']);
        $rate = eppPoNumText($r['RATE']) ?: '0';
        $amt = eppSdpN((float)$qty * (float)$rate, 4);
        $lot = eppSoT($r['LOT_NO']);
        $item = eppSoT($r['ITEM_CODE']);
        $lb = [
            ':p_id' => $grn, ':p_item' => $item, ':p_po' => $poNo, ':p_qty' => $qty, ':p_rate' => $rate,
            ':p_clg' => eppPoNumText($r['CLG']) === '' ? null : eppPoNumText($r['CLG']), ':p_amt' => $amt, ':p_lot' => $lot ?: null,
            ':p_mfg' => (string)$r['MFG'] ?: null, ':p_exp' => (string)$r['EXP'] ?: null, ':p_cls' => eppSoT($r['CLS']) ?: null,
            ':p_chap' => eppSoT($r['CHAP']) ?: null, ':p_env' => eppSoT($r['ENV']) ?: null, ':p_unit' => eppSoT($r['UNIT']) ?: null,
            ':p_art' => (string)$r['NOART'] === '' ? null : (string)$r['NOART'], ':p_line' => (string)$r['LINE'], ':o_id' => '',
        ];
        eppTaskExec(
            "INSERT INTO BCS_PO_RECEIPT_DETAILS (TRAN_ID, ITEM_CODE, PURC_ORDER, QUANTITY, RATE, RATE_CLG, AMOUNT, TAX_AMT, NET_AMT, LOT_NO,
                                                 BATCH_NO, MFG_DATE, EXPIRY_DATE, TAX_CLASS, TAX_CHAP, TAX_ENV, UNIT, NO_ART, STATUS, LINE_NO_ORD)
             VALUES (:p_id, :p_item, :p_po, {$num(':p_qty')}, {$num(':p_rate')}, {$num(':p_clg')}, {$num(':p_amt')}, 0, {$num(':p_amt')},
                     :p_lot, :p_lot, TO_DATE(:p_mfg, 'YYYY-MM-DD'), TO_DATE(:p_exp, 'YYYY-MM-DD'), :p_cls, :p_chap, :p_env, :p_unit,
                     TO_NUMBER(:p_art), 'C', TO_NUMBER(:p_line))
             RETURNING TO_CHAR(ID) INTO :o_id",
            $lb,
            [':o_id']
        );
        $detId = (string)$lb[':o_id'];
        $tax = eppPrcTax($grn, $dateIso, $item, '', '', eppSoT($r['ENV']), $qty, $rate, $rate, $detId, $empCode);
        if ($tax === null) {
            eppSdpFail("The tax of {$item} on the goods receipt at {$poSite} couldn't be worked out.");
        }
        $tb = [':p_tax' => $tax, ':p_amt' => $amt, ':p_det' => $detId];
        eppTaskExec(
            "UPDATE BCS_PO_RECEIPT_DETAILS SET TAX_AMT = {$num(':p_tax')}, NET_AMT = {$num(':p_amt')} + {$num(':p_tax')} WHERE ID = TO_NUMBER(:p_det)",
            $tb
        );
    }
    $rec = multiRec(
        "SELECT " . eppSdpNumSql('NVL(SUM(QUANTITY * RATE), 0)') . " AS AMT, " . eppSdpNumSql('NVL(SUM(TAX_AMT), 0)') . " AS TAX,
                " . eppSdpNumSql('NVL(SUM(NET_AMT), 0)') . " AS NET
           FROM BCS_PO_RECEIPT_DETAILS WHERE TRAN_ID = :p_id",
        [':p_id' => $grn]
    )[0] ?? [];
    $rcpNet = round((float)eppPoNumText($rec['NET'] ?? '0'), 2);
    $hb = [':p_amt' => eppPoNumText($rec['AMT'] ?? '0') ?: '0', ':p_tax' => eppPoNumText($rec['TAX'] ?? '0') ?: '0', ':p_net' => eppSdpN($rcpNet, 2), ':p_id' => $grn];
    eppTaskExec("UPDATE BCS_PO_RECEIPT SET AMOUNT = {$num(':p_amt')}, TAX = {$num(':p_tax')}, NET_AMT = {$num(':p_net')} WHERE TRAN_ID = :p_id", $hb);
    $invNet = round((float)eppPoNumText(multiRec(
        "SELECT " . eppSdpNumSql('NET_AMT') . " AS N FROM BCS_SO_INVOICE WHERE INVOICE_ID = :p_id",
        [':p_id' => $despId]
    )[0]['N'] ?? '0'), 2);
    if (abs($invNet - $rcpNet) > 0.005) {
        eppSdpFail("The despatch amount (" . eppSdpMoney($invNet) . ") doesn't tally with the goods receipt amount at {$poSite} (" . eppSdpMoney($rcpNet) . ").");
    }

    // GL of the receipt (as Purchase Receipt): p2 = net, p1 = p2 less the posting values.
    $par = eppSdpParams('P-RCP', $grn, $poSite, $poSer, $poType);
    $p = [2 => eppSdpN($rcpNet, 2)];
    $sumPar = 0.0;
    foreach (range(6, 20) as $i) {
        $p[$i] = $par[$i];
        $sumPar += (float)$par[$i];
    }
    $p[1] = eppSdpN($rcpNet - $sumPar, 4);
    eppSdpGentran([
        'ser' => 'P-RCP', 'id' => $grn, 'date' => $dateIso, 'site' => $poSite, 'itemSer' => $poSer, 'year' => $year, 'prd' => $prd,
        'curr' => $curr, 'type' => $poType, 'remark' => "Against purchase order no. {$poNo}", 'user' => $by, 'p' => $p,
    ]);

    // The order's received quantities and the stock in.
    $ser = multiRec(
        "SELECT STK_OPT, BIN_NO_REQD FROM BCS_SITE_ITEMSER WHERE ITEM_SER = :p_ser AND SITE_CODE = :p_site",
        [':p_ser' => $poSer, ':p_site' => $poSite]
    )[0] ?? [];
    foreach (multiRec(
        "SELECT TO_CHAR(R.ID) AS ID, R.ITEM_CODE, " . eppSdpNumSql('R.QUANTITY') . " AS QTY, " . eppSdpNumSql('NVL(R.AMOUNT, 0)') . " AS AMT,
                NVL(R.BATCH_NO, R.LOT_NO) AS LOT, TO_CHAR(R.MFG_DATE, 'YYYY-MM-DD') AS MFG, TO_CHAR(R.EXPIRY_DATE, 'YYYY-MM-DD') AS EXP,
                TO_CHAR(R.LINE_NO_ORD) AS LINE, " . eppSdpNumSql('NVL(R.ADDITIONAL_COST, 0)') . " AS FRT,
                (SELECT " . eppSdpNumSql('ABS(NVL(SUM(T.TAX_AMT), 0))') . " FROM BCS_TAX_TRAN T
                  WHERE TRIM(T.TRAN_ID) = R.TRAN_ID AND T.ACCT_CODE_RECO IS NULL AND T.ITEM_CODE = R.ITEM_CODE AND T.TAX_ON = TO_CHAR(R.ID)) AS TAX,
                (SELECT MAX(S.QC_REQD) FROM BCS_SITE_ITEMS S WHERE S.ITEM_CODE = R.ITEM_CODE AND S.ITEM_SER = :p_ser AND S.SITE_CODE = :p_site) AS QC,
                (SELECT MAX(S.LOC_CODE_APRV) FROM BCS_SITE_ITEMS S WHERE S.ITEM_CODE = R.ITEM_CODE AND S.SITE_CODE = :p_site) AS LOC,
                (SELECT MAX(I.DESCR) FROM BCS_ITEM I WHERE I.ITEM_CODE = R.ITEM_CODE) AS DESCR
           FROM BCS_PO_RECEIPT_DETAILS R WHERE R.TRAN_ID = :p_id ORDER BY R.ITEM_CODE",
        [':p_id' => $grn, ':p_ser' => $poSer, ':p_site' => $poSite]
    ) ?: [] as $v) {
        $item = eppSoT($v['ITEM_CODE']);
        $qty = (float)eppPoNumText($v['QTY']);
        $db = [':p_qty' => eppSdpN($qty, 3), ':p_date' => $dateIso, ':p_line' => (string)$v['LINE']];
        eppTaskExec(
            "UPDATE BCS_PO_DETAILS SET DLV_QTY = NVL(DLV_QTY, 0) + {$num(':p_qty')}, DLV_DATE = TO_DATE(:p_date, 'YYYY-MM-DD') WHERE ID = TO_NUMBER(:p_line)",
            $db
        );
        $db = [':p_line' => (string)$v['LINE']];
        eppTaskExec("UPDATE BCS_PO_DETAILS SET STATUS = 'C' WHERE ID = TO_NUMBER(:p_line) AND DLV_QTY >= QUANTITY AND NVL(STATUS, 'O') = 'O'", $db);
        if (($ser['STK_OPT'] ?? '') !== 'Y' || eppSoT($v['QC']) !== 'N') {
            continue; // as the old page: only a stock series without QC is received here
        }
        $lot = eppSoT($v['LOT']);
        if (($ser['BIN_NO_REQD'] ?? '') === 'Y') {
            $master = eppTaskMaster('stock_bin_allocation');
            if (!$master) {
                eppSdpFail("The \"stock_bin_allocation\" task isn't set up (BCS_TASK_MASTER).");
            }
            $kb = [
                ':p_tid' => (string)$master['ID'], ':p_by' => $by, ':p_code' => $grn,
                ':p_desc' => mb_substr(mb_strtoupper("{$item} - " . eppSoT($v['DESCR']) . " - {$lot}"), 0, 120),
                ':p_grp' => $poSer, ':p_site' => $poSite, ':p_det' => (string)$v['ID'], ':p_item' => $item, ':p_new' => '',
            ];
            eppTaskExec(
                "INSERT INTO BCS_USER_TASKS (TASK_ID, CREATED_ON, CREATED_BY, EXPIRE_ON, STATUS, TRAN_CODE, TASK_TYPE, TRAN_DESC, TASK_GRP_DESC,
                                             SITE_CODE, UDF_1, UDF_2)
                 VALUES (:p_tid, SYSDATE, :p_by, SYSDATE + 2, 'O', :p_code, 'A', :p_desc, :p_grp, :p_site, :p_det, :p_item)
                 RETURNING TO_CHAR(ID) INTO :p_new",
                $kb,
                [':p_new']
            );
            eppTaskLog((string)$kb[':p_new'], (string)$master['ID'], $grn, $poSite, 'O', null, $empCode);
            continue;
        }
        $stkRate = number_format(((float)eppPoNumText($v['AMT']) + (float)eppPoNumText($v['FRT']) + (float)eppPoNumText($v['TAX'])) / max($qty, 0.001), 3, '.', '');
        eppPrcStockIn($dateIso, $item, $poSite, $lot, eppSdpN($qty, 3), eppSoT($v['LOC']), $grn, $stkRate, (string)$v['MFG'], (string)$v['EXP']);
    }
    $cb = [':p_po' => $poNo];
    eppTaskExec(
        "UPDATE BCS_PURCHASE_ORDER SET STATUS = 'C'
          WHERE PURC_ORDER = :p_po AND NOT EXISTS (SELECT 1 FROM BCS_PO_DETAILS WHERE PURC_ORDER = :p_po AND NVL(STATUS, 'O') <> 'C')",
        $cb
    );

    // ---- the receipt's voucher, payable and GL
    $sup = multiRec(
        "SELECT S.ACCT_CODE_AP, S.CCTR_CODE_AP,
                NVL(SS.SITE_CODE_PAY, S.SITE_CODE_PAY) AS PAY_SITE
           FROM BCS_SUPPLIER S LEFT JOIN BCS_SITE_SUPPLIER SS ON SS.SUPP_CODE = S.SUPP_CODE AND SS.SITE_CODE = :p_site
          WHERE S.SUPP_CODE = :p_supp",
        [':p_site' => $poSite, ':p_supp' => $supp]
    )[0] ?? [];
    $crDays = (string)(int)(multiRec("SELECT CR_DAYS FROM BCS_CREDIT_TERMS WHERE CR_TERM = :p_t", [':p_t' => eppSoT($po['CR_TERM'])])[0]['CR_DAYS'] ?? 0);
    $rnd = round(round($rcpNet) - $rcpNet, 2);
    $netAmt = round($rcpNet + $rnd, 2);
    $pv = eppSdpNeedId($poSite, 'PV');
    $dept = eppSoT(multiRec("SELECT DEPT_CODE FROM BCS_EMPLOYEE WHERE EMP_CODE = :p_e", [':p_e' => $empCode])[0]['DEPT_CODE'] ?? '');
    $vb = [
        ':p_pv' => $pv, ':p_date' => $dateIso, ':p_supp' => $supp, ':p_bill' => $despId, ':p_po' => $poNo, ':p_curr' => $curr ?: null,
        ':p_rt' => $rt ?: '1', ':p_ap' => eppSoT($sup['ACCT_CODE_AP'] ?? '') ?: null, ':p_cc' => eppSoT($sup['CCTR_CODE_AP'] ?? '') ?: null,
        ':p_cr' => eppSoT($po['CR_TERM']) ?: null, ':p_days' => $crDays, ':p_site' => $poSite, ':p_fe' => $poFe,
        ':p_net' => eppSdpN($netAmt, 2), ':p_tax' => eppPoNumText($rec['TAX'] ?? '0') ?: '0', ':p_emp' => $by, ':p_rnd' => eppSdpN($rnd, 2),
    ];
    eppTaskExec(
        "INSERT INTO BCS_PO_VOUCHER (TRAN_ID, TRAN_DATE, EFF_DATE, SUPP_CODE, BILL_NO, BILL_DATE, PURC_ORDER, CURR_CODE, EXCH_RATE, ACCT_CODE,
                                     CCTR_CODE, AUTO_PAY, CR_TERM, DUE_DATE, SITE_CODE, FIN_ENTITY, BILL_AMT, TAX_AMT, TOT_AMT, CONFIRMED,
                                     CONF_DATE, EMP_CODE, EMP_CODE_APRV, NET_AMT, NET_AMT_BC, RND_AMT, CHG_ON, CHG_BY)
         VALUES (:p_pv, TO_DATE(:p_date, 'YYYY-MM-DD'), TO_DATE(:p_date, 'YYYY-MM-DD'), :p_supp, :p_bill, TO_DATE(:p_date, 'YYYY-MM-DD'),
                 :p_po, :p_curr, {$num(':p_rt')}, :p_ap, :p_cc, 'N', :p_cr, TO_DATE(:p_date, 'YYYY-MM-DD') + TO_NUMBER(:p_days), :p_site,
                 :p_fe, {$num(':p_net')}, {$num(':p_tax')}, {$num(':p_net')}, 'Y', SYSDATE, :p_emp, :p_emp, {$num(':p_net')}, 0,
                 {$num(':p_rnd')}, SYSDATE, :p_emp)",
        $vb
    );
    $wb = [
        ':p_pv' => $pv, ':p_grn' => $grn, ':p_ap' => $vb[':p_ap'], ':p_cc' => $vb[':p_cc'], ':p_amt' => eppSdpN($rcpNet, 2),
        ':p_emp' => $by, ':p_tax' => $vb[':p_tax'], ':p_rt' => $vb[':p_rt'], ':p_dept' => $dept ?: null, ':p_po' => $poNo,
    ];
    eppTaskExec(
        "INSERT INTO BCS_PO_VOUCHER_DETAILS (TRAN_ID, TRAN_ID_RCP, ACCT_CODE, CCTR_CODE, AMOUNT, EMP_CODE, TAX_AMT, EXCH_RATE, AUTO_GENERATED,
                                             DEPT_CODE, PURC_ORDER)
         VALUES (:p_pv, :p_grn, :p_ap, :p_cc, {$num(':p_amt')}, :p_emp, {$num(':p_tax')}, {$num(':p_rt')}, 'Y', :p_dept, :p_po)",
        $wb
    );
    $pb = [':p_pp' => eppSdpNeedId($poSite, 'PP'), ':p_pv' => $pv];
    eppTaskExec(
        "INSERT INTO BCS_MISC_PAYABLES (TRAN_ID, TRAN_SER, TRAN_DATE, REF_NO, REF_DATE, BILL_NO, BILL_DATE, CURR_CODE, EXCH_RATE, SUNDRY_CODE,
                                        ACCT_CODE, CCTR_CODE, DUE_DATE, SITE_CODE, FIN_ENTITY, TOT_AMT, ADJ_AMT, STATUS, STATUS_DATE, SUNDRY_TYPE,
                                        BANK_CODE, AUTO_PAY, PAY_MODE, PAID, ADV_AMT, PURC_ORDER, SUPP_BILL_AMT, REF_SER_ORG)
         SELECT :p_pp, 'VOUCH', V.TRAN_DATE, V.TRAN_ID, V.TRAN_DATE, V.BILL_NO, V.BILL_DATE, V.CURR_CODE, V.EXCH_RATE, V.SUPP_CODE,
                V.ACCT_CODE, V.CCTR_CODE, V.DUE_DATE, V.SITE_CODE, V.FIN_ENTITY, V.TOT_AMT, 0, 'A', SYSDATE, 'S',
                V.BANK_CODE, V.AUTO_PAY, V.PAY_MODE, V.PAID, V.ADV_AMT, V.PURC_ORDER, V.SUPP_BILL_AMT, 'VOUCH'
           FROM BCS_PO_VOUCHER V WHERE V.TRAN_ID = :p_pv",
        $pb
    );
    $rb = [':p_pv' => $pv, ':p_net' => eppSdpN($rcpNet, 2), ':p_grn' => $grn];
    eppTaskExec(
        "UPDATE BCS_PO_RECEIPT SET INVOICE_NO = :p_pv, ADJ_AMT = NVL(ADJ_AMT, 0) + {$num(':p_net')}, INVOICE_DATE = SYSDATE, VOUCH_CREATED = 'Y'
          WHERE TRAN_ID = :p_grn",
        $rb
    );
    eppSdpGentran([
        'ser' => 'VOUCH', 'id' => $pv, 'date' => $dateIso, 'site' => $poSite, 'itemSer' => $poSer, 'year' => $year, 'prd' => $prd,
        'sundry' => $supp, 'sundryType' => 'S', 'curr' => $curr, 'type' => $poType, 'remark' => "Against GRN {$grn}", 'user' => $by,
        'p' => [1 => eppSdpN($netAmt, 2), 2 => eppSdpN($rcpNet, 2), 19 => eppSdpN($rnd < 0 ? abs($rnd) : 0, 2), 20 => eppSdpN($rnd > 0 ? $rnd : 0, 2)],
    ]);
    $paySite = eppSoT($sup['PAY_SITE'] ?? '') ?: $poSite;
    if ($paySite !== $poSite && $netAmt > 0) {
        $res = eppPurPlsql(
            "DECLARE vret NUMBER;
             BEGIN bcs_gentran.ibca_pay_gentran(:p_fe, :p_site, :p_pay, :p_supp, :p_pv, {$num(':p_amt')}, :p_user, vret); :o_ret := TO_CHAR(vret); END;",
            [':p_fe' => $poFe, ':p_site' => $poSite, ':p_pay' => $paySite, ':p_supp' => $supp, ':p_pv' => $pv, ':p_amt' => eppSdpN($netAmt, 2), ':p_user' => $by],
            [':o_ret']
        );
        if ((string)$res[':o_ret'] === '0') {
            eppSdpFail("The inter-branch payment of voucher {$pv} to {$paySite} failed.");
        }
    }

    if ($mode === 'A') {
        eppSdpChainDespatch($despId, $po, $grn, $poSite, $poFe, $year, $empCode);
    }
}

/**
 * Mode A: at the purchase order's site, the despatch of the sale order the purchase order was made for, from the goods
 * receipt's lots (bin NA), and, unless that order is a proforma order, its invoice and postings (eppSdpPost).
 */
function eppSdpChainDespatch(string $mainId, array $po, string $grn, string $poSite, string $poFe, string $year, string $empCode): void
{
    $site = eppTaskSite();
    $by = eppSoBy($empCode);
    $num = fn($b) => eppItemNumSql($b);
    $soNo = eppSoT($po['SALE_ORDER']);
    $so1 = multiRec(
        "SELECT S.SALE_ORDER, TO_CHAR(S.ORDER_DATE, 'YYYY-MM-DD') AS ORD_ISO, S.ORDER_CAT, S.PRICE_LIST, S.PRICE_LIST_CLG, S.CUST_CODE_DLV,
                NVL(S.ALLOC_FLAG, 'N') AS PROFORMA, C1.CUST_NAME AS DLV_NAME
           FROM BCS_SALES_ORDER S JOIN BCS_CUSTOMER C1 ON C1.CUST_CODE = S.CUST_CODE_DLV
          WHERE S.SALE_ORDER = :p_so AND S.SITE_CODE = :p_site",
        [':p_so' => $soNo, ':p_site' => $poSite]
    )[0] ?? null;
    if (!$so1) {
        eppSdpFail("Sale order {$soNo} of purchase order " . eppSoT($po['PURC_ORDER']) . " wasn't found at {$poSite}.");
    }
    $main = eppSdpRow($mainId);
    $dateIso = (string)$main['DESP_ISO'];
    $proforma = eppSoT($so1['PROFORMA']) === 'Y';
    $cat = eppSoT($so1['ORDER_CAT']);
    $ref = eppSdpSeries($cat, $proforma);
    $despId = eppSdpNeedId($poSite, $ref);
    [, $curr, $rt] = eppSoFin($site);
    $hb = [
        ':p_id' => $despId, ':p_date' => $dateIso, ':p_site' => $poSite, ':p_so' => $soNo, ':p_curr' => $curr ?: null, ':p_rt' => $rt ?: '1',
        ':p_by' => $by, ':p_ref' => $mainId, ':p_art' => eppSoT($main['NO_ART']) ?: null, ':p_pf' => $proforma ? 'Y' : 'N',
        ':p_valid' => $proforma ? eppSdpRefDate($dateIso) : null,
    ];
    eppTaskExec(
        "INSERT INTO BCS_SO_DESPATCH (DESP_ID, DESP_DATE, SITE_CODE, SORD_NO, SORD_DATE, CUST_CODE, CUST_CODE_DLV, EFF_DATE, DLV_ADD1, DLV_ADD2,
                                      DLV_ADD3, DLV_CITY, DLV_PIN, DLV_EMAIL, COUNT_CODE_DLV, STATE_CODE_DLV, DLV_TELE1, DLV_TELE2, DLV_TELE3,
                                      GP_DATE, GR_DATE, CONFIRMED, CONF_DATE, STATUS, NO_ART, CURR_CODE, EXCH_RATE, TOT_VALUE, INVOICE_NO,
                                      PROFORMA_NO, PROFORMA_FLAG, REF_DATE, CHG_ON, CHG_BY, ITYP_CODE, GST_NO, DLV_GST_NO, DESP_REF)
         SELECT :p_id, TO_DATE(:p_date, 'YYYY-MM-DD'), :p_site, S.SALE_ORDER, S.ORDER_DATE, S.CUST_CODE, S.CUST_CODE_DLV,
                TO_DATE(:p_date, 'YYYY-MM-DD'), S.DLV_ADD1, S.DLV_ADD2, S.DLV_ADD3, S.DLV_CITY, S.DLV_PIN, S.DLV_EMAIL, S.COUNT_CODE_DLV,
                S.STATE_CODE_DLV, S.DLV_TELE1, S.DLV_TELE2, S.DLV_TELE3, SYSDATE, SYSDATE,
                CASE WHEN :p_pf = 'Y' THEN 'N' ELSE 'Y' END, SYSDATE, CASE WHEN :p_pf = 'Y' THEN 'N' ELSE 'C' END,
                TO_NUMBER(:p_art), :p_curr, {$num(':p_rt')}, 0, CASE WHEN :p_pf = 'Y' THEN NULL ELSE :p_id END,
                CASE WHEN :p_pf = 'Y' THEN :p_id END, CASE WHEN :p_pf = 'Y' THEN 'Y' END, TO_DATE(:p_valid, 'YYYY-MM-DD'), SYSDATE, :p_by,
                'C', C.GST_NO, C1.GST_NO, :p_ref
           FROM BCS_SALES_ORDER S JOIN BCS_CUSTOMER C ON C.CUST_CODE = S.CUST_CODE JOIN BCS_CUSTOMER C1 ON C1.CUST_CODE = S.CUST_CODE_DLV
          WHERE S.SALE_ORDER = :p_so",
        $hb
    );
    $db = [':p_id' => $despId, ':p_site' => $poSite];
    eppTaskExec(
        "INSERT INTO BCS_TRAN_DECLARATION (TRAN_ID, DESCR, DECL_ID)
         SELECT :p_id, DESCR, ID FROM BCS_SITE_DECLARATION WHERE STATUS = 'A' AND DEFAULT_PRINT = 'Y' AND SITE_CODE = :p_site AND TRAN_REF = 'S-INV'",
        $db
    );

    $zero = $cat === 'ZO';
    $pl = eppSoT($so1['PRICE_LIST']);
    $plc = eppSoT($so1['PRICE_LIST_CLG']);
    $taken = []; // sale order line => quantity given in this run
    $total = 0.0;
    foreach (multiRec(
        "SELECT ITEM_CODE, LOT_NO FROM BCS_DESPATCH_DETAILS WHERE SITE_CODE = :p_site AND DESP_ID = :p_id GROUP BY ITEM_CODE, LOT_NO ORDER BY ITEM_CODE, LOT_NO",
        [':p_site' => $site, ':p_id' => $mainId]
    ) ?: [] as $det) {
        $item = eppSoT($det['ITEM_CODE']);
        foreach (multiRec(
            "SELECT " . eppSdpNumSql('QUANTITY') . " AS QTY, TO_CHAR(NO_ART) AS NO_ART, NVL(BATCH_NO, LOT_NO) AS LOT,
                    TO_CHAR(MFG_DATE, 'YYYY-MM-DD') AS MFG, TO_CHAR(EXPIRY_DATE, 'YYYY-MM-DD') AS EXP
               FROM BCS_PO_RECEIPT_DETAILS WHERE TRAN_ID = :p_grn AND ITEM_CODE = :p_item AND LOT_NO = :p_lot ORDER BY ID",
            [':p_grn' => $grn, ':p_item' => $item, ':p_lot' => eppSoT($det['LOT_NO'])]
        ) ?: [] as $g) {
            $left = (float)eppPoNumText($g['QTY']);
            $lot = eppSoT($g['LOT']);
            foreach (multiRec(
                "SELECT TO_CHAR(D.ID) AS ID, D.UNIT, D.TAX_CLASS, D.TAX_CHAP, D.TAX_ENV,
                        (SELECT " . eppSdpNumSql('NVL(SUM(X.QUANTITY - NVL(X.QTY_DESP, 0)), 0)') . " FROM BCS_SO_ITEMS X
                          WHERE X.SALE_ORDER = D.SALE_ORDER AND X.ITEM_CODE = D.ITEM_CODE AND X.ITEM_REF = D.ID) AS REM,
                        (SELECT MAX(X.SCHEME_CODE) FROM BCS_SO_ITEMS X
                          WHERE X.SALE_ORDER = D.SALE_ORDER AND X.ITEM_CODE = D.ITEM_CODE AND X.ITEM_REF = D.ID AND X.NATURE = 'F') AS SCH
                   FROM BCS_SO_DETAILS D WHERE D.SALE_ORDER = :p_so AND D.ITEM_CODE = :p_item
                  ORDER BY CASE WHEN D.SCHEME_CODE IS NULL THEN 0 ELSE 1 END, D.ID",
                [':p_so' => $soNo, ':p_item' => $item]
            ) ?: [] as $sd) {
                if ($left <= 0.0005) {
                    break;
                }
                $sodet = (string)$sd['ID'];
                $rem = round((float)eppPoNumText($sd['REM']) - ($taken[$sodet] ?? 0.0), 3);
                if ($rem <= 0) {
                    continue;
                }
                $q = round(min($left, $rem), 3);
                $left = round($left - $q, 3);
                $taken[$sodet] = ($taken[$sodet] ?? 0.0) + $q;
                $rate = $zero ? 0.0 : eppSdpLotPrice($pl, $item, $lot);
                $clg = eppSdpLotPrice($plc, $item, $lot);
                [$factor, $perF] = eppSdpScheme(eppSoT($sd['SCH']), $item);
                $disc = eppSdpDisc($q, $rate, $factor, $perF);
                $discClg = eppSdpDisc($q, $clg, $factor, $perF);
                $loc = eppSoT(multiRec(
                    "SELECT MAX(LOC_CODE_APRV) AS L FROM BCS_SITE_ITEMS WHERE ITEM_CODE = :p_i AND SITE_CODE = :p_s",
                    [':p_i' => $item, ':p_s' => $poSite]
                )[0]['L'] ?? '');
                $lb = [
                    ':p_id' => $despId, ':p_so' => $soNo, ':p_item' => $item, ':p_lot' => $lot, ':p_qty' => eppSdpN($q, 3), ':p_loc' => $loc ?: null,
                    ':p_unit' => eppSoT($sd['UNIT']) ?: null, ':p_rate' => eppSdpN($rate), ':p_art' => (string)$g['NO_ART'] === '' ? null : (string)$g['NO_ART'],
                    ':p_site' => $poSite, ':p_mfg' => (string)$g['MFG'] ?: null, ':p_exp' => (string)$g['EXP'] ?: null, ':p_by' => $by,
                    ':p_mfgs' => $site, ':p_clg' => eppSdpN($clg), ':p_disc' => eppSdpN($disc, 2), ':p_sodet' => $sodet, ':p_date' => $dateIso,
                    ':o_id' => '',
                ];
                eppTaskExec(
                    "INSERT INTO BCS_DESPATCH_DETAILS (DESP_ID, SORD_NO, ITEM_CODE_ORD, ITEM_CODE, LOT_NO, BIN_NO, QUANTITY_ORD, QUANTITY, LOC_CODE,
                                                       STATUS, UNIT_STD, UNIT, QUANTITY_STDUOM, RATE_STDUOM, INVOICE_ID, NO_ART, SITE_CODE, MFG_DATE,
                                                       EXP_DATE, CHG_DATE, CHG_USER, SITE_CODE_MFG, RATE_CLG, TAX_AMT, RATE_STD, COST_RATE, LINE_TYPE,
                                                       SCHEME_DISC, SODET_ID)
                     VALUES (:p_id, :p_so, :p_item, :p_item, :p_lot, 'NA', {$num(':p_qty')}, {$num(':p_qty')}, :p_loc,
                             'C', :p_unit, :p_unit, {$num(':p_qty')}, {$num(':p_rate')}, :p_id, TO_NUMBER(:p_art), :p_site,
                             TO_DATE(:p_mfg, 'YYYY-MM-DD'), TO_DATE(:p_exp, 'YYYY-MM-DD'), SYSDATE, :p_by, :p_mfgs, {$num(':p_clg')}, 0,
                             {$num(':p_rate')},
                             (SELECT MAX(B.RATE) KEEP (DENSE_RANK LAST ORDER BY B.ASON_DATE) FROM BCS_STOCK_BALANCE B
                               WHERE B.LOT_NO = :p_lot AND B.ITEM_CODE = :p_item AND B.SITE_CODE = :p_site AND B.ASON_DATE <= TO_DATE(:p_date, 'YYYY-MM-DD')),
                             'C', {$num(':p_disc')}, TO_NUMBER(:p_sodet))
                     RETURNING TO_CHAR(ID) INTO :o_id",
                    $lb,
                    [':o_id']
                );
                $detId = (string)$lb[':o_id'];
                $taxable = round($rate * $q - $disc, 2);
                $tax = eppSdpTaxIns($despId, (string)$so1['ORD_ISO'], $item, $lot, $poFe, eppSoT($sd['TAX_CHAP']), eppSoT($sd['TAX_CLASS']),
                    eppSoT($sd['TAX_ENV']), $taxable, round($clg * $q - $discClg, 2), $detId, $by);
                if ($tax === null) {
                    eppSdpFail("The tax of {$item} on the despatch at {$poSite} couldn't be worked out.");
                }
                $tb = [':p_tax' => eppSdpN($tax, 2), ':p_det' => $detId];
                eppTaskExec("UPDATE BCS_DESPATCH_DETAILS SET TAX_AMT = {$num(':p_tax')} WHERE ID = TO_NUMBER(:p_det)", $tb);
                eppSdpStock('alloc', $dateIso, $item, $poSite, $lot, 'NA', $q, $loc, $despId);
                $total += $taxable + $tax;
            }
        }
    }
    $vb = [':p_tot' => eppSdpN($total, 2), ':p_id' => $despId];
    eppTaskExec("UPDATE BCS_SO_DESPATCH SET TOT_VALUE = {$num(':p_tot')} WHERE DESP_ID = :p_id", $vb);
    if ($proforma) {
        return;
    }
    $post = eppSdpPost($despId, [
        'site' => $poSite, 'fe' => $poFe, 'year' => $year, 'by' => $by, 'empCode' => $empCode,
        'rnd' => null, 'credit' => null, 'crTermOfCustomer' => true,
    ]);
    if (in_array(eppSoT($post['cust']['SUPPLY_TYPE'] ?? ''), ['B2B', 'EXPWOP'], true)) {
        eppSdpRaiseTask('e_invoice', $despId, eppSoT($so1['DLV_NAME']), $poSite, $post['divsn'], $dateIso, $empCode);
    }
}
