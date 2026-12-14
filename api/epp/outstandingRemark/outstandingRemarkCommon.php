<?php
/*
 * EPP > Admin > Transaction > Outstanding Remarks (old outstanding_remark.php,
 * outstanding_remark_sv.php, cust_rem_log.php).
 *
 * A manager's customers (BCS_CUST_EMP) with what they owe, in two parts by due date:
 *   - "overdue": due on or before the cut-off date,
 *   - "current": due after the cut-off, up to the As On date,
 * and a remark per customer, saved in BCS_CUST_EMP_REMARKS (ID from trigger) as the old
 * page did: one row (BAL_DATE = cut-off, no remark, AMOUNT = overdue) and one row
 * (BAL_DATE = As On, REMARKS, AMOUNT = current), REM_DATE = today, EMP_CODE = the user.
 *
 * The old page had its dates written in the code (30-Nov-2019 / 31-Mar-2021, edited by hand
 * over time). Here both are chosen on the screen; defaults: cut-off = the day before the
 * chosen EPP year starts, As On = today.
 *
 * Amounts are what is still outstanding today (old page: adjustments as on today), from
 * BCS_RECEIVABLES of the EPP site; credit notes / receipts / advances count negative.
 * Customers whose total is not above zero are left out, as before.
 *
 * Users who have customers themselves see only their own; others pick a manager or All.
 */

require_once __DIR__ . "/../item/itemCommon.php";

const EPP_OSR_PROC = 'outstanding_remark';
const EPP_OSR_SCREEN = 'Outstanding Remarks';
const EPP_OSR_REMARK_MAX = 1000; // BCS_CUST_EMP_REMARKS.REMARKS VARCHAR2(1000)

/** The EPP site and year start; stops when not chosen. */
function eppOsrContext(): array
{
    $ctx = $_SESSION['epp_context'] ?? null;
    if (empty($ctx['site'])) {
        apiResponse(false, "Please choose your EPP year and site first.", null, 400);
    }
    return $ctx;
}

/** Default dates (Y-m-d): cut-off = the day before the EPP year starts, As On = today. */
function eppOsrDefaults(array $ctx): array
{
    $today = date('Y-m-d');
    $cut = !empty($ctx['frDate']) ? date('Y-m-d', strtotime($ctx['frDate'] . ' -1 day')) : date('Y-m-d', strtotime('-1 year'));
    if ($cut >= $today) {
        $cut = date('Y-m-d', strtotime($today . ' -1 day'));
    }
    return ['cutoff' => $cut, 'asOn' => $today];
}

/** A Y-m-d date or null. */
function eppOsrDate($value): ?string
{
    $value = trim((string)$value);
    $d = DateTime::createFromFormat('!Y-m-d', $value);
    return ($d && $d->format('Y-m-d') === $value) ? $value : null;
}

/** Checks cut-off < As On <= today; stops with a field error otherwise. */
function eppOsrCheckDates(?string $cutoff, ?string $asOn): void
{
    $errors = [];
    if (!$asOn) {
        $errors['asOn'] = "Please enter the As On date.";
    } elseif ($asOn > date('Y-m-d')) {
        $errors['asOn'] = "The As On date can't be in the future.";
    }
    if (!$cutoff) {
        $errors['cutoff'] = "Please enter the overdue cut-off date.";
    } elseif ($asOn && $cutoff >= $asOn) {
        $errors['cutoff'] = "The cut-off must be before the As On date.";
    }
    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }
}

/** True when the user has customers of their own (then they see only those). */
function eppOsrHasOwn(string $empCode): bool
{
    return (bool)multiRec("SELECT 1 AS Y FROM BCS_CUST_EMP WHERE TRIM(EMP_CODE) = :p_emp AND ROWNUM = 1", [':p_emp' => $empCode]);
}

