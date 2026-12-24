<?php
/*
 * Voucher > SFM Expense Voucher (old sfm_exp_voucher.php) and SFM Incentive Voucher (old
 * sfm_incentive_voucher.php; both saved by sfm_exp_voucher_sv.php). The amounts come from the SFM
 * system (EPP_SFM_URL, the old pages' https://teamsdl.in salary_exp_sv.php).
 *
 * SFM Expense (BCS_SFM_EXPENSE, one row per employee + month + division):
 *   Get Data      fetches the month's expenses of a division (getExpenseEPP) and saves them.
 *   Create Voucher  for each employee ticked: a Miscellaneous Voucher (GET_TRANID 'MV', party the
 *                 employee E, bill no = the SFM id, AP account = the employee's ACCT_CODE_EXP_CR,
 *                 one line on ACCT_CODE_EXP) authorized at once, as the old page: its payable
 *                 (BCS_MISC_PAYABLES 'PP' + BCS_MISC_PAYABLES_ADJ 'PJ') and its posting
 *                 (bcs_gentran.manual_gentran: the line debited, the employee credited). The voucher
 *                 numbers are then sent to SFM (updateVouchNo).
 *   Reject        removes the employees ticked (no voucher yet) and tells SFM (rejectVouchNo).
 *
 * SFM Incentive (BCS_SFM_INCENTIVE, one row per employee + date + division), as the old page
 * offers it (Salary Allowance; its hidden Create Voucher mode isn't used since 2023):
 *   Get Data      fetches the date's incentives of a division (getIncentiveEPP) and saves them.
 *   Create Allowance  for each employee ticked: a payroll allowance of the month
 *                 (BCS_EMP_MONTH_AD, AD_CODE ITDQ, the month's first to last day); the row's
 *                 VOUCH_NO becomes ITDQ.
 *   Reject        removes the employees ticked and tells SFM (rejectIncentiveVouchNo).
 *
 * Changes to the old pages:
 *   - the database is saved first and SFM told afterwards; when SFM can't be reached the screen
 *     says so, and "Send to SFM again" repeats it (the old page didn't notice);
 *   - Get Data doesn't change an employee who already has a voucher / allowance (the old page
 *     changed the amount of a voucher already made), and leaves out employees unknown to EPP;
 *   - an employee is ticked for a voucher only with both accounts and an amount above 0; the date
 *     must be within the EPP year; one already given the month's allowance is refused (the old
 *     page failed on the database key);
 *   - the voucher's cost centres stay empty, as the old page saved them.
 *   Authorizing vouchers of the "expense_vouch" / "incentive_vouch" tasks stays in the old EPP.
 */

require_once __DIR__ . "/voucherCommon.php";

const EPP_SFE_PROC = 'sfm_exp_voucher.php';
const EPP_SFE_NAME = 'SFM Expense Voucher';
const EPP_SFE_TASK = 'expense_vouch';
const EPP_SFI_PROC = 'sfm_incentive_voucher.php';
const EPP_SFI_NAME = 'SFM Incentive Voucher';
const EPP_SFI_TASK = 'incentive_vouch';
const EPP_SFI_AD_CODE = 'ITDQ';
const EPP_SFM_REF = 'M-VOUC';
const EPP_SFM_MAX_ROWS = 2000;

/* SFM's divisions per company (their ids are SFM's, as the old pages listed them). */
const EPP_SFM_DIVISIONS = [
    'SDL' => [1 => 'Vikram', 2 => 'Vikrant', 3 => 'SDL_India', 4 => 'SDL_Srilanka', 7 => 'SDL_Nepal', 8 => 'Vistaar',
              9 => 'SDLIndia_VR', 10 => 'SDLIndia_VT', 11 => 'Vismay', 12 => 'SDLIndia_VTVI', 19 => 'SDLIndia_AS'],
    'SHL' => [5 => 'SHL_India', 6 => 'SHL_Srilanka', 13 => 'SHL_Nepal'],
];

function eppSfeAccess(string $empCode, bool $needEdit = false): string
{
    return eppItemAccess($empCode, EPP_SFE_PROC, EPP_SFE_NAME, EPP_SFE_TASK, $needEdit);
}

