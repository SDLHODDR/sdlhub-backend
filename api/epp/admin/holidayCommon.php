<?php
/*
 * EPP > Admin > Masters > Holiday Calendar (old holiday_cal.php): holidays of the holiday
 * groups (BCS_HOLIDAYS: HOL_GRP, HOL_DATE, HOL_TYPE, DESCR).
 *
 * Access: users with the page's screen.
 */

require_once __DIR__ . "/../vendor/vendorCommon.php";

const EPP_HOL_PROC = 'holiday_cal.php';
const EPP_HOL_TYPES = ['W' => 'WEEKLY OFF', 'H' => 'HOLIDAY', 'O' => 'OPTIONAL'];

/** 'edit' / 'view' (403 otherwise). */
function eppHolAccess(string $empCode, bool $needEdit = false): string
{
    return eppVndAccess($empCode, EPP_HOL_PROC, EPP_HOL_PROC, 'the holiday calendar', $needEdit);
}

/** Holiday groups: [{value, label}]. */
function eppHolGroups(): array
{
    return eppVndOpts(multiRec("SELECT TRIM(GROUP_CODE) AS V, GROUP_DESC AS D FROM BCS_HOLIDAY_GROUP ORDER BY GROUP_CODE") ?: []);
}

/** A group's holidays of a year: { group, year, holidays: [{id, date, type, descr, editable}] }. */
function eppHolYear(string $group, int $year): array
{
    $rows = multiRec(
        "SELECT TO_CHAR(ID) AS ID, TO_CHAR(HOL_DATE, 'YYYY-MM-DD') AS DT, TRIM(HOL_TYPE) AS T, DESCR,
                CASE WHEN TRUNC(HOL_DATE) >= TRUNC(SYSDATE) THEN 1 ELSE 0 END AS ED
           FROM BCS_HOLIDAYS
          WHERE TRIM(HOL_GRP) = :p_grp
            AND HOL_DATE >= TO_DATE(:p_from, 'YYYY-MM-DD') AND HOL_DATE < TO_DATE(:p_to, 'YYYY-MM-DD')
          ORDER BY HOL_DATE",
        [':p_grp' => $group, ':p_from' => "{$year}-01-01", ':p_to' => ($year + 1) . "-01-01"]
    ) ?: [];
    return [
        'group'    => $group,
        'year'     => $year,
        'holidays' => array_map(fn($r) => [
            'id'       => trim((string)$r['ID']),
            'date'     => (string)$r['DT'],
            'type'     => (string)$r['T'],
            'descr'    => trim((string)$r['DESCR']),
            'editable' => (int)$r['ED'] === 1,
        ], $rows),
    ];
}

/** The group is a holiday group (400 otherwise). */
function eppHolGroup(string $group): string
{
    if (!in_array($group, array_column(eppHolGroups(), 'value'), true)) {
        apiResponse(false, "Please select a valid holiday group.", null, 400);
    }
    return $group;
}

/** A holiday (ID, HOL_GRP, EDITABLE: today or later; as the old page, past ones stay); 404 when gone. */
function eppHolRow(string $id): array
{
    $row = ctype_digit($id) ? (multiRec(
        "SELECT TO_CHAR(ID) AS ID, TRIM(HOL_GRP) AS HOL_GRP, TO_CHAR(HOL_DATE, 'YYYY') AS Y,
                CASE WHEN TRUNC(HOL_DATE) >= TRUNC(SYSDATE) THEN 1 ELSE 0 END AS ED
           FROM BCS_HOLIDAYS WHERE ID = :p_id",
        [':p_id' => $id]
    )[0] ?? null) : null;
    if (!$row) {
        apiResponse(false, "This holiday no longer exists. Please reload.", null, 404);
    }
    if ((int)$row['ED'] !== 1) {
        apiResponse(false, "Past holidays can't be changed.", null, 400);
    }
    return $row;
}
