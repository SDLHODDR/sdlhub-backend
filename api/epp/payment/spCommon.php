<?php
/*
 * EPP > Accounts > Payment > Salary Payment (old payment_salary.php, payment_salary_details.php and
 * payment_salary_sv.php): one payment from one of the site's banks to many employees
 * (BCS_MISC_PAYMENT with SUNDRY_TYPE E and no sundry code) of their open payables
 * (BCS_MISC_PAYABLES, sundry type E) in BCS_MISC_PAYMENT_DET, one row per bill with the employee
 * as its party.
 *
 *   New payment: number UTILITY_PROC.GET_TRANID(site, year, 'MP'), TRAN_TYPE BP, STATUS N,
 *   CONFIRMED N, the bank's currency and accounts saved with it, as the old save.
 *   Details: pick employees (or a payroll group), tick their bills and the amount of each; saving
 *   replaces those employees' rows. The rows are kept as the old page (and its authorization)
 *   expects them: what is paid (VOUCH, P-VOUC, ...) INSTR_NO 1 and DRCR_FLAG D, what is recovered
 *   (advances M-ADV, ...) INSTR_NO 0 and DRCR_FLAG C - the other way round from Payment Voucher.
 *   Net amount = bank charges + rounding + paid - recovered.
 *   Send for Authorization: raises "sal_pay" ("SALARY VOUCHER DT: <date>", for anyone whose
 *   profile holds it, as the old page), STATUS T. Authorizing (and the posting) is done in the
 *   old EPP. An authorized payment prints (Print); the cheque, letters and Excel stay in the old
 *   EPP, the Mahapay file is made on Mahapay Upload (mhCommon.php).
 *
 * Changes to the old page:
 *   - an authorized payment can't be changed; one awaiting authorization goes back to New when
 *     changed and its task is closed; the date must be within the EPP year;
 *   - employees show by name (and payroll group), not by code;
 *   - a bill's amount keeps its sign and can't be more than what is left on it (the old page only
 *     warned on the screen); bills dated after the payment aren't offered;
 *   - unticking all of an employee's bills takes the employee off the payment (the old save kept
 *     their old rows); an employee's recoveries can't be more than their pay;
 *   - bank charges need the bank's bank charges account.
 */

require_once __DIR__ . "/mpCommon.php";

const EPP_SP_PROC = 'payment_salary.php';
const EPP_SP_TITLE = 'Salary Payment';
const EPP_SP_TASK = 'sal_pay';
// Bills by series (REF_SER_ORG), as payment_salary_details.php: paid (Cr) and recovered (Dr).
const EPP_SP_PAID = ['VOUCH', 'P-IBCA', 'CRNPAY', 'M-VOUC', 'P-VOUC', 'MDRCRC', 'R-ADV', 'CRNRCP'];
const EPP_SP_RECOVERED = ['DRNPAY', 'P-ADV', 'M-ADV', 'MDRCRD'];
const EPP_SP_MAX_EMPLOYEES = 500;

function eppSpAccess(string $empCode, bool $needEdit = false): string
{
    return eppItemAccess($empCode, EPP_SP_PROC, EPP_SP_TITLE, EPP_SP_TASK, $needEdit);
}

/** An employee's name as the screens show it (no code). */
function eppSpNameSql(string $alias): string
{
    return "TRIM(TRIM({$alias}.EMP_FNAME) || ' ' || TRIM({$alias}.EMP_LNAME))";
}