function eppSfiAccess(string $empCode, bool $needEdit = false): string
{
    return eppItemAccess($empCode, EPP_SFI_PROC, EPP_SFI_NAME, EPP_SFI_TASK, $needEdit);
}

/** The company's divisions: [{value, label}]. */
function eppSfmDivisions(array $ctx): array
{
    $out = [];
    foreach (EPP_SFM_DIVISIONS[strtoupper((string)$ctx['fin'])] ?? [] as $id => $name) {
        $out[] = ['value' => (string)$id, 'label' => $name];
    }
    return $out;
}

/** The division picked (its id) or '' with an error. */
function eppSfmDivision(array &$errors, $value, array $ctx): string
{
    $id = trim((string)$value);
    if ($id === '') {
        $errors['div'] = "Please select the division.";
    } elseif (!eppTsIn($id, eppSfmDivisions($ctx))) {
        $errors['div'] = "Please select a division of {$ctx['fin']}.";
    }
    return $id;
}

function eppSfmDivisionName(string $id, array $ctx): string
{
    return EPP_SFM_DIVISIONS[strtoupper((string)$ctx['fin'])][(int)$id] ?? $id;
}

/** The months of the EPP year: [{value: YYYYMM, label: "Dec 2026"}], latest first. */
function eppSfmPeriods(array $ctx): array
{
    return array_map(fn($r) => ['value' => $r['CODE'], 'label' => $r['LBL']], multiRec(
        "SELECT TRIM(CODE) AS CODE, TO_CHAR(FR_DATE, 'Mon YYYY', 'NLS_DATE_LANGUAGE=ENGLISH') AS LBL
           FROM BCS_PERIOD WHERE ACCT_PRD = :p_year AND TRIM(CODE) <> 'zzzzzz' ORDER BY CODE DESC",
        [':p_year' => $ctx['year']]
    ) ?: []);
}

/** Whether the SFM system is set up on this server. */
function eppSfmEnabled(): bool
{
    return trim((string)($_ENV['EPP_SFM_URL'] ?? '')) !== '';
}

/** Stops when the SFM system isn't set up here (before anything is changed). */
function eppSfmNeedLink(): void
{
    if (!eppSfmEnabled()) {
        apiResponse(false, "This server isn't linked to the SFM system (EPP_SFM_URL). Please use the old EPP, or ask IT to set it up.", null, 503);
    }
    if (!function_exists('curl_init')) {
        apiResponse(false, "The server can't call the SFM system (PHP curl is missing).", null, 500);
    }
}

/**
 * Calls SFM's salary_exp_sv.php with the query given; the body as text, or null when it couldn't
 * be reached (logged).
 */
function eppSfmCall(array $query): ?string
{
    $base = rtrim(trim((string)($_ENV['EPP_SFM_URL'] ?? '')), '/');
    if ($base === '' || !function_exists('curl_init')) {
        return null;
    }
    $ch = curl_init($base . '/salary_exp_sv.php?' . http_build_query(['directurl' => 'true'] + $query));
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 15, CURLOPT_TIMEOUT => 120]);
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($body === false || $code < 200 || $code >= 300) {
        error_log("eppSfmCall " . implode(',', array_keys($query)) . ": HTTP {$code} {$err}");
        return null;
    }
    return (string)$body;
}

/** SFM's rows for Get Data: [{EMP_CODE, amount, ID}], or stops when SFM can't be read. */
function eppSfmFetch(array $query, string $amountKey): array
{
    $body = eppSfmCall($query);
    $rows = $body === null ? null : json_decode($body, true);
    if ($body !== null && trim($body) === '') {
        $rows = []; // nothing for the month / date
    }
    if (!is_array($rows)) {
        apiResponse(false, "Unable to get the data from the SFM system. Please try again later.", null, 502);
    }
    $out = [];
    foreach ($rows as $r) {
        $emp = is_array($r) ? strtoupper(trim((string)($r['EMP_CODE'] ?? ''))) : '';
        $amt = is_array($r) ? trim((string)($r[$amountKey] ?? '')) : '';
        $id = is_array($r) ? trim((string)($r['ID'] ?? '')) : '';
        if ($emp === '' || strlen($emp) > 6 || !is_numeric($amt) || ($id !== '' && !ctype_digit($id))) {
            continue;
        }
        $out[$emp] = ['emp' => $emp, 'amount' => (string)round((float)$amt, 2), 'sfmId' => $id];
    }
    return array_values($out);
}

