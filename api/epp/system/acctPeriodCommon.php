<?php
/*
 * EPP > System > FinEnt Master > Account Period (old acct_period.php, "Account Period Maintenance").
 * BCS_ACCT_PERIOD: one row per accounting period (code, from / to date, document prefix,
 * status A = active, C = closed); BCS_PERIOD: its months (code YYYYMM, first to last day),
 * written when the period is added.
 *
 * As before, a period is only added here; an existing one is shown with its months.
 * Only users whose EPP profiles have the screen may use these APIs.
 */

require_once __DIR__ . "/../common/eppHead.php";

const EPP_AP_STATUSES = ['A' => 'Active', 'C' => 'Closed'];

/** 403 unless the user's EPP profile has the Account Period screen. */
function eppApAccess(string $empCode): void
{
    $access = multiRec(
        "SELECT 1 AS OK
           FROM BCS_USER_RIGHTS B
           JOIN BCS_PROFILE_MENU C ON C.PROFILE_ID = B.PROFILE_ID AND C.STATUS = 'A'
           JOIN BCS_SUBMENU F ON F.ID = C.SUB_MENU_ID AND F.STATUS = 'A'
          WHERE TRIM(B.USER_CODE) = :p_emp_code AND NVL(B.STATUS, 'A') = 'A'
            AND (LOWER(TRIM(F.PROC)) LIKE 'acct_period.php%' OR LOWER(TRIM(F.PROC)) LIKE 'edit_acct_period.php%')
            AND ROWNUM = 1",
        [':p_emp_code' => $empCode]
    );
    if (empty($access)) {
        apiResponse(false, "You don't have access to Account Period.", null, 403);
    }
}

/** Column sizes from the data dictionary: {CODE, DOC_PREFIX, CHG_BY}. */
function eppApSizes(): array
{
    $sizes = ['CODE' => 6, 'DOC_PREFIX' => 1, 'CHG_BY' => 10];
    foreach (multiRec(
        "SELECT COLUMN_NAME, CHAR_LENGTH FROM ALL_TAB_COLUMNS
          WHERE TABLE_NAME = 'BCS_ACCT_PERIOD' AND OWNER = SYS_CONTEXT('USERENV', 'CURRENT_SCHEMA')
            AND COLUMN_NAME IN ('CODE', 'DOC_PREFIX', 'CHG_BY')"
    ) as $c) {
        if ((int)$c['CHAR_LENGTH'] > 0) {
            $sizes[$c['COLUMN_NAME']] = (int)$c['CHAR_LENGTH'];
        }
    }
    return $sizes;
}

/** Periods for the picker and the table view, latest first: [{code, label, status, fromDate, toDate, docPrefix, changedOn, changedBy}]. */
function eppApList(): array
{
    $rows = multiRec(
        "SELECT CODE, TO_CHAR(FR_DATE, 'DD-Mon-YYYY') AS FR_TXT, TO_CHAR(TO_DATE, 'DD-Mon-YYYY') AS TO_TXT, STATUS,
                DOC_PREFIX, TO_CHAR(CHG_ON, 'DD-Mon-YYYY') AS CHG_ON_TXT, CHG_BY
           FROM BCS_ACCT_PERIOD ORDER BY FR_DATE DESC, CODE"
    );
    return array_map(fn($r) => [
        'code'      => (string)$r['CODE'],
        'label'     => trim((string)$r['CODE']) . " ({$r['FR_TXT']} to {$r['TO_TXT']})",
        'status'    => trim((string)$r['STATUS']),
        'fromDate'  => (string)$r['FR_TXT'],
        'toDate'    => (string)$r['TO_TXT'],
        'docPrefix' => trim((string)$r['DOC_PREFIX']),
        'changedOn' => (string)($r['CHG_ON_TXT'] ?? ''),
        'changedBy' => trim((string)($r['CHG_BY'] ?? '')),
    ], $rows ?: []);
}

/** One period with its months; null when not found. */
function eppApGet(string $code): ?array
{
    $rows = multiRec(
        "SELECT CODE, TO_CHAR(FR_DATE, 'YYYY-MM-DD') AS FR_ISO, TO_CHAR(TO_DATE, 'YYYY-MM-DD') AS TO_ISO,
                DOC_PREFIX, STATUS, TO_CHAR(CHG_ON, 'DD-Mon-YYYY') AS CHG_ON_TXT, CHG_BY
           FROM BCS_ACCT_PERIOD WHERE CODE = :p_code",
        [':p_code' => $code]
    );
    if (empty($rows)) {
        return null;
    }
    $r = $rows[0];
    $months = multiRec(
        "SELECT CODE, TO_CHAR(FR_DATE, 'DD-Mon-YYYY') AS FR_TXT, TO_CHAR(TO_DATE, 'DD-Mon-YYYY') AS TO_TXT
           FROM BCS_PERIOD WHERE ACCT_PRD = :p_code ORDER BY FR_DATE",
        [':p_code' => $code]
    );
    return [
        'code'      => (string)$r['CODE'],
        'fromDate'  => (string)$r['FR_ISO'],
        'toDate'    => (string)$r['TO_ISO'],
        'docPrefix' => trim((string)$r['DOC_PREFIX']),
        'status'    => trim((string)$r['STATUS']),
        'changedOn' => (string)($r['CHG_ON_TXT'] ?? ''),
        'changedBy' => trim((string)($r['CHG_BY'] ?? '')),
        'months'    => array_map(fn($m) => [
            'code' => trim((string)$m['CODE']),
            'from' => (string)$m['FR_TXT'],
            'to'   => (string)$m['TO_TXT'],
        ], $months ?: []),
    ];
}

/** The months from one date's month to another's: [['code' => 'YYYYMM', 'from' => 'YYYY-MM-01', 'to' => 'YYYY-MM-last']]. */
function eppApMonths(string $from, string $to): array
{
    $month = new DateTimeImmutable(substr($from, 0, 7) . '-01');
    $last = new DateTimeImmutable(substr($to, 0, 7) . '-01');
    $out = [];
    while ($month <= $last) {
        $out[] = ['code' => $month->format('Ym'), 'from' => $month->format('Y-m-d'), 'to' => $month->format('Y-m-t')];
        $month = $month->modify('+1 month');
    }
    return $out;
}

/** Runs one bound statement without committing; returns the rows changed. Throws on failure. */
function eppApExec(string $sql, array $binds): int
{
    global $sql___func___con;

    $stmt = oci_parse($sql___func___con, $sql);
    if (!$stmt) {
        throw new RuntimeException(oci_error($sql___func___con)['message'] ?? 'Unable to prepare the query.');
    }
    foreach ($binds as $name => $value) {
        oci_bind_by_name($stmt, $name, $binds[$name]);
    }
    if (!oci_execute($stmt, OCI_NO_AUTO_COMMIT)) {
        $error = oci_error($stmt);
        oci_free_statement($stmt);
        throw new RuntimeException($error['message'] ?? 'Unable to save.');
    }
    $count = oci_num_rows($stmt);
    oci_free_statement($stmt);

    return $count;
}
