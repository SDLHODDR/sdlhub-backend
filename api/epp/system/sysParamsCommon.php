<?php
/*
 * EPP > System > Masters > System Params (menu proc edit_sys_params.php; the old EPP had
 * no page for it, the rows were kept by hand).
 *
 * BCS_SYS_PARAMS holds settings the EPP code reads by KEY, e.g.
 *   SELECT VALUE FROM BCS_SYS_PARAMS WHERE KEY = 'acct_rnd' [AND SITE_CODE = ...] [AND STATUS = 'A']
 * Columns: ID (unused, null), DESCRIPTION, KEY, VALUE, SITE_CODE (null = every site), STATUS.
 * The table has no primary key and a key may have several rows (one per site, or several
 * values as task_pers has), so a row is identified by its ROWID.
 *
 * KEY is matched exactly by the code (case included), so it is set when adding and can't
 * be changed afterwards. Rows are never deleted: set the status to Inactive instead.
 *
 * Only users whose EPP profiles have the System Params screen may use these APIs.
 */

require_once __DIR__ . "/../common/eppHead.php";

const EPP_SYS_PARAM_KEY = '/^[A-Za-z][A-Za-z0-9_]*$/';
const EPP_SYS_PARAM_ROWID = '/^[A-Za-z0-9+\/]{18}$/';
const EPP_SYS_PARAM_STATUSES = ['A' => 'Active', 'I' => 'Inactive'];

/* ---------- access ---------- */
$sysParamAccess = multiRec(
    "SELECT 1 AS OK
       FROM BCS_USER_RIGHTS B
       JOIN BCS_PROFILE_MENU C ON C.PROFILE_ID = B.PROFILE_ID AND C.STATUS = 'A'
       JOIN BCS_SUBMENU F ON F.ID = C.SUB_MENU_ID AND F.STATUS = 'A'
      WHERE TRIM(B.USER_CODE) = :p_emp_code AND NVL(B.STATUS, 'A') = 'A'
        AND LOWER(TRIM(F.PROC)) LIKE 'edit_sys_params.php%'
        AND ROWNUM = 1",
    [':p_emp_code' => $empCode]
);
if (empty($sysParamAccess)) {
    apiResponse(false, "You don't have access to System Params.", null, 403);
}

/** Character sizes of the table's text columns: [COLUMN_NAME => size]. */
function eppSysParamSizes(): array
{
    return array_map('intval', array_column(multiRec(
        "SELECT COLUMN_NAME, CHAR_LENGTH FROM ALL_TAB_COLUMNS
          WHERE TABLE_NAME = 'BCS_SYS_PARAMS'
            AND OWNER = SYS_CONTEXT('USERENV', 'CURRENT_SCHEMA')"
    ), 'CHAR_LENGTH', 'COLUMN_NAME'));
}

/** Active sites: [{value, label}] by code. */
function eppSysParamSites(): array
{
    $rows = multiRec(
        "SELECT SITE_CODE, NVL(DESCR, SH_DESCR) AS NAME
           FROM BCS_SITE
          WHERE STATUS = 'A'
          ORDER BY SITE_CODE"
    );
    return array_map(fn($r) => [
        'value' => trim((string)$r['SITE_CODE']),
        'label' => trim((string)$r['SITE_CODE']) . ($r['NAME'] ? ' - ' . trim((string)$r['NAME']) : ''),
    ], $rows ?: []);
}

/** All parameters: [{rid, key, description, value, site, status}] by key, site (all sites first), value. */
function eppSysParamRows(): array
{
    $rows = multiRec(
        "SELECT ROWIDTOCHAR(ROWID) AS RID, KEY, DESCRIPTION, VALUE, SITE_CODE, STATUS
           FROM BCS_SYS_PARAMS
          ORDER BY UPPER(KEY), SITE_CODE NULLS FIRST, VALUE"
    );
    return array_map(fn($r) => [
        'rid'         => (string)$r['RID'],
        'key'         => trim((string)$r['KEY']),
        'description' => trim((string)$r['DESCRIPTION']),
        'value'       => (string)$r['VALUE'],
        'site'        => trim((string)$r['SITE_CODE']),
        'status'      => strtoupper(trim((string)$r['STATUS'])) === 'A' ? 'A' : 'I',
    ], $rows ?: []);
}

/** Everything the page shows: {rows, sites, statuses, sizes}. */
function eppSysParamPageData(): array
{
    $rows = eppSysParamRows();
    $sites = eppSysParamSites();

    // Sites used by a parameter but no longer active still show (and stay selectable on it).
    $known = array_column($sites, 'value');
    foreach (array_unique(array_filter(array_column($rows, 'site'))) as $site) {
        if (!in_array($site, $known, true)) {
            $sites[] = ['value' => $site, 'label' => $site . ' (inactive)'];
        }
    }

    $sizes = eppSysParamSizes();
    return [
        'rows'     => $rows,
        'sites'    => $sites,
        'statuses' => array_map(fn($v, $l) => ['value' => $v, 'label' => $l], array_keys(EPP_SYS_PARAM_STATUSES), EPP_SYS_PARAM_STATUSES),
        'sizes'    => [
            'key'         => $sizes['KEY'] ?? 15,
            'description' => $sizes['DESCRIPTION'] ?? 50,
            'value'       => $sizes['VALUE'] ?? 500,
        ],
    ];
}

/** Runs one bound INSERT / UPDATE without committing; returns the rows changed. Throws on failure. */
function eppSysParamExec(string $sql, array &$binds, array $out = []): int
{
    global $sql___func___con;

    $stmt = oci_parse($sql___func___con, $sql);
    if (!$stmt) {
        throw new RuntimeException(oci_error($sql___func___con)['message'] ?? 'Unable to prepare the query.');
    }
    foreach ($binds as $name => $value) {
        oci_bind_by_name($stmt, $name, $binds[$name], in_array($name, $out, true) ? 100 : -1);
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