/** The ids ticked: unique positive integers (at most EPP_SFM_MAX_ROWS), or stops. */
function eppSfmIds($value): array
{
    $ids = [];
    foreach (is_array($value) ? $value : [] as $v) {
        $v = trim((string)$v);
        if (ctype_digit($v) && $v !== '0') {
            $ids[$v] = $v;
        }
    }
    if (!$ids) {
        apiResponse(false, "Please tick the employees first.", null, 400, ['rows' => "Please tick the employees first."]);
    }
    if (count($ids) > EPP_SFM_MAX_ROWS) {
        apiResponse(false, "Too many employees ticked.", null, 400);
    }
    return array_values($ids);
}

/** ":p_i0, :p_i1, ..." with their binds added to $binds. */
function eppSfmInList(array $ids, array &$binds): string
{
    $names = [];
    foreach (array_values($ids) as $i => $id) {
        $binds[":p_i{$i}"] = $id;
        $names[] = ":p_i{$i}";
    }
    return implode(', ', $names);
}

function eppSfmEmpName(string $a): string
{
    return "TRIM(REGEXP_REPLACE({$a}.EMP_FNAME || ' ' || {$a}.EMP_MNAME || ' ' || {$a}.EMP_LNAME, ' +', ' '))";
}

/* ---------------------------------------------------------------- SFM Expense */

/** A month's expenses of a division as the page lists them (vouchers made last). */
function eppSfeRows(string $prd, string $div): array
{
    return array_map(fn($r) => [
        'id' => $r['ID'], 'name' => trim((string)$r['NM']), 'acctDr' => (string)$r['DR'], 'acctDrName' => trim((string)$r['DR_NAME']),
        'acctCr' => (string)$r['CR'], 'acctCrName' => trim((string)$r['CR_NAME']), 'amount' => $r['AMT'], 'vouchNo' => (string)$r['VNO'],
        'ready' => (string)$r['VNO'] === '' && (string)$r['DR'] !== '' && (string)$r['CR'] !== '' && (float)$r['AMT'] > 0,
    ], multiRec(
        "SELECT TO_CHAR(X.ID) AS ID, " . eppSfmEmpName('E') . " AS NM, TRIM(E.ACCT_CODE_EXP) AS DR, AD.DESCR AS DR_NAME,
                TRIM(E.ACCT_CODE_EXP_CR) AS CR, AC.DESCR AS CR_NAME, " . eppObAmtSql('X.EXP_AMT') . " AS AMT, TRIM(X.VOUCH_NO) AS VNO
           FROM BCS_SFM_EXPENSE X
           JOIN BCS_EMPLOYEE E ON E.EMP_CODE = X.EMP_CODE
           LEFT JOIN BCS_ACCOUNTS AD ON TRIM(AD.ACCT_CODE) = TRIM(E.ACCT_CODE_EXP)
           LEFT JOIN BCS_ACCOUNTS AC ON TRIM(AC.ACCT_CODE) = TRIM(E.ACCT_CODE_EXP_CR)
          WHERE X.PRD_CODE = :p_prd AND X.DIVSN_ID = :p_div
          ORDER BY CASE WHEN X.VOUCH_NO IS NULL THEN 0 ELSE 1 END, NM, X.ID",
        [':p_prd' => $prd, ':p_div' => $div]
    ) ?: []);
}

/** The month picked (YYYYMM of the EPP year) or '' with an error. */
function eppSfePeriod(array &$errors, $value, array $ctx): string
{
    $prd = trim((string)$value);
    if ($prd === '') {
        $errors['prd'] = "Please select the month.";
    } elseif (!eppTsIn($prd, eppSfmPeriods($ctx))) {
        $errors['prd'] = "Please select a month of the year {$ctx['year']}.";
    }
    return $prd;
}

/** The list for a month + division: {prd, div, rows, sfm}. */
function eppSfeList(string $prd, string $div): array
{
    return ['prd' => $prd, 'div' => $div, 'rows' => eppSfeRows($prd, $div), 'sfm' => eppSfmEnabled()];
}

