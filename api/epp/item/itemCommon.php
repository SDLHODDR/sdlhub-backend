<?php
/*
 * EPP > Inventory masters: Item Type, Item Series, Items, Site Items (old item_type.php,
 * item_series.php, item.php, site_item.php and their _sv pages). Helpers shared by the
 * item/ endpoints.
 *
 * Access is by the user's EPP profile menus (BCS_SUBMENU.PROC), as the other EPP screens;
 * Site Items can also be opened read-only by those who authorize its "site_items" task.
 * Text is saved in capitals; sizes come from the data dictionary.
 */

require_once __DIR__ . "/../common/eppHead.php";
require_once __DIR__ . "/../common/eppTaskFlow.php";

const EPP_ITEM_TABLES = ['BCS_UOM', 'BCS_PACKING', 'BCS_ITEM_TYPE', 'BCS_ITEMSER', 'BCS_SITE_ITEMSER', 'BCS_ITEM', 'BCS_ITEM_DIVISIONS', 'BCS_SITE_ITEMS', 'BCS_SITE_ITEM_SPECS'];
const EPP_ITEM_YES_NO = [['value' => 'Y', 'label' => 'Yes'], ['value' => 'N', 'label' => 'No']];
const EPP_ITEM_STATUSES = [['value' => 'A', 'label' => 'Active'], ['value' => 'N', 'label' => 'Inactive']];

/**
 * 'edit' when the user's profiles have the screen (old page $proc), 'view' when they may
 * authorize $taskGroup; else stops with 403.
 */
function eppItemAccess(string $empCode, string $proc, string $screen, ?string $taskGroup = null, bool $needEdit = false): string
{
    $menu = multiRec(
        "SELECT 1 AS OK
           FROM BCS_USER_RIGHTS B
           JOIN BCS_PROFILE_MENU C ON C.PROFILE_ID = B.PROFILE_ID AND C.STATUS = 'A'
           JOIN BCS_SUBMENU F ON F.ID = C.SUB_MENU_ID AND F.STATUS = 'A'
          WHERE TRIM(B.USER_CODE) = :p_emp_code AND NVL(B.STATUS, 'A') = 'A'
            AND LOWER(TRIM(F.PROC)) LIKE :p_proc
            AND ROWNUM = 1",
        [':p_emp_code' => $empCode, ':p_proc' => strtolower($proc) . '%']
    );
    if (!empty($menu)) {
        return 'edit';
    }
    if (!$needEdit && $taskGroup !== null) {
        $master = eppTaskMaster($taskGroup);
        if ($master && eppTaskHasProfile((string)$master['ID'], $empCode)) {
            return 'view';
        }
    }
    apiResponse(false, $needEdit ? "You can't change {$screen}." : "You don't have access to {$screen}.", null, 403);
}

/** Column sizes: {TABLE: {COLUMN: length, or [precision, scale] for numbers}}. */
function eppItemSizes(): array
{
    static $sizes = null;
    if ($sizes !== null) {
        return $sizes;
    }
    $binds = [];
    foreach (EPP_ITEM_TABLES as $i => $t) {
        $binds[":p_t{$i}"] = $t;
    }
    $sizes = [];
    foreach (multiRec(
        "SELECT TABLE_NAME, COLUMN_NAME, DATA_TYPE, CHAR_LENGTH, DATA_PRECISION, DATA_SCALE FROM ALL_TAB_COLUMNS
          WHERE OWNER = SYS_CONTEXT('USERENV', 'CURRENT_SCHEMA') AND TABLE_NAME IN (" . implode(', ', array_keys($binds)) . ")",
        $binds
    ) ?: [] as $c) {
        $sizes[$c['TABLE_NAME']][$c['COLUMN_NAME']] = $c['DATA_TYPE'] === 'NUMBER'
            ? [(int)$c['DATA_PRECISION'], (int)$c['DATA_SCALE']]
            : (int)$c['CHAR_LENGTH'];
    }
    return $sizes;
}

/** Rows {V, D} -> [{value, label: "CODE - DESC"}]. */
function eppItemOpts($rows): array
{
    return array_map(function ($r) {
        $v = trim((string)$r['V']);
        $d = trim((string)($r['D'] ?? ''));
        return ['value' => $v, 'label' => $v . ($d !== '' && $d !== $v ? " - {$d}" : '')];
    }, $rows ?: []);
}

/** Active cost centres of an account: [{value, label}]. */
function eppItemCctrs(string $acct): array
{
    if ($acct === '') {
        return [];
    }
    return eppItemOpts(multiRec(
        "SELECT A.CCTR_CODE AS V, C.DESCR AS D FROM BCS_COSTCTR C JOIN BCS_ACCT_CCTR A ON A.CCTR_CODE = C.CCTR_CODE
          WHERE C.STATUS = 'A' AND A.ACCT_CODE = :p_acct ORDER BY 1",
        [':p_acct' => $acct]
    ));
}

