<?php
/*
 * EPP > System > FinEnt Master > Site Reg No. (BCS_SITE_REGNO; the old EPP had no page for it,
 * only an "Add Registrations" form on site.php).
 *
 * A site's registration numbers (GSTIN, PAN, TAN, ...): one row per company + site +
 * reference code (the table's primary key); the ID comes from the table's trigger. The
 * company is the site's company. Reference codes: BCS_REG_REF_CODE plus the codes already
 * in use (sites use codes listed under other companies, and some aren't listed at all).
 * Dates: registration, valid upto, renewal due, renewal applied on. Display (ENABLED Y/N).
 * Status A = active, t = waiting for the old EPP's approval task (kept as it is).
 *
 * Only users whose EPP profiles have the screen (edit_site_regno.php) or Sites (site.php /
 * edit_site.php, whose Registration Details tab uses them) may use these APIs.
 */

require_once __DIR__ . "/../common/eppHead.php";

const EPP_SRN_DATES = ['REG_DATE', 'VALID_UPTO', 'RENEW_DATE', 'RENEW_APPL'];

/** 403 unless the user's EPP profile has the Site Reg No. screen or the Sites screen. */
function eppSrnAccess(string $empCode): void
{
    $access = multiRec(
        "SELECT 1 AS OK
           FROM BCS_USER_RIGHTS B
           JOIN BCS_PROFILE_MENU C ON C.PROFILE_ID = B.PROFILE_ID AND C.STATUS = 'A'
           JOIN BCS_SUBMENU F ON F.ID = C.SUB_MENU_ID AND F.STATUS = 'A'
          WHERE TRIM(B.USER_CODE) = :p_emp_code AND NVL(B.STATUS, 'A') = 'A'
            AND (LOWER(TRIM(F.PROC)) LIKE 'edit_site_regno.php%'
                 OR LOWER(TRIM(F.PROC)) LIKE 'site.php%'
                 OR LOWER(TRIM(F.PROC)) LIKE 'edit_site.php%')
            AND ROWNUM = 1",
        [':p_emp_code' => $empCode]
    );
    if (empty($access)) {
        apiResponse(false, "You don't have access to Site Reg No.", null, 403);
    }
}

/** Column sizes from the data dictionary: {REF_CODE, REG_NO, USAGE_DESC, CHG_BY}. */
function eppSrnSizes(): array
{
    $sizes = ['REF_CODE' => 10, 'REG_NO' => 40, 'USAGE_DESC' => 500, 'CHG_BY' => 10];
    foreach (multiRec(
        "SELECT COLUMN_NAME, CHAR_LENGTH FROM ALL_TAB_COLUMNS
          WHERE TABLE_NAME = 'BCS_SITE_REGNO' AND OWNER = SYS_CONTEXT('USERENV', 'CURRENT_SCHEMA')
            AND COLUMN_NAME IN ('REF_CODE', 'REG_NO', 'USAGE_DESC', 'CHG_BY')"
    ) as $c) {
        if ((int)$c['CHAR_LENGTH'] > 0) {
            $sizes[$c['COLUMN_NAME']] = (int)$c['CHAR_LENGTH'];
        }
    }
    return $sizes;
}

/** Sites to pick: active ones plus those already registered: [{value, label, finEntity, active}]. */
function eppSrnSites(): array
{
    $rows = multiRec(
        "SELECT S.SITE_CODE, S.DESCR, S.FIN_ENTITY, S.STATUS
           FROM BCS_SITE S
          WHERE S.STATUS = 'A' OR S.SITE_CODE IN (SELECT SITE_CODE FROM BCS_SITE_REGNO)
          ORDER BY S.SITE_CODE"
    );
    return array_map(fn($r) => [
        'value'     => trim((string)$r['SITE_CODE']),
        'label'     => trim((string)$r['SITE_CODE']) . (trim((string)$r['DESCR']) !== '' ? ' - ' . trim((string)$r['DESCR']) : '')
            . (trim((string)$r['STATUS']) === 'A' ? '' : ' (inactive)'),
        'finEntity' => trim((string)$r['FIN_ENTITY']),
        'active'    => trim((string)$r['STATUS']) === 'A',
    ], $rows ?: []);
}

/** Companies for the filter: [{value, label}]. */
function eppSrnCompanies(): array
{
    $rows = multiRec("SELECT FIN_ENTITY, DESCR FROM BCS_FINENT ORDER BY FIN_ENTITY");
    return array_map(fn($r) => [
        'value' => trim((string)$r['FIN_ENTITY']),
        'label' => trim((string)$r['FIN_ENTITY']) . (trim((string)$r['DESCR']) !== '' ? ' - ' . trim((string)$r['DESCR']) : ''),
    ], $rows ?: []);
}