/** Sends the vouchers of these rows to SFM (updateVouchNo); whether it went. */
function eppSfeTellSfm(string $prd, string $div, ?array $ids = null): bool
{
    $b = [':p_prd' => $prd, ':p_div' => $div];
    $in = $ids ? " AND ID IN (" . eppSfmInList($ids, $b) . ")" : '';
    $rows = multiRec(
        "SELECT SFM_EXP_ID, TRIM(VOUCH_NO) AS VNO FROM BCS_SFM_EXPENSE
          WHERE PRD_CODE = :p_prd AND DIVSN_ID = :p_div AND VOUCH_NO IS NOT NULL AND SFM_EXP_ID IS NOT NULL{$in}",
        $b
    ) ?: [];
    if (!$rows) {
        return true;
    }
    $data = array_map(fn($r) => ['SFM_EXP_ID' => (string)$r['SFM_EXP_ID'], 'VOUCH_NO' => (string)$r['VNO']], $rows);
    return eppSfmCall(['updateVouchNo' => 'true', 'EXPDATA' => json_encode($data)]) !== null;
}

/** The period code (BCS_PERIOD) of a date. */
function eppSfmPeriodOf(string $dateIso): string
{
    return trim((string)(multiRec(
        "SELECT TRIM(CODE) AS CODE FROM BCS_PERIOD WHERE TO_DATE(:p_d, 'YYYY-MM-DD') BETWEEN FR_DATE AND TO_DATE AND TRIM(CODE) <> 'zzzzzz'",
        [':p_d' => $dateIso]
    )[0]['CODE'] ?? ''));
}

/** A new number of a series (UTILITY_PROC.GET_TRANID), or throws. */
function eppSfmTranId(array $ctx, string $series): string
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

/**
 * One bcs_gentran.manual_gentran posting of a misc. voucher (its amount: the voucher's BILL_AMT, which
 * is its one line's amount); false when it fails.
 */
function eppSfmGentran(string $tranId, string $dateIso, array $ctx, string $prdCode, string $sundCode, string $sundType,
                       string $remark, string $user, string $acct, string $dc, string $cont): bool
{
    $res = eppVchPlsql(
        "DECLARE l_trc VARCHAR2(20); l_res NUMBER; l_amt NUMBER;
         BEGIN
             SELECT ABS(BILL_AMT) INTO l_amt FROM BCS_MISC_VOUCHER WHERE TRAN_ID = :p_id;
             bcs_gentran.manual_gentran(:p_ref, :p_id, TO_DATE(:p_date, 'YYYY-MM-DD'), :p_site, NULL, :p_year, :p_prd,
                                        :p_scode, :p_stype, :p_curr, NULL, :p_rem, :p_user, :p_acct, NULL,
                                        l_amt, :p_dc, :p_cont, l_trc, l_res);
             :o_res := TO_CHAR(l_res);
         END;",
        [
            ':p_ref' => EPP_SFM_REF, ':p_id' => $tranId, ':p_date' => $dateIso, ':p_site' => $ctx['site'], ':p_year' => $ctx['year'],
            ':p_prd' => $prdCode === '' ? null : $prdCode, ':p_scode' => $sundCode === '' ? null : $sundCode,
            ':p_stype' => $sundType === '' ? null : $sundType, ':p_curr' => $ctx['curr'], ':p_rem' => $remark === '' ? null : mb_substr($remark, 0, 100),
            ':p_user' => $user, ':p_acct' => $acct, ':p_dc' => $dc, ':p_cont' => $cont,
        ],
        [':o_res']
    );
    return trim((string)$res[':o_res']) !== '-1';
}

/**
 * Makes one employee's SFM expense voucher, authorized and posted (old createVoucher): the row
 * (locked, no voucher yet). Returns the voucher number; throws when the posting fails.
 */
