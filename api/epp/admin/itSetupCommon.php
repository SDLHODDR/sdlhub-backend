<?php
/*
 * EPP > Admin > Masters > It Return Setup (old it_return_setup.php): which income-tax heads
 * (BCS_ITAX_HEADS) count under which section (BCS_ITAX_SECTION) in a financial year, and each
 * one's limit (BCS_ITAX_SETUP: FY, SECTION, SUB_SECTION, HEAD, LIMIT).
 *
 * Access: users with the page's screen.
 */

require_once __DIR__ . "/../vendor/vendorCommon.php";

const EPP_ITS_PROC = 'it_return_setup.php';
const EPP_ITS_TABLE = 'BCS_ITAX_SETUP';
// Sub sections, stored as written here (as the old page).
const EPP_ITS_SUB_SECTIONS = ['Section 80C, 80CCC, 80CCD', 'Section 80D', 'Other Sections'];

/** 'edit' / 'view' (403 otherwise). */
function eppItsAccess(string $empCode, bool $needEdit = false): string
{
    return eppVndAccess($empCode, EPP_ITS_PROC, EPP_ITS_PROC, 'the IT return setup', $needEdit);
}

/** The financial years the user may work in (BCS_USER_FY_ACCESS), latest first. */
function eppItsYears(string $empCode): array
{
    $rows = multiRec(
        "SELECT DISTINCT TRIM(A.FY) AS FY, P.FR_DATE
           FROM BCS_USER_FY_ACCESS A
           JOIN BCS_ACCT_PERIOD P ON TRIM(P.CODE) = TRIM(A.FY)
           JOIN BCS_USERS U ON TRIM(U.EMP_CODE) = TRIM(A.EMP_CODE)
          WHERE UPPER(TRIM(U.CODE)) = UPPER(:p_emp_code) OR TRIM(U.EMP_CODE) = :p_emp_code
          ORDER BY P.FR_DATE DESC",
        [':p_emp_code' => $empCode]
    ) ?: [];
    $out = [];
    foreach ($rows as $r) {
        $out[$r['FY']] = ['value' => $r['FY'], 'label' => $r['FY']];
    }
    return array_values($out);
}

/** Sections: [{value: SECTION_ID, label: SECTION_DESC}]. */
function eppItsSections(): array
{
    return eppVndOpts(multiRec("SELECT TRIM(SECTION_ID) AS V, SECTION_DESC AS D FROM BCS_ITAX_SECTION ORDER BY SECTION_DESC") ?: [], true);
}

/** Heads not yet set up for the year + section: [{value, label}]. */
function eppItsHeads(string $fy, string $section): array
{
    return eppVndOpts(multiRec(
        "SELECT TRIM(ITAX_ID) AS V, ITAX_DESC AS D FROM BCS_ITAX_HEADS
          WHERE TRIM(ITAX_ID) NOT IN (SELECT TRIM(HEAD) FROM " . EPP_ITS_TABLE . "
                                       WHERE TRIM(FY) = :p_fy AND TRIM(SECTION) = :p_section AND HEAD IS NOT NULL)
          ORDER BY ITAX_DESC",
        [':p_fy' => $fy, ':p_section' => $section]
    ) ?: [], true);
}

/** Oracle gives .5 for 0.5. */
function eppItsNum($value): string
{
    $value = trim((string)($value ?? ''));
    return str_starts_with($value, '.') ? "0{$value}" : $value;
}

/** The set-up heads: [{id, FY, section, SUB_SECTION, head, LIMIT}] (latest year first). */
function eppItsRows(): array
{
    return array_map(fn($r) => [
        'id'          => trim((string)$r['ID']),
        'FY'          => trim((string)$r['FY']),
        'section'     => trim((string)($r['SECTION_DESC'] ?? '')) ?: trim((string)$r['SECTION']),
        'SUB_SECTION' => trim((string)$r['SUB_SECTION']),
        'head'        => trim((string)($r['ITAX_DESC'] ?? '')) ?: trim((string)$r['HEAD']),
        'LIMIT'       => eppItsNum($r['LIMIT']),
    ], multiRec(
        "SELECT TO_CHAR(S.ID) AS ID, S.FY, S.SECTION, S.SUB_SECTION, S.HEAD, S.LIMIT, C.SECTION_DESC, H.ITAX_DESC
           FROM " . EPP_ITS_TABLE . " S
           LEFT JOIN BCS_ITAX_SECTION C ON TRIM(C.SECTION_ID) = TRIM(S.SECTION)
           LEFT JOIN BCS_ITAX_HEADS H ON TRIM(H.ITAX_ID) = TRIM(S.HEAD)
           LEFT JOIN BCS_ACCT_PERIOD P ON TRIM(P.CODE) = TRIM(S.FY)
          ORDER BY P.FR_DATE DESC NULLS LAST, S.FY DESC, C.SECTION_DESC, S.SUB_SECTION, H.ITAX_DESC"
    ) ?: []);
}