/** The site's salary payments of the year for the picker: [{value, label}], newest first. */
function eppSpList(array $ctx): array
{
    return array_map(fn($r) => [
        'value' => $r['TRAN_ID'],
        'label' => "{$r['TRAN_ID']} - {$r['DT']}" . (trim((string)$r['REM']) !== '' ? ' (' . trim((string)$r['REM']) . ')' : ''),
    ], multiRec(
        "SELECT TRIM(TRAN_ID) AS TRAN_ID, TO_CHAR(TRAN_DATE, 'DD-MM-YYYY') AS DT, REMARKS AS REM
           FROM BCS_MISC_PAYMENT
          WHERE SITE_CODE = :p_site AND TRAN_DATE BETWEEN TO_DATE(:p_from, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD')
            AND SUNDRY_TYPE = 'E' AND SUNDRY_CODE IS NULL AND NVL(STATUS, 'N') <> 'X'
          ORDER BY TRAN_ID DESC",
        [':p_site' => $ctx['site'], ':p_from' => $ctx['yearStart'], ':p_to' => $ctx['yearEnd']]
    ) ?: []);
}

/** A salary payment of the site (eppMpRow's columns), or null (also for any other payment). */
function eppSpRow(string $tranId, string $site): ?array
{
    $sp = eppMpRow($tranId, $site);
    return $sp && $sp['TYPE'] === 'E' && (string)$sp['CODE'] === '' ? $sp : null;
}

function eppSpEditable(array $sp, array $ctx): bool
{
    return in_array($sp['STATE'], ['N', 'T'], true) && $sp['TRAN_DATE'] >= $ctx['yearStart'] && $sp['TRAN_DATE'] <= $ctx['yearEnd'];
}

/** Stops unless the payment may be changed (404 / 409 with the reason). */
function eppSpMustEdit(?array $sp, array $ctx): array
{
    if (!$sp) {
        apiResponse(false, "This salary payment isn't there any more. Please reload the page.", null, 404);
    }
    if (!in_array($sp['STATE'], ['N', 'T'], true)) {
        apiResponse(false, "Salary payment {$sp['TRAN_ID']} is " . strtolower(eppMpStatusText($sp['STATE'])) . " and can't be changed.", null, 409);
    }
    if (!eppSpEditable($sp, $ctx)) {
        apiResponse(false, "Salary payment {$sp['TRAN_ID']} is dated in another year. Please choose that year to change it.", null, 409);
    }
    return $sp;
}

/**
 * After a change: sets the net amount (bank charges + rounding + paid - recovered) and takes the
 * payment back to New, only while it is New or awaiting authorization (else rolls back, 409).
 * A payment that was awaiting authorization has its task closed. Doesn't commit.
 */
function eppSpChanged(array $sp, string $empCode): void
{
    $sum = "NVL(P.BANK_CHARGES, 0) + NVL(P.RND_AMT, 0)
            + NVL((SELECT SUM(DECODE(D.INSTR_NO, 1, D.PAY_AMT, 0, -D.PAY_AMT, 0)) FROM BCS_MISC_PAYMENT_DET D WHERE D.TRAN_ID = P.TRAN_ID), 0)";
    $b = [':p_id' => $sp['TRAN_ID']];
    $done = eppTaskExec(
        "UPDATE BCS_MISC_PAYMENT P SET NET_AMT = {$sum}, NET_AMT_BC = {$sum}, STATUS = 'N', CONFIRMED = 'N'
          WHERE P.TRAN_ID = :p_id AND NVL(P.CONFIRMED, 'N') <> 'Y' AND NVL(P.STATUS, 'N') IN ('N', 'T')",
        $b
    );
    if ($done !== 1) {
        eppTsRollback();
        apiResponse(false, "Salary payment {$sp['TRAN_ID']} was just authorized or changed by someone else. Please reload the page.", null, 409);
    }
    if ($sp['STATE'] === 'T') {
        eppTaskWithdraw(EPP_SP_TASK, $sp['TRAN_ID'], 'Payment changed after it was sent', $empCode);
    }
}

/** The payment's rows: [{id, emp, name, ser, bill, date, tot, amount, recovered}], by employee name. */
function eppSpLines(array $sp): array
{
    return array_map(fn($r) => [
        'id' => $r['ID'], 'emp' => (string)$r['EMP'], 'name' => trim((string)$r['NM']) ?: 'Employee not found', 'ser' => (string)$r['SER'],
        'bill' => trim((string)$r['BILL']) ?: (string)$r['VNO'], 'date' => (string)$r['DT'], 'tot' => $r['TOT'], 'amount' => $r['AMT'],
        'recovered' => (string)$r['INSTR'] === '0',
    ], multiRec(
        "SELECT TO_CHAR(D.ID) AS ID, TRIM(D.SUNDRY_CODE) AS EMP, " . eppSpNameSql('E') . " AS NM, TRIM(NVL(D.REF_SER_ORG, D.TRAN_SER)) AS SER,
                TRIM(D.VOUCH_NO) AS VNO, NVL(X.BILL_NO, X.REF_NO) AS BILL, TO_CHAR(NVL(X.BILL_DATE, X.REF_DATE), 'DD-MM-YYYY') AS DT,
                " . eppObAmtSql('NVL(X.TOT_AMT, D.NET_AMT)') . " AS TOT, " . eppObAmtSql('D.PAY_AMT') . " AS AMT, D.INSTR_NO AS INSTR
           FROM BCS_MISC_PAYMENT_DET D
           LEFT JOIN BCS_MISC_PAYABLES X ON X.TRAN_ID = D.VOUCH_NO
           LEFT JOIN BCS_EMPLOYEE E ON E.EMP_CODE = D.SUNDRY_CODE
          WHERE D.TRAN_ID = :p_id
          ORDER BY " . eppSpNameSql('E') . ", D.SUNDRY_CODE, D.INSTR_NO DESC, D.ID",
        [':p_id' => $sp['TRAN_ID']]
    ) ?: []);
}

/** Payroll groups of the site's active employees (old PROC_GROUP list): [{value, label}]. */
function eppSpGroups(array $ctx): array
{
    return array_map(fn($r) => ['value' => $r['V'], 'label' => trim((string)$r['D']) !== '' ? "{$r['V']} - " . trim((string)$r['D']) : $r['V']], multiRec(
        "SELECT DISTINCT TRIM(E.PROC_GROUP) AS V, G.PGRP_DESC AS D
           FROM BCS_EMPLOYEE E JOIN BCS_PAYROLL_GROUPS G ON G.PGRP_CODE = E.PROC_GROUP
          WHERE E.PAY_SITE = :p_site AND E.STATUS = 'A'
          ORDER BY 1",
        [':p_site' => $ctx['site']]
    ) ?: []);
}

/**
 * Employees paid at the site with open bills there, not yet on this payment (the old Employee
 * list): [{value (code, not shown), label (name · group)}]; $group: only its active employees.
 */
function eppSpEmployees(array $sp, array $ctx, string $group = ''): array
{
    $b = [':p_site' => $ctx['site'], ':p_tran' => $sp['TRAN_ID']];
    $byGroup = '';
    if ($group !== '') {
        $byGroup = " AND E.PROC_GROUP = :p_grp AND E.STATUS = 'A'";
        $b[':p_grp'] = $group;
    }
    $all = eppMpIn(array_merge(EPP_SP_PAID, EPP_SP_RECOVERED));
    return array_map(fn($r) => [
        'value' => $r['V'], 'label' => (trim((string)$r['NM']) ?: 'No name') . (trim((string)$r['GD']) !== '' ? ' · ' . trim((string)$r['GD']) : ''),
    ], multiRec(
        "SELECT TRIM(E.EMP_CODE) AS V, " . eppSpNameSql('E') . " AS NM, G.PGRP_DESC AS GD
           FROM BCS_EMPLOYEE E
           LEFT JOIN BCS_PAYROLL_GROUPS G ON G.PGRP_CODE = E.PROC_GROUP
          WHERE E.SITE_CODE_PAYMENT = :p_site{$byGroup}
            AND EXISTS (SELECT 1 FROM BCS_MISC_PAYABLES X
                         WHERE X.SITE_CODE = :p_site AND X.SUNDRY_TYPE = 'E' AND X.SUNDRY_CODE = E.EMP_CODE
                           AND X.TOT_AMT <> NVL(X.ADJ_AMT, 0) AND X.REF_SER_ORG IN ({$all}))
            AND NOT EXISTS (SELECT 1 FROM BCS_MISC_PAYMENT_DET D WHERE D.TRAN_ID = :p_tran AND D.SUNDRY_CODE = E.EMP_CODE)
          ORDER BY 2, 1",
        $b
    ) ?: []);
}

/** Employee codes picked (or of the group), checked: [codes] (at most EPP_SP_MAX_EMPLOYEES). Errors in $errors['employees']. */
function eppSpPickedEmployees(array &$errors, array $sp, array $ctx, $codes, string $group): array
{
    $codes = array_values(array_unique(array_filter(array_map(fn($c) => eppItemText($c), is_array($codes) ? $codes : []))));
    if (!$codes && $group !== '') {
        $codes = array_column(eppSpEmployees($sp, $ctx, $group), 'value');
        if (!$codes) {
            $errors['employees'] = "No employee of this group has open bills at {$ctx['site']} (or they are all on this payment).";
        }
    } elseif (!$codes) {
        $errors['employees'] = "Please pick the employees, or a payroll group.";
    }
    if (count($codes) > EPP_SP_MAX_EMPLOYEES) {
        $errors['employees'] = "Please pick at most " . EPP_SP_MAX_EMPLOYEES . " employees at a time.";
    }
    return $codes;
}

/**
 * The employees' bills the payment can pay (the old details popup): their open bills of the
 * series above at the site dated up to the payment date, and those already on this payment; not
 * those on another payment not yet authorized (matched by bill and either series column, as the
 * pages store either). [{emp, name, items: [{id, ser, bill, date, tot, adjusted, left, amount
 * ("" when not on it), recovered}]}], by name.
 *
 * Indexes used: BCS_MISC_PAYABLES (SITE_CODE, SUNDRY_TYPE, SUNDRY_CODE), BCS_MISC_PAYMENT_DET
 * (TRAN_SER, VOUCH_NO) and (TRAN_ID).
 */
function eppSpOpenItems(array $sp, array $ctx, array $codes): array
{
    if (!$codes) {
        return [];
    }
    $b = [':p_site' => $ctx['site'], ':p_tran' => $sp['TRAN_ID'], ':p_date' => $sp['TRAN_DATE']];
    $in = [];
    foreach (array_values($codes) as $i => $c) {
        $in[] = ":p_e{$i}";
        $b[":p_e{$i}"] = $c;
    }
    $all = eppMpIn(array_merge(EPP_SP_PAID, EPP_SP_RECOVERED));
    $rec = eppMpIn(EPP_SP_RECOVERED);
    $rows = multiRec(
        "SELECT TRIM(X.SUNDRY_CODE) AS EMP, " . eppSpNameSql('E') . " AS NM, TRIM(X.TRAN_ID) AS ID, TRIM(X.REF_SER_ORG) AS SER,
                TRIM(NVL(X.BILL_NO, X.REF_NO)) AS BILL, TO_CHAR(NVL(X.BILL_DATE, X.REF_DATE), 'DD-MM-YYYY') AS DT,
                " . eppObAmtSql('X.TOT_AMT') . " AS TOT, " . eppObAmtSql('X.ADJ_AMT') . " AS ADJ,
                CASE WHEN M.AMT IS NULL THEN NULL ELSE " . eppObAmtSql('M.AMT') . " END AS MINE,
                CASE WHEN X.REF_SER_ORG IN ({$rec}) THEN 1 ELSE 0 END AS REC
           FROM BCS_MISC_PAYABLES X
           LEFT JOIN (SELECT VOUCH_NO, SUM(PAY_AMT) AS AMT FROM BCS_MISC_PAYMENT_DET WHERE TRAN_ID = :p_tran GROUP BY VOUCH_NO) M
                  ON M.VOUCH_NO = X.TRAN_ID
           LEFT JOIN BCS_EMPLOYEE E ON E.EMP_CODE = X.SUNDRY_CODE
          WHERE X.SITE_CODE = :p_site AND X.SUNDRY_TYPE = 'E' AND X.SUNDRY_CODE IN (" . implode(', ', $in) . ")
            AND X.REF_SER_ORG IN ({$all})
            AND ((X.TOT_AMT <> NVL(X.ADJ_AMT, 0) AND X.TRAN_DATE <= TO_DATE(:p_date, 'YYYY-MM-DD')) OR M.VOUCH_NO IS NOT NULL)
            AND NOT EXISTS (SELECT 1 FROM BCS_MISC_PAYMENT_DET H JOIN BCS_MISC_PAYMENT R ON R.TRAN_ID = H.TRAN_ID
                             WHERE H.TRAN_SER IN (X.TRAN_SER, X.REF_SER_ORG) AND H.VOUCH_NO = X.TRAN_ID
                               AND R.TRAN_ID <> :p_tran AND R.CONFIRMED <> 'Y')
          ORDER BY 2, 1, REC, X.REF_SER_ORG, X.TRAN_ID",
        $b
    ) ?: [];
    $out = [];
    foreach ($rows as $r) {
        $emp = (string)$r['EMP'];
        if (!isset($out[$emp])) {
            $out[$emp] = ['emp' => $emp, 'name' => trim((string)$r['NM']) ?: 'No name', 'items' => []];
        }
        $out[$emp]['items'][] = [
            'id' => $r['ID'], 'ser' => (string)$r['SER'], 'bill' => (string)$r['BILL'], 'date' => (string)$r['DT'], 'tot' => $r['TOT'],
            'adjusted' => $r['ADJ'], 'left' => substr(eppObSub($r['TOT'], $r['ADJ']), 0, -1),
            'amount' => $r['MINE'] === null || $r['MINE'] === '' ? '' : (string)$r['MINE'], 'recovered' => (string)$r['REC'] === '1',
        ];
    }
    return array_values($out);
}

/** A salary payment as the page shows it; null when it isn't one of the site's. */
function eppSpView(string $tranId, array $ctx, string $access): ?array
{
    $sp = eppSpRow($tranId, $ctx['site']);
    if (!$sp) {
        return null;
    }
    $lines = eppSpLines($sp);
    $paid = '0.000';
    $rec = '0.000';
    $emps = [];
    foreach ($lines as $l) {
        $emps[$l['emp']] = true;
        if ($l['recovered']) {
            $rec = eppObSub($rec, '-' . $l['amount']);
        } else {
            $paid = eppObSub($paid, '-' . $l['amount']);
        }
    }
    $editable = $access === 'edit' && eppSpEditable($sp, $ctx);
    $bank = eppPayBank((string)$sp['BANK']);
    $t = fn($k) => trim((string)($sp[$k] ?? ''));
    return [
        'id' => $sp['TRAN_ID'], 'date' => $sp['TRAN_DATE'], 'payMode' => (string)$sp['PAY_MODE'], 'chqName' => $t('CHQ_NAME'),
        'refNo' => $t('REF_NO'), 'bank' => (string)$sp['BANK'], 'bankName' => $t('BANK_NAME'), 'anal' => (string)$sp['ANAL'],
        'bankCharges' => $sp['BANK_CHARGES'], 'rndAmt' => $sp['RND_AMT'], 'remarks' => $t('REMARKS'),
        'bankBal' => $bank ? $bank['balName'] : '', 'bankBalCctr' => $bank ? $bank['balCctrName'] : '',
        'bankBc' => $bank ? $bank['bcName'] : '', 'bankBcCctr' => $bank ? $bank['bcCctrName'] : '',
        'net' => $sp['NET'], 'paid' => substr($paid, 0, -1), 'recovered' => substr($rec, 0, -1), 'employees' => count($emps),
        'status' => $sp['STATE'], 'statusText' => eppMpStatusText($sp['STATE']), 'confirmed' => $sp['STATE'] === 'Y',
        'confDate' => (string)$sp['CONF_DATE'], 'editable' => $editable,
        'canSend' => $editable && $sp['STATE'] === 'N' && $lines && (float)$sp['NET'] > 0,
        'lines' => $lines,
    ];
}

/** The page's data: {context, access, payments, payModes, banks, analyses, groups[, payment]}. */
function eppSpPage(array $ctx, string $access, string $tranId = ''): array
{
    $view = $tranId !== '' ? eppSpView($tranId, $ctx, $access) : null;
    $out = [
        'context' => eppVchContextOut($ctx), 'access' => $access, 'payments' => eppSpList($ctx),
        'payModes' => eppPayModes(array_filter([$view['payMode'] ?? ''])), 'banks' => eppPayBanks($ctx, array_filter([$view['bank'] ?? ''])),
        'analyses' => eppTsActiveOrKept("SELECT TRIM(ANAL_CODE) AS V, DESCR AS D, STATUS FROM BCS_ANALYSIS", "STATUS = 'A'", "TRIM(ANAL_CODE)",
            array_filter([$view['anal'] ?? ''])),
        'groups' => $view && $view['editable'] ? eppSpGroups($ctx) : [],
    ];
    if ($tranId !== '') {
        $out['payment'] = $view;
    }
    return $out;
}
