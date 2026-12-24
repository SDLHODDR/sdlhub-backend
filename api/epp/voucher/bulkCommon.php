<?php
/*
 * Voucher > Bulk Voucher (old misc_voucher_bulk.php / misc_voucher_bulk_sv.php): one amount for
 * each employee of some payroll groups (e.g. a bonus), made into one voucher per employee.
 *
 *   BCS_BULK_VOUCHER      the head: date, VOUCH_TYPE (M-ADV Advance / M-VOUC Misc Voucher), the
 *                         credit and debit accounts + cost centres, header / details remarks,
 *                         PROC_GRP (the groups, comma separated), SITE_CODE, STATUS N / A.
 *   BCS_BULK_VOUCHER_DET  an employee's amount (REF_ID = the head) and, once confirmed, VOUCH_NO.
 *
 *   Save the head, then the employees' amounts; Confirm makes for each employee with an amount a
 *   Miscellaneous Voucher (GET_TRANID 'MV'; TRAN_TYPE AV for Advance, MV for Misc), party the
 *   employee, authorized at once as the old page: its payable (BCS_MISC_PAYABLES 'PP' M-VOUC +
 *   BCS_MISC_PAYABLES_ADJ 'PJ'; an Advance also gets its M-ADV advance payable + adjustment) and its
 *   posting (bcs_gentran.manual_gentran: the debit account debited, the credit account credited).
 *   The head becomes A (Authorized) and can't be changed any more.
 *
 * Changes to the old page:
 *   - a confirmed bulk voucher can't be saved or confirmed again (the old page made its vouchers a
 *     second time); Confirm needs at least one amount, and all its vouchers are made or none;
 *   - the date must be within the EPP year; amounts can have at most 2 decimals and can't be
 *     negative (the old page dropped them silently);
 *   - amounts can only be given to employees of the groups chosen; removing a group removes its
 *     employees' amounts;
 *   - the voucher's posting reads its amount from the voucher row.
 */

require_once __DIR__ . "/voucherCommon.php";

const EPP_BV_PROC = 'misc_voucher_bulk.php';
const EPP_BV_NAME = 'Bulk Voucher';
const EPP_BV_TYPES = ['M-ADV' => 'Advance', 'M-VOUC' => 'Misc Voucher'];
const EPP_BV_STATUS = ['N' => 'New', 'A' => 'Authorized'];
const EPP_BV_REF = 'M-VOUC';

function eppBvAccess(string $empCode, bool $needEdit = false): string
{
    return eppItemAccess($empCode, EPP_BV_PROC, EPP_BV_NAME, null, $needEdit);
}

function eppBvTypes(): array
{
    return array_map(fn($k, $v) => ['value' => $k, 'label' => $v], array_keys(EPP_BV_TYPES), EPP_BV_TYPES);
}