/** Reference codes: the listed ones and those in use, once each: [{value, label}]. */
function eppSrnRefCodes(): array
{
    $rows = multiRec(
        "SELECT V, MAX(D) AS D FROM (
             SELECT TRIM(REG_CODE) AS V, TRIM(REG_DESC) AS D FROM BCS_REG_REF_CODE
             UNION ALL
             SELECT DISTINCT TRIM(REF_CODE), NULL FROM BCS_SITE_REGNO WHERE TRIM(REF_CODE) IS NOT NULL
         ) GROUP BY V ORDER BY V"
    );
    return array_map(fn($r) => [
        'value' => (string)$r['V'],
        'label' => (string)$r['V'] . (($r['D'] ?? '') !== '' && $r['D'] !== $r['V'] ? ' - ' . $r['D'] : ''),
    ], $rows ?: []);
}

/** Every registration: [{id, finEntity, siteCode, siteName, refCode, refName, regNo, usage, regDate, validUpto, renewDate, renewApplied (YYYY-MM-DD), display, status, changedOn, changedBy}]. */
function eppSrnRows(): array
{
    $rows = multiRec(
        "SELECT R.ID, R.FIN_ENTITY, R.SITE_CODE, S.DESCR AS SITE_NAME, R.REF_CODE,
                (SELECT MAX(C.REG_DESC) FROM BCS_REG_REF_CODE C WHERE TRIM(C.REG_CODE) = TRIM(R.REF_CODE)) AS REF_NAME,
                R.REG_NO, R.USAGE_DESC,
                TO_CHAR(R.REG_DATE, 'YYYY-MM-DD') AS REG_DATE, TO_CHAR(R.VALID_UPTO, 'YYYY-MM-DD') AS VALID_UPTO,
                TO_CHAR(R.RENEW_DATE, 'YYYY-MM-DD') AS RENEW_DATE, TO_CHAR(R.RENEW_APPL, 'YYYY-MM-DD') AS RENEW_APPL,
                R.ENABLED, R.STATUS, TO_CHAR(R.CHG_ON, 'DD-Mon-YYYY') AS CHG_ON_TXT, R.CHG_BY
           FROM BCS_SITE_REGNO R
           LEFT JOIN BCS_SITE S ON S.SITE_CODE = R.SITE_CODE
          ORDER BY R.SITE_CODE, R.REF_CODE, R.FIN_ENTITY"
    );
    return array_map(fn($r) => [
        'id'           => (string)$r['ID'],
        'finEntity'    => trim((string)$r['FIN_ENTITY']),
        'siteCode'     => trim((string)$r['SITE_CODE']),
        'siteName'     => trim((string)($r['SITE_NAME'] ?? '')),
        'refCode'      => trim((string)$r['REF_CODE']),
        'refName'      => trim((string)($r['REF_NAME'] ?? '')),
        'regNo'        => trim((string)$r['REG_NO']),
        'usage'        => trim((string)($r['USAGE_DESC'] ?? '')),
        'regDate'      => (string)($r['REG_DATE'] ?? ''),
        'validUpto'    => (string)($r['VALID_UPTO'] ?? ''),
        'renewDate'    => (string)($r['RENEW_DATE'] ?? ''),
        'renewApplied' => (string)($r['RENEW_APPL'] ?? ''),
        'display'      => trim((string)($r['ENABLED'] ?? '')),
        'status'       => trim((string)($r['STATUS'] ?? '')),
        'changedOn'    => (string)($r['CHG_ON_TXT'] ?? ''),
        'changedBy'    => trim((string)($r['CHG_BY'] ?? '')),
    ], $rows ?: []);
}

/** Everything the page shows. */
function eppSrnPageData(): array
{
    return [
        'rows'      => eppSrnRows(),
        'sites'     => eppSrnSites(),
        'companies' => eppSrnCompanies(),
        'refCodes'  => eppSrnRefCodes(),
        'sizes'     => array_intersect_key(eppSrnSizes(), array_flip(['REF_CODE', 'REG_NO', 'USAGE_DESC'])),
    ];
}

/** Runs one bound statement without committing; returns the rows changed. Throws on failure. */
function eppSrnExec(string $sql, array &$binds, array $out = []): int
{
    global $sql___func___con;

    $stmt = oci_parse($sql___func___con, $sql);
    if (!$stmt) {
        throw new RuntimeException(oci_error($sql___func___con)['message'] ?? 'Unable to prepare the query.');
    }
    foreach ($binds as $name => $value) {
        oci_bind_by_name($stmt, $name, $binds[$name], in_array($name, $out, true) ? 40 : -1);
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