/** Managers with customers: [{value, label}]. */
function eppOsrManagers(): array
{
    return array_map(fn($r) => [
        'value' => trim((string)$r['EMP_CODE']),
        'label' => trim((string)$r['EMP_CODE']) . ' - ' . trim((string)$r['NAME']),
    ], multiRec(
        "SELECT DISTINCT CE.EMP_CODE, TRIM(E.EMP_FNAME || ' ' || E.EMP_LNAME) AS NAME
           FROM BCS_CUST_EMP CE
           JOIN BCS_EMPLOYEE E ON E.EMP_CODE = CE.EMP_CODE
          ORDER BY 2"
    ) ?: []);
}

/**
 * Outstanding per customer of the manager ('' = all): CUST_CODE => [overdue, current].
 * $only = limit to these customer codes (save).
 *
 * Same amounts as the old page, which called GET_RECEIVABLE_ADJ_AMT(tran, ref, today) per
 * receivable (seconds per customer). That function returns the stored ADJ_AMT less what was
 * received / paid / adjusted AFTER today, so it is called only for receivables that such a
 * later document refers to; for all others it equals ABS(NVL(ADJ_AMT, 0)).
 */
function eppOsrAmounts(string $site, string $manager, string $cutoff, string $asOn, array $only = []): array
{
    $binds = [':p_site' => $site, ':p_mgr' => $manager, ':p_cut' => $cutoff, ':p_ason' => $asOn];
    $onlySql = '';
    if ($only) {
        $names = [];
        foreach (array_values($only) as $i => $code) {
            $names[] = ":p_c{$i}";
            $binds[":p_c{$i}"] = $code;
        }
        $onlySql = " AND r.cust_code IN (" . implode(', ', $names) . ")";
    }

    $rows = multiRec(
        "WITH fut AS (
            SELECT a.ref_no AS k FROM bcs_receivables_adj a JOIN bcs_so_invoice i ON a.ref_no_adj = i.invoice_id
             WHERE a.ref_ser = 'MDRCRC' AND a.ref_ser_adj = 'S-INV' AND i.tran_date > TRUNC(SYSDATE)
            UNION SELECT c.ref_no FROM bcs_receipt b JOIN bcs_receipt_details c ON c.tran_id = b.tran_id
             WHERE b.confirmed = 'Y' AND b.tran_date > TRUNC(SYSDATE)
            UNION SELECT e.ref_no FROM bcs_receipt_dishnr d JOIN bcs_receipt_dishnr_det e ON e.tran_id = d.tran_id
             WHERE d.confirmed = 'Y' AND d.tran_date > TRUNC(SYSDATE)
            UNION SELECT c.vouch_no FROM bcs_misc_payment b JOIN bcs_misc_payment_det c ON c.tran_id = b.tran_id
             WHERE b.confirmed = 'Y' AND b.tran_date > TRUNC(SYSDATE)
            UNION SELECT a.vouch_no FROM bcs_journal_adj a JOIN bcs_journal j ON j.tran_id = a.tran_id AND j.confirmed = 'Y'
             WHERE j.tran_date > TRUNC(SYSDATE)
        )
        SELECT cust_code,
               SUM(CASE WHEN due_date <= TO_DATE(:p_cut, 'YYYY-MM-DD') THEN sgn * (tot_amt - NVL(adj_amt, 0)) END) AS OVOS,
               SUM(CASE WHEN due_date > TO_DATE(:p_cut, 'YYYY-MM-DD') THEN sgn * (tot_amt - NVL(adj_amt, 0)) END) AS DUOS
          FROM (
            SELECT r.cust_code, r.due_date,
                   DECODE(r.ref_ser_org, 'MDRCRC', -1, 'CRNRCP', -1, 'R-ADV', -1, 1) AS sgn,
                   ROUND(r.tot_amt, 2) AS tot_amt,
                   ROUND(CASE WHEN r.tran_id IN (SELECT k FROM fut) OR r.ref_no IN (SELECT k FROM fut)
                              THEN get_receivable_adj_amt(r.tran_id, r.ref_no, TRUNC(SYSDATE), 2)
                              ELSE ABS(NVL(r.adj_amt, 0)) END, 2) AS adj_amt
              FROM bcs_receivables r
             WHERE r.site_code = :p_site
               AND r.cust_code IN (SELECT ce.cust_code FROM bcs_cust_emp ce
                                    WHERE ce.emp_code = NVL(:p_mgr, ce.emp_code))
               {$onlySql}
               AND r.due_date <= LEAST(TO_DATE(:p_ason, 'YYYY-MM-DD'), TRUNC(SYSDATE))
               AND ((NVL(r.stat_date, r.ref_date) <= TRUNC(SYSDATE) AND ABS(r.tot_amt) <> ABS(NVL(r.adj_amt, 0)))
                    OR NVL(r.stat_date, r.ref_date) >= TRUNC(SYSDATE))
          )
         WHERE ABS(tot_amt) <> ABS(NVL(adj_amt, 0))
         GROUP BY cust_code",
        $binds
    ) ?: [];

    $out = [];
    foreach ($rows as $r) {
        $out[trim((string)$r['CUST_CODE'])] = [(float)($r['OVOS'] ?? 0), (float)($r['DUOS'] ?? 0)];
    }
    return $out;
}