/** The site's bulk vouchers of the year for the picker: [{value, label}], newest first. */
function eppBvList(array $ctx): array
{
    return array_map(fn($r) => [
        'value' => $r['BID'],
        'label' => (EPP_BV_TYPES[(string)$r['T']] ?? $r['T']) . ": {$r['BID']} - {$r['DT']}"
            . (trim((string)$r['R1']) !== '' ? ', ' . trim((string)$r['R1']) : ''),
    ], multiRec(
        "SELECT TO_CHAR(ID) AS BID, TRIM(VOUCH_TYPE) AS T, TO_CHAR(TRAN_DATE, 'DD-MM-YYYY') AS DT, REMARKS1 AS R1 FROM BCS_BULK_VOUCHER
          WHERE SITE_CODE = :p_site AND TRAN_DATE BETWEEN TO_DATE(:p_from, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD')
          ORDER BY ID DESC",
        [':p_site' => $ctx['site'], ':p_from' => $ctx['yearStart'], ':p_to' => $ctx['yearEnd']]
    ) ?: []);
}

/** A bulk voucher of the site (raw columns), or null. */
function eppBvRow(string $id, string $site): ?array
{
    if (!ctype_digit($id)) {
        return null;
    }
    return multiRec(
        "SELECT TO_CHAR(ID) AS ID, TRIM(VOUCH_TYPE) AS VTYPE, TO_CHAR(TRAN_DATE, 'YYYY-MM-DD') AS TRAN_DATE, TRIM(ACCT_CODE_DR) AS ACCT_DR,
                TRIM(CCTR_CODE_DR) AS CCTR_DR, TRIM(ACCT_CODE_CR) AS ACCT_CR, TRIM(CCTR_CODE_CR) AS CCTR_CR, PROC_GRP, REMARKS1, REMARKS2,
                TRIM(STATUS) AS STATUS
           FROM BCS_BULK_VOUCHER WHERE ID = :p_id AND SITE_CODE = :p_site",
        [':p_id' => $id, ':p_site' => $site]
    )[0] ?? null;
}

/** The groups saved on a head: ['G1', ...]. */
function eppBvGroupList(?string $csv): array
{
    return array_values(array_filter(array_map('trim', explode(',', (string)$csv)), 'strlen'));
}

/** The payroll groups of the site's employees: [{value, label}], with $keep. */
function eppBvGroups(array $ctx, array $keep = []): array
{
    $rows = multiRec(
        "SELECT DISTINCT TRIM(E.PROC_GROUP) AS V, P.PGRP_DESC AS D
           FROM BCS_EMPLOYEE E JOIN BCS_PAYROLL_GROUPS P ON P.PGRP_CODE = E.PROC_GROUP
          WHERE E.PAY_SITE = :p_site
          ORDER BY 1",
        [':p_site' => $ctx['site']]
    ) ?: [];
    $out = array_map(fn($r) => ['value' => $r['V'], 'label' => $r['V'] . (trim((string)$r['D']) !== '' ? ' - ' . trim((string)$r['D']) : '')], $rows);
    $have = array_column($out, 'value');
    foreach ($keep as $g) {
        if (!in_array($g, $have, true)) {
            $out[] = ['value' => $g, 'label' => $g, 'kept' => true];
        }
    }
    return $out;
}

/**
 * The employees as the page lists them: of the groups (New) or with an amount (Authorized), with
 * their amounts and vouchers: [{code, name, designation, group, amount, vouchNo, active}] (as the old page,
 * employees who left are listed too).
 */
function eppBvEmployees(array $bv): array
{
    $b = [':p_ref' => $bv['ID']];
    if ($bv['STATUS'] === 'A') {
        $where = "E.EMP_CODE IN (SELECT D.EMP_CODE FROM BCS_BULK_VOUCHER_DET D WHERE D.REF_ID = :p_ref)";
    } else {
        $groups = eppBvGroupList($bv['PROC_GRP']);
        if (!$groups) {
            return [];
        }
        $names = [];
        foreach ($groups as $i => $g) {
            $b[":p_g{$i}"] = $g;
            $names[] = ":p_g{$i}";
        }
        $where = "TRIM(E.PROC_GROUP) IN (" . implode(', ', $names) . ")";
    }
    return array_map(fn($r) => [
        'code' => $r['CODE'], 'name' => trim((string)$r['NM']), 'designation' => trim((string)$r['DESIG']), 'group' => (string)$r['GRP'],
        'amount' => (string)$r['AMT'], 'vouchNo' => (string)$r['VNO'], 'active' => (string)$r['ST'] === 'A',
    ], multiRec(
        "SELECT TRIM(E.EMP_CODE) AS CODE, TRIM(REGEXP_REPLACE(E.EMP_FNAME || ' ' || E.EMP_MNAME || ' ' || E.EMP_LNAME, ' +', ' ')) AS NM,
                DS.DESI_DESC AS DESIG, TRIM(E.PROC_GROUP) AS GRP,
                CASE WHEN D.ID IS NULL THEN NULL ELSE " . eppObAmtSql('D.AMOUNT') . " END AS AMT, TRIM(D.VOUCH_NO) AS VNO,
                TRIM(E.STATUS) AS ST
           FROM BCS_EMPLOYEE E
           LEFT JOIN BCS_BULK_VOUCHER_DET D ON D.REF_ID = :p_ref AND D.EMP_CODE = E.EMP_CODE
           LEFT JOIN BCS_DESIGNATION DS ON DS.DESI_ID = E.DESIGNATION
          WHERE {$where}
          ORDER BY E.PROC_GROUP, E.DESIGNATION, E.EMP_CODE",
        $b
    ) ?: []);
}

/** A bulk voucher as the page shows it; null when it isn't the site's. */
function eppBvView(string $id, array $ctx, string $access): ?array
{
    $bv = eppBvRow($id, $ctx['site']);
    if (!$bv) {
        return null;
    }
    $emps = eppBvEmployees($bv);
    $total = '0.000';
    $count = 0;
    foreach ($emps as $e) {
        if ($e['amount'] !== '') {
            $total = eppObSub($total, '-' . $e['amount']);
            $count++;
        }
    }
    $status = $bv['STATUS'] ?: 'N';
    $inYear = $bv['TRAN_DATE'] >= $ctx['yearStart'] && $bv['TRAN_DATE'] <= $ctx['yearEnd'];
    $editable = $access === 'edit' && $status === 'N' && $inYear;
    return [
        'id' => $bv['ID'], 'date' => $bv['TRAN_DATE'], 'type' => $bv['VTYPE'], 'remarks1' => trim((string)$bv['REMARKS1']),
        'remarks2' => trim((string)$bv['REMARKS2']), 'acctCr' => (string)$bv['ACCT_CR'], 'cctrCr' => (string)$bv['CCTR_CR'],
        'acctDr' => (string)$bv['ACCT_DR'], 'cctrDr' => (string)$bv['CCTR_DR'], 'groups' => eppBvGroupList($bv['PROC_GRP']),
        'status' => $status, 'statusText' => EPP_BV_STATUS[$status] ?? $status, 'editable' => $editable,
        'total' => substr($total, 0, -1), 'count' => $count, 'employees' => $emps,
        'canConfirm' => $editable && $count > 0,
    ];
}

/** The page's data: {context, access, vouchers, types, groups, accounts[, voucher, cctrsCr, cctrsDr]}. */
function eppBvPage(array $ctx, string $access, string $id = ''): array
{
    $view = $id !== '' ? eppBvView($id, $ctx, $access) : null;
    $out = [
        'context' => eppVchContextOut($ctx), 'access' => $access, 'vouchers' => eppBvList($ctx), 'types' => eppBvTypes(),
        'groups' => eppBvGroups($ctx, $view ? $view['groups'] : []),
        'accounts' => eppTsAccounts($view ? array_values(array_filter([$view['acctCr'], $view['acctDr']])) : []),
    ];
    if ($id !== '') {
        $out['voucher'] = $view;
        if ($view) {
            $out['cctrsCr'] = $view['acctCr'] !== '' ? eppObAcctCctrs($view['acctCr'], [$view['cctrCr']]) : [];
            $out['cctrsDr'] = $view['acctDr'] !== '' ? eppObAcctCctrs($view['acctDr'], [$view['cctrDr']]) : [];
        }
    }
    return $out;
}

/** Locks a New head of the site for a change: the head (eppBvRow); stops otherwise. */
function eppBvLockNew(string $id, array $ctx): array
{
    $bv = eppBvRow($id, $ctx['site']);
    if (!$bv) {
        apiResponse(false, "This bulk voucher isn't there any more. Please reload the page.", null, 404);
    }
    $b = [':p_id' => $bv['ID'], ':p_site' => $ctx['site']];
    $locked = eppTaskExec("UPDATE BCS_BULK_VOUCHER SET STATUS = STATUS WHERE ID = :p_id AND SITE_CODE = :p_site AND NVL(STATUS, 'N') = 'N'", $b);
    if ($locked !== 1) {
        eppTsRollback();
        apiResponse(false, "Bulk voucher {$bv['ID']} is already authorized and can't be changed.", null, 409);
    }
    if ($bv['TRAN_DATE'] < $ctx['yearStart'] || $bv['TRAN_DATE'] > $ctx['yearEnd']) {
        eppTsRollback();
        apiResponse(false, "Bulk voucher {$bv['ID']} is dated in another year. Please choose that year to change it.", null, 409);
    }
    return $bv;
}

/** A new number of a series (UTILITY_PROC.GET_TRANID), or throws. */
function eppBvTranId(array $ctx, string $series): string
{
    $id = trim((string)(multiRec(
        "SELECT UTILITY_PROC.GET_TRANID(:p_site, :p_year, :p_ser) AS TRAN_ID FROM DUAL",
        [':p_site' => $ctx['site'], ':p_year' => $ctx['year'], ':p_ser' => $series]
    )[0]['TRAN_ID'] ?? ''));
    if ($id === '') {
        throw new RuntimeException("No number from GET_TRANID {$series} for {$ctx['site']} {$ctx['year']}");
    }
    return $id;
}

/** One bcs_gentran.manual_gentran posting of a voucher (its amount: the voucher's BILL_AMT); false when it fails. */
function eppBvGentran(string $mv, array $bv, array $ctx, string $prd, string $sundCode, ?string $sundType, string $remark,
                      string $user, string $acct, string $cctr, string $dc, string $cont): bool
{
    $res = eppVchPlsql(
        "DECLARE l_trc VARCHAR2(20); l_res NUMBER; l_amt NUMBER;
         BEGIN
             SELECT ABS(BILL_AMT) INTO l_amt FROM BCS_MISC_VOUCHER WHERE TRAN_ID = :p_id;
             bcs_gentran.manual_gentran(:p_ref, :p_id, TO_DATE(:p_date, 'YYYY-MM-DD'), :p_site, NULL, :p_year, :p_prd,
                                        :p_scode, :p_stype, :p_curr, NULL, :p_rem, :p_user, :p_acct, :p_cctr,
                                        l_amt, :p_dc, :p_cont, l_trc, l_res);
             :o_res := TO_CHAR(l_res);
         END;",
        [
            ':p_ref' => EPP_BV_REF, ':p_id' => $mv, ':p_date' => $bv['TRAN_DATE'], ':p_site' => $ctx['site'], ':p_year' => $ctx['year'],
            ':p_prd' => $prd, ':p_scode' => $sundCode, ':p_stype' => $sundType, ':p_curr' => $ctx['curr'],
            ':p_rem' => $remark === '' ? null : mb_substr($remark, 0, 100), ':p_user' => $user, ':p_acct' => $acct,
            ':p_cctr' => $cctr === '' ? null : $cctr, ':p_dc' => $dc, ':p_cont' => $cont,
        ],
        [':o_res']
    );
    return trim((string)$res[':o_res']) !== '-1';
}

/**
 * Makes one employee's voucher of a bulk voucher, authorized and posted (old confirmData): the head
 * (eppBvRow) and the line {ID, EMP_CODE, NM}. Returns the voucher number; throws DomainException
 * when the posting fails.
 */
function eppBvMakeVoucher(array $bv, array $line, array $ctx, string $by): string
{
    $adv = $bv['VTYPE'] === 'M-ADV';
    $prd = str_replace('-', '', substr($bv['TRAN_DATE'], 0, 7));
    $mv = eppBvTranId($ctx, 'MV');
    $b = [
        ':p_id' => $mv, ':p_date' => $bv['TRAN_DATE'], ':p_tt' => $adv ? 'AV' : 'MV', ':p_curr' => $ctx['curr'], ':p_rate' => $ctx['rate'],
        ':p_ap' => $bv['ACCT_CR'], ':p_cap' => $bv['CCTR_CR'], ':p_site' => $ctx['site'], ':p_fin' => $ctx['fin'],
        ':p_rem' => trim((string)$bv['REMARKS1']), ':p_by' => $by, ':p_line' => $line['ID'],
    ];
    eppTaskExec(
        "INSERT INTO BCS_MISC_VOUCHER (TRAN_ID, TRAN_DATE, TRAN_TYPE, EFF_DATE, VOUCH_TYPE, SUNDRY_CODE, BILL_NO, BILL_DATE, CURR_CODE,
                                       EXCH_RATE, ACCT_CODE_AP, CCTR_CODE_AP, CR_TERM, DUE_DATE, SITE_CODE, FIN_ENTITY, BILL_AMT, TAX_AMT,
                                       TOT_AMT, CONFIRMED, SUNDRY_TYPE, CONF_DATE, REMARKS, EMP_CODE_APRV, CHG_ON, CHG_BY)
         SELECT :p_id, TO_DATE(:p_date, 'YYYY-MM-DD'), :p_tt, TO_DATE(:p_date, 'YYYY-MM-DD'), 'P', D.EMP_CODE, NULL, NULL, :p_curr,
                " . eppObN(':p_rate') . ", :p_ap, :p_cap, 'CR005', SYSDATE, :p_site, :p_fin, D.AMOUNT, 0, D.AMOUNT, 'Y', 'E', SYSDATE,
                :p_rem, :p_by, SYSDATE, :p_by
           FROM BCS_BULK_VOUCHER_DET D WHERE D.ID = :p_line",
        $b
    );
    $d = [':p_id' => $mv, ':p_acct' => $bv['ACCT_DR'], ':p_cctr' => $bv['CCTR_DR'], ':p_rem' => trim((string)$bv['REMARKS2']),
          ':p_by' => $by, ':p_line' => $line['ID']];
    eppTaskExec(
        "INSERT INTO BCS_MISC_VOUCHER_DET (TRAN_ID, ACCT_CODE, CCTR_CODE, AMOUNT, BILL_AMT, REMARKS, EMP_CODE)
         SELECT :p_id, :p_acct, :p_cctr, D.AMOUNT, D.AMOUNT, :p_rem, :p_by FROM BCS_BULK_VOUCHER_DET D WHERE D.ID = :p_line",
        $d
    );
    eppBvPayable($mv, 'M-VOUC', $bv['ACCT_CR'], $bv['CCTR_CR'], $ctx, $by);
    if ($adv) {
        eppBvPayable($mv, 'M-ADV', $bv['ACCT_DR'], $bv['CCTR_DR'], $ctx, $by);
    }

    // Posting, as the old page: the debit account debited (the employee on it), the credit account credited.
    $type = $adv ? 'E' : null;
    $ok = eppBvGentran($mv, $bv, $ctx, $prd, $line['EMP_CODE'], $type, trim((string)$bv['REMARKS2']), $by, $bv['ACCT_DR'], $bv['CCTR_DR'], 'D', 'Y')
        && eppBvGentran($mv, $bv, $ctx, $prd, $line['EMP_CODE'], $type, trim((string)$bv['REMARKS1']), $by, $bv['ACCT_CR'], $bv['CCTR_CR'], 'C', 'N');
    if (!$ok) {
        throw new DomainException("Unable to post the voucher of " . trim((string)$line['NM']) . ".");
    }
    $u = [':p_v' => $mv, ':p_line' => $line['ID']];
    eppTaskExec("UPDATE BCS_BULK_VOUCHER_DET SET VOUCH_NO = :p_v WHERE ID = :p_line AND VOUCH_NO IS NULL", $u);
    return $mv;
}

