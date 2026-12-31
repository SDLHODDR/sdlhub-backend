<?php
/*
 * EPP working context: the accounting year and company (site) chosen when entering EPP,
 * as on the old EPP login page. Kept in the session:
 *   $_SESSION['epp_context'] = [year, yearLabel, frDate, toDate, site, siteLabel]
 */

require_once __DIR__ . "/../common/eppHead.php";

/** Accounting years, latest first: [{value: "26-27", label: "2026-2027", frDate, toDate, current}]. */
function eppYearOptions(): array
{
    $rows = multiRec(
        "SELECT CODE, DESCR,
                TO_CHAR(FR_DATE, 'YYYY') AS FR_YEAR, TO_CHAR(TO_DATE, 'YYYY') AS TO_YEAR,
                TO_CHAR(FR_DATE, 'YYYY-MM-DD') AS FR_ISO, TO_CHAR(TO_DATE, 'YYYY-MM-DD') AS TO_ISO,
                CASE WHEN TRUNC(SYSDATE) BETWEEN FR_DATE AND TO_DATE THEN 1 ELSE 0 END AS IS_CURRENT
           FROM BCS_ACCT_PERIOD
          WHERE STATUS = 'A'
          ORDER BY FR_DATE DESC"
    );

    return array_map(fn($r) => [
        'value'   => trim($r['CODE']),
        'label'   => ($r['FR_YEAR'] && $r['TO_YEAR']) ? $r['FR_YEAR'] . '-' . $r['TO_YEAR'] : trim($r['DESCR']),
        'frDate'  => $r['FR_ISO'],
        'toDate'  => $r['TO_ISO'],
        'current' => (int)$r['IS_CURRENT'] === 1,
    ], $rows ?: []);
}

/** Companies (sites) the employee may work in: [{value: "SDLHO", label: "SDLHO - ..."}]. */
// Old EPP's Users screen adds BCS_USER_SITE (and BCS_USER_RIGHTS) rows without a STATUS and takes
// access away by deleting the row, so an empty status is active; only 'N' turns a row off.
function eppSiteOptions(string $empCode): array
{
    $rows = multiRec(
        "SELECT S.SITE_CODE, NVL(S.DESCR, S.SH_DESCR) AS NAME
           FROM BCS_USER_SITE U
           JOIN BCS_SITE S ON S.SITE_CODE = U.SITE_CODE
          WHERE TRIM(U.USER_ID) = :p_emp_code
            AND NVL(U.STATUS, 'A') = 'A'
            AND S.STATUS = 'A'
          ORDER BY S.SITE_CODE",
        [':p_emp_code' => $empCode]
    );

    return array_map(fn($r) => [
        'value' => trim($r['SITE_CODE']),
        'label' => trim($r['SITE_CODE']) . ' - ' . trim($r['NAME']),
    ], $rows ?: []);
}