function eppSfeMakeVoucher(array $row, string $dateIso, string $prd, string $prdCode, string $divName, array $ctx, string $by): string
{
    $mv = eppSfmTranId($ctx, 'MV');
    $b = [
        ':p_id' => $mv, ':p_date' => $dateIso, ':p_curr' => $ctx['curr'], ':p_rate' => $ctx['rate'], ':p_site' => $ctx['site'],
        ':p_fin' => $ctx['fin'], ':p_rem' => $divName, ':p_by' => $by, ':p_row' => $row['ID'],
    ];
    eppTaskExec(
        "INSERT INTO BCS_MISC_VOUCHER (TRAN_ID, TRAN_DATE, TRAN_TYPE, EFF_DATE, VOUCH_TYPE, SUNDRY_CODE, BILL_NO, BILL_DATE, CURR_CODE,
                                       EXCH_RATE, ACCT_CODE_AP, CCTR_CODE_AP, AUTO_PAY, ADV_AMT, DUE_DATE, SITE_CODE, FIN_ENTITY,
                                       BILL_AMT, TAX_AMT, TOT_AMT, CONFIRMED, CONF_DATE, SUNDRY_TYPE, REMARKS, EMP_CODE_APRV, EMP_CODE,
                                       CHG_ON, CHG_BY)
         SELECT :p_id, TO_DATE(:p_date, 'YYYY-MM-DD'), 'MV', TO_DATE(:p_date, 'YYYY-MM-DD'), 'P', X.EMP_CODE, X.SFM_EXP_ID,
                TO_DATE(:p_date, 'YYYY-MM-DD'), :p_curr, " . eppObN(':p_rate') . ", E.ACCT_CODE_EXP_CR, NULL, 'Y', 0, SYSDATE, :p_site,
                :p_fin, X.EXP_AMT, 0, X.EXP_AMT, 'Y', SYSDATE, 'E', :p_rem, :p_by, X.EMP_CODE, SYSDATE, :p_by
           FROM BCS_SFM_EXPENSE X JOIN BCS_EMPLOYEE E ON E.EMP_CODE = X.EMP_CODE
          WHERE X.ID = :p_row",
        $b
    );
    $d = [':p_id' => $mv, ':p_rem' => 'SFM EXPENSE FOR PERIOD' . $prd, ':p_row' => $row['ID']];
    eppTaskExec(
        "INSERT INTO BCS_MISC_VOUCHER_DET (TRAN_ID, ACCT_CODE, CCTR_CODE, AMOUNT, EMP_CODE, TAX_AMT, REMARKS, BILL_AMT)
         SELECT :p_id, E.ACCT_CODE_EXP, NULL, X.EXP_AMT, X.EMP_CODE, 0, :p_rem, X.EXP_AMT
           FROM BCS_SFM_EXPENSE X JOIN BCS_EMPLOYEE E ON E.EMP_CODE = X.EMP_CODE
          WHERE X.ID = :p_row",
        $d
    );
    eppSfmPayable($mv, $ctx, $by);

    // Posting: the line debited, the employee credited (as the old page).
    $ok = eppSfmGentran($mv, $dateIso, $ctx, $prdCode, '', '', 'SFM EXPENSE FOR PERIOD' . $prd, $by, $row['DR'], 'D', 'Y')
        && eppSfmGentran($mv, $dateIso, $ctx, $prdCode, $row['EMP_CODE'], 'E', $divName, $by, $row['CR'], 'C', 'N');
    if (!$ok) {
        throw new DomainException("Unable to post the voucher of {$row['NM']}.");
    }
    $u = [':p_v' => $mv, ':p_row' => $row['ID']];
    eppTaskExec("UPDATE BCS_SFM_EXPENSE SET VOUCH_NO = :p_v WHERE ID = :p_row AND VOUCH_NO IS NULL", $u);
    return $mv;
}