/**
 * The list: customers of the manager with an outstanding above zero, by manager and
 * customer type, with the user's remark saved today for this As On date.
 */
function eppOsrRows(string $site, string $manager, string $cutoff, string $asOn, string $empCode): array
{
    $amounts = eppOsrAmounts($site, $manager, $cutoff, $asOn);
    if (!$amounts) {
        return [];
    }

    $remarks = [];
    foreach (multiRec(
        "SELECT CUST_CODE, REMARKS FROM BCS_CUST_EMP_REMARKS
          WHERE EMP_CODE = :p_emp AND REM_DATE = TRUNC(SYSDATE)
            AND BAL_DATE = TO_DATE(:p_ason, 'YYYY-MM-DD') AND REMARKS IS NOT NULL",
        [':p_emp' => $empCode, ':p_ason' => $asOn]
    ) ?: [] as $r) {
        $remarks[trim((string)$r['CUST_CODE'])] = html_entity_decode((string)$r['REMARKS'], ENT_QUOTES, 'UTF-8');
    }

    $rows = [];
    foreach (multiRec(
        "SELECT CE.EMP_CODE, TRIM(E.EMP_FNAME || ' ' || E.EMP_LNAME) AS MGR_NAME,
                C.CUST_CODE, C.CUST_NAME, C.CITY, C.CUST_TYPE, T.CUST_DESC
           FROM BCS_CUST_EMP CE
           JOIN BCS_CUSTOMER C ON C.CUST_CODE = CE.CUST_CODE
           LEFT JOIN BCS_EMPLOYEE E ON E.EMP_CODE = CE.EMP_CODE
           LEFT JOIN BCS_CUST_TYPE T ON T.CUST_CODE = C.CUST_TYPE
          WHERE CE.EMP_CODE = NVL(:p_mgr, CE.EMP_CODE)
          ORDER BY CE.EMP_CODE, C.CUST_TYPE, C.CUST_NAME",
        [':p_mgr' => $manager]
    ) ?: [] as $r) {
        $code = trim((string)$r['CUST_CODE']);
        [$over, $cur] = $amounts[$code] ?? [0, 0];
        if ($over + $cur <= 0) {
            continue;
        }
        $rows[] = [
            'mgrCode'  => trim((string)$r['EMP_CODE']),
            'mgrName'  => html_entity_decode(trim((string)$r['MGR_NAME']), ENT_QUOTES, 'UTF-8'),
            'custType' => trim((string)$r['CUST_TYPE']),
            'typeName' => html_entity_decode(trim((string)($r['CUST_DESC'] ?: $r['CUST_TYPE'])), ENT_QUOTES, 'UTF-8'),
            'custCode' => $code,
            'custName' => html_entity_decode(trim((string)$r['CUST_NAME']), ENT_QUOTES, 'UTF-8'),
            'city'     => html_entity_decode(trim((string)$r['CITY']), ENT_QUOTES, 'UTF-8'),
            'overdue'  => round($over),
            'current'  => round($cur),
            'remark'   => $remarks[$code] ?? '',
        ];
    }
    return $rows;
}