/** Active locations: [{value, label}]. */
function eppItemLocations(): array
{
    return eppItemOpts(multiRec("SELECT LOC_CODE AS V, DESCR AS D FROM BCS_LOCATION WHERE STATUS = 'A' ORDER BY LOC_CODE"));
}

/** Active item series: [{value, label}]. */
function eppItemSeriesOptions(): array
{
    return eppItemOpts(multiRec("SELECT ITEM_SER AS V, DESCR AS D FROM BCS_ITEMSER WHERE STATUS = 'A' ORDER BY ITEM_SER"));
}

/** Active sites, by company: [{code, finEntity}]. */
function eppItemSites(): array
{
    return array_map(fn($r) => [
        'code'      => trim((string)$r['SITE_CODE']),
        'finEntity' => trim((string)($r['FIN_ENTITY'] ?? '')),
    ], multiRec("SELECT SITE_CODE, FIN_ENTITY FROM BCS_SITE WHERE STATUS = 'A' ORDER BY FIN_ENTITY, SITE_CODE") ?: []);
}

/** Text as saved: spaces collapsed, capitals. */
function eppItemText($value, bool $upper = true): string
{
    $text = trim(preg_replace('/\s+/u', ' ', (string)$value));
    return $upper ? mb_strtoupper($text) : $text;
}

/**
 * Checks a number against its column ([precision, scale]); $int = whole numbers only.
 * Returns an error message, or '' when fine.
 */
function eppItemNumError(string $value, $size, string $label, bool $int = false): string
{
    if (!preg_match($int ? '/^\d+$/' : '/^\d+(\.\d+)?$/', $value)) {
        return ucfirst($label) . ($int ? " can have digits only." : " must be a number.");
    }
    [$precision, $scale] = is_array($size) ? $size : [0, 0];
    if ($precision > 0) {
        [$whole, $fraction] = array_pad(explode('.', $value, 2), 2, '');
        $whole = ltrim($whole, '0');
        if (strlen($fraction) > $scale) {
            return ucfirst($label) . ($scale ? " can have at most {$scale} decimals." : " can have digits only.");
        }
        if (strlen($whole) > $precision - $scale) {
            return ucfirst($label) . " is too large.";
        }
    }
    return '';
}

/** Runs one statement in the open transaction; returns the rows changed. Throws (with the ORA code) on failure. */
function eppItemExec(string $sql, array &$binds): int
{
    global $sql___func___con;

    $stmt = oci_parse($sql___func___con, $sql);
    if (!$stmt) {
        throw new RuntimeException(oci_error($sql___func___con)['message'] ?? 'Unable to prepare the query.');
    }
    foreach ($binds as $name => $value) {
        oci_bind_by_name($stmt, $name, $binds[$name]);
    }
    if (!@oci_execute($stmt, OCI_NO_AUTO_COMMIT)) {
        $error = oci_error($stmt) ?: [];
        oci_free_statement($stmt);
        throw new RuntimeException($error['message'] ?? 'Unable to save.', (int)($error['code'] ?? 0));
    }
    $count = oci_num_rows($stmt);
    oci_free_statement($stmt);

    return $count;
}

/** Bind value for a number column (empty = NULL); use with eppItemNumSql(). */
function eppItemNumSql(string $bind): string
{
    return "TO_NUMBER({$bind}, '999999999999999999D9999', 'NLS_NUMERIC_CHARACTERS=''.,''')";
}

/** "who changed it": CHG_BY / CHG_USER value for the column's size. */
function eppItemBy(string $empCode, string $table, string $column): string
{
    $size = eppItemSizes()[$table][$column] ?? 10;
    return mb_substr(mb_strtoupper($empCode), 0, is_int($size) && $size > 0 ? $size : 10);
}

/** Items for a picker matching $q (code or description): [{value, label}], at most 50. $site: only that site's items. */
function eppItemSearch(string $q, string $site = ''): array
{
    $q = mb_strtoupper(trim($q));
    $binds = [':p_q' => '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%', ':p_code' => $q];
    $siteJoin = '';
    if ($site !== '') {
        $siteJoin = "JOIN BCS_SITE_ITEMS S ON S.ITEM_CODE = I.ITEM_CODE AND S.SITE_CODE = :p_site";
        $binds[':p_site'] = $site;
    }
    return eppItemOpts(multiRec(
        "SELECT V, D FROM (
            SELECT I.ITEM_CODE AS V, I.DESCR AS D FROM BCS_ITEM I {$siteJoin}
             WHERE (:p_q = '%%' OR I.ITEM_CODE LIKE :p_q ESCAPE '\\' OR UPPER(I.DESCR) LIKE :p_q ESCAPE '\\')
             ORDER BY CASE WHEN I.ITEM_CODE = :p_code THEN 0 ELSE 1 END, I.DESCR, I.ITEM_CODE
         ) WHERE ROWNUM <= 50",
        $binds
    ));
}