/** The authorized misc. voucher's payable (BCS_MISC_PAYABLES 'PP') and its adjustment row ('PJ'), as the old page. */
function eppSfmPayable(string $mv, array $ctx, string $by): void
{
    $pp = eppSfmTranId($ctx, 'PP');
    $b = [':p_pp' => $pp, ':p_mv' => $mv, ':p_site' => $ctx['site'], ':p_fin' => $ctx['fin']];
    eppTaskExec(
        "INSERT INTO BCS_MISC_PAYABLES (TRAN_ID, TRAN_SER, TRAN_DATE, REF_NO, REF_DATE, BILL_NO, BILL_DATE, CURR_CODE, EXCH_RATE,
                                        SUNDRY_CODE, ACCT_CODE, CCTR_CODE, DUE_DATE, SITE_CODE, FIN_ENTITY, TOT_AMT, ADJ_AMT, STATUS,
                                        STATUS_DATE, SUNDRY_TYPE, REF_SER_ORG)
         SELECT :p_pp, 'M-VOUC', V.TRAN_DATE, V.TRAN_ID, V.TRAN_DATE, V.BILL_NO, V.BILL_DATE, V.CURR_CODE, V.EXCH_RATE, V.SUNDRY_CODE,
                V.ACCT_CODE_AP, V.CCTR_CODE_AP, V.DUE_DATE, :p_site, :p_fin, V.BILL_AMT, 0, 'A', SYSDATE, V.SUNDRY_TYPE, 'M-VOUC'
           FROM BCS_MISC_VOUCHER V WHERE V.TRAN_ID = :p_mv",
        $b
    );
    $pj = eppSfmTranId($ctx, 'PJ');
    $a = [':p_pj' => $pj, ':p_pp' => $pp, ':p_mv' => $mv, ':p_site' => $ctx['site'], ':p_by' => $by];
    eppTaskExec(
        "INSERT INTO BCS_MISC_PAYABLES_ADJ (TRAN_ID, REF_SER, REF_NO, TOT_AMT, ADJ_AMT, REF_SER_ADJ, REF_NO_ADJ, NET_AMT, TRAN_ID_PAY,
                                            SITE_CODE, TRAN_DATE, CHG_ON, CHG_BY)
         SELECT :p_pj, 'M-VOUC', :p_pp, V.BILL_AMT, 0, 'M-VOUC', V.TRAN_ID, V.BILL_AMT, V.TRAN_ID, :p_site, V.TRAN_DATE, SYSDATE, :p_by
           FROM BCS_MISC_VOUCHER V WHERE V.TRAN_ID = :p_mv",
        $a
    );
}

/* -------------------------------------------------------------- SFM Incentive */

/** A date's incentives of a division as the page lists them (done last). */
function eppSfiRows(string $dateIso, string $div): array
{
    return array_map(fn($r) => [
        'id' => $r['ID'], 'name' => trim((string)$r['NM']), 'amount' => $r['AMT'], 'vouchNo' => (string)$r['VNO'],
        'hasAllowance' => (int)$r['HAS'] > 0,
        'ready' => (string)$r['VNO'] === '' && (float)$r['AMT'] != 0 && (int)$r['HAS'] === 0,
    ], multiRec(
        "SELECT TO_CHAR(X.ID) AS ID, " . eppSfmEmpName('E') . " AS NM, " . eppObAmtSql('X.AMOUNT') . " AS AMT, TRIM(X.VOUCH_NO) AS VNO,
                (SELECT COUNT(*) FROM BCS_EMP_MONTH_AD A
                  WHERE A.EMP_CODE = X.EMP_CODE AND A.AD_CODE = :p_ad AND A.MONTH_CODE = TO_CHAR(X.TRAN_DATE, 'YYYYMM')) AS HAS
           FROM BCS_SFM_INCENTIVE X
           JOIN BCS_EMPLOYEE E ON E.EMP_CODE = X.EMP_CODE
          WHERE X.TRAN_DATE = TO_DATE(:p_date, 'YYYY-MM-DD') AND X.DIVSN_ID = :p_div
          ORDER BY CASE WHEN X.VOUCH_NO IS NULL THEN 0 ELSE 1 END, NM, X.ID",
        [':p_date' => $dateIso, ':p_div' => $div, ':p_ad' => EPP_SFI_AD_CODE]
    ) ?: []);
}

/** The list for a date + division: {date, div, rows, sfm}. */
function eppSfiList(string $dateIso, string $div): array
{
    return ['date' => $dateIso, 'div' => $div, 'rows' => eppSfiRows($dateIso, $div), 'sfm' => eppSfmEnabled()];
}

/** A date as the old page sent it to SFM: 24-Dec-2026. */
function eppSfmOldDate(string $dateIso): string
{
    return date('d-M-Y', strtotime($dateIso));
}