/**
 * A voucher's payable (BCS_MISC_PAYABLES 'PP', bill no = the voucher) and its adjustment row ('PJ'),
 * of series M-VOUC (the credit account) or M-ADV (the advance: the debit account), as the old page.
 */
function eppBvPayable(string $mv, string $ser, string $acct, string $cctr, array $ctx, string $by): void
{
    $pp = eppBvTranId($ctx, 'PP');
    $b = [':p_pp' => $pp, ':p_ser' => $ser, ':p_mv' => $mv, ':p_acct' => $acct, ':p_cctr' => $cctr === '' ? null : $cctr,
          ':p_site' => $ctx['site'], ':p_fin' => $ctx['fin']];
    eppTaskExec(
        "INSERT INTO BCS_MISC_PAYABLES (TRAN_ID, TRAN_SER, TRAN_DATE, REF_NO, REF_DATE, BILL_NO, BILL_DATE, CURR_CODE, EXCH_RATE,
                                        SUNDRY_CODE, ACCT_CODE, CCTR_CODE, DUE_DATE, SITE_CODE, FIN_ENTITY, TOT_AMT, ADJ_AMT, STATUS,
                                        STATUS_DATE, CHG_ON, SUNDRY_TYPE, REF_SER_ORG)
         SELECT :p_pp, :p_ser, V.TRAN_DATE, V.TRAN_ID, V.TRAN_DATE, V.TRAN_ID, V.TRAN_DATE, V.CURR_CODE, V.EXCH_RATE, V.SUNDRY_CODE,
                :p_acct, :p_cctr, V.DUE_DATE, :p_site, :p_fin, V.BILL_AMT, 0, 'A', SYSDATE, SYSDATE, V.SUNDRY_TYPE, :p_ser
           FROM BCS_MISC_VOUCHER V WHERE V.TRAN_ID = :p_mv",
        $b
    );
    $pj = eppBvTranId($ctx, 'PJ');
    $a = [':p_pj' => $pj, ':p_ser' => $ser, ':p_pp' => $pp, ':p_mv' => $mv, ':p_site' => $ctx['site'], ':p_by' => $by];
    eppTaskExec(
        "INSERT INTO BCS_MISC_PAYABLES_ADJ (TRAN_ID, REF_SER, REF_NO, TOT_AMT, ADJ_AMT, REF_SER_ADJ, REF_NO_ADJ, NET_AMT, TRAN_ID_PAY,
                                            SITE_CODE, TRAN_DATE, CHG_ON, CHG_BY)
         SELECT :p_pj, :p_ser, :p_pp, V.BILL_AMT, 0, :p_ser, V.TRAN_ID, V.BILL_AMT, V.TRAN_ID, :p_site, V.TRAN_DATE, SYSDATE, :p_by
           FROM BCS_MISC_VOUCHER V WHERE V.TRAN_ID = :p_mv",
        $a
    );
}
