<?php
/*
 * Shared by the EPP > System > Vendor Master screens (Customer, Supplier, ...): screen
 * access, column sizes, select lists, value checks and the maker-checker step (every change
 * sets the record pending 'T' and raises / refreshes its task, common/eppTaskFlow.php).
 */

require_once __DIR__ . "/../common/eppHead.php";
require_once __DIR__ . "/../common/eppTaskFlow.php";

/**
 * What the user may do with a vendor screen: 'edit' (has the screen, menu proc $proc) or
 * 'view' (may authorize its task group). Stops with 403 when neither, or when $needEdit
 * and the user can only view. $noun names the record in messages ("customers").
 */
function eppVndAccess(string $empCode, string $proc, string $taskGroup, string $noun, bool $needEdit = false): string
{
    $menu = multiRec(
        "SELECT 1 AS OK
           FROM BCS_USER_RIGHTS B
           JOIN BCS_PROFILE_MENU C ON C.PROFILE_ID = B.PROFILE_ID AND C.STATUS = 'A'
           JOIN BCS_SUBMENU F ON F.ID = C.SUB_MENU_ID AND F.STATUS = 'A'
          WHERE TRIM(B.USER_CODE) = :p_emp_code AND B.STATUS = 'A'
            AND LOWER(TRIM(F.PROC)) LIKE :p_proc
            AND ROWNUM = 1",
        [':p_emp_code' => $empCode, ':p_proc' => strtolower($proc) . '%']
    );
    if (!empty($menu)) {
        return 'edit';
    }
    $master = eppTaskMaster($taskGroup);
    if (!$needEdit && $master && eppTaskHasProfile((string)$master['ID'], $empCode)) {
        return 'view';
    }
    apiResponse(false, $needEdit ? "You can't change {$noun}." : "You don't have access to " . ucfirst($noun) . ".", null, 403);
}

/** Column sizes of the tables: {TABLE: {COLUMN: length or [precision, scale]}}. */
function eppVndSizes(array $tables): array
{
    static $cache = [];
    $key = implode(',', $tables);
    if (isset($cache[$key])) {
        return $cache[$key];
    }
    $binds = [];
    foreach (array_values($tables) as $i => $t) {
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
    return $cache[$key] = $sizes;
}

/** The text column lengths only (for the forms' maxLength): {TABLE: {COLUMN: length}}. */
function eppVndTextSizes(array $tables): array
{
    $out = [];
    foreach (eppVndSizes($tables) as $table => $cols) {
        foreach ($cols as $col => $size) {
            if (is_int($size)) {
                $out[$table][$col] = $size;
            }
        }
    }
    return $out;
}

/** Rows {V, D} -> [{value, label}] ("CODE - DESC"; just the description with $plain). */
function eppVndOpts(array $rows, bool $plain = false): array
{
    return array_map(function ($r) use ($plain) {
        $v = trim((string)$r['V']);
        $d = trim((string)($r['D'] ?? ''));
        return ['value' => $v, 'label' => $plain ? ($d !== '' ? $d : $v) : $v . ($d !== '' && $d !== $v ? " - {$d}" : '')];
    }, $rows ?: []);
}

/** A fixed list as options. */
function eppVndFixed(array $map): array
{
    return array_map(fn($v, $l) => ['value' => (string)$v, 'label' => $l], array_keys($map), $map);
}

/** Cost centres of an account: [{value, label}] (codes matched trimmed, as the old pages). */
function eppVndCctrs(string $acct): array
{
    if ($acct === '') {
        return [];
    }
    return eppVndOpts(multiRec(
        "SELECT DISTINCT TRIM(C.CCTR_CODE) AS V, C.DESCR AS D
           FROM BCS_COSTCTR C JOIN BCS_ACCT_CCTR A ON TRIM(A.CCTR_CODE) = TRIM(C.CCTR_CODE)
          WHERE C.STATUS = 'A' AND TRIM(A.ACCT_CODE) = TRIM(:p_acct) ORDER BY 1",
        [':p_acct' => $acct]
    ));
}

/**
 * Cleans one value: text in capitals (emails as typed), single spaces; checks it against
 * the column ($size: length, or [precision, scale] for numbers). Adds to $errors under
 * $field. Returns the value, or null when blank.
 *   $type text | email | select | date (YYYY-MM-DD) | number
 */
function eppVndValue(array &$errors, string $field, string $label, $raw, $size, string $type = 'text', bool $required = false): ?string
{
    // raw (e.g. a formula): kept as typed; other text is single-spaced, and in capitals but email.
    $value = $type === 'raw' ? trim((string)($raw ?? '')) : trim(preg_replace('/\s+/u', ' ', (string)($raw ?? '')));
    if ($type !== 'email' && $type !== 'raw') {
        $value = mb_strtoupper($value);
    }
    if ($value === '') {
        if ($required) {
            $errors[$field] = ($type === 'select' || $type === 'date' ? "Please select the " : "Please enter the ") . strtolower($label) . ".";
        }
        return null;
    }
    if ($type === 'date') {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) || !checkdate((int)substr($value, 5, 2), (int)substr($value, 8, 2), (int)substr($value, 0, 4))) {
            $errors[$field] = "Please select a valid " . strtolower($label) . ".";
        }
    } elseif ($type === 'number') {
        [$prec, $scale] = is_array($size) && $size[0] > 0 ? $size : [15, 3];
        if (!preg_match('/^\d+(\.\d+)?$/', $value)) {
            $errors[$field] = "{$label} must be a number.";
        } else {
            [$whole, $frac] = array_pad(explode('.', $value, 2), 2, '');
            if (strlen(ltrim($whole, '0')) > max(1, $prec - $scale) || strlen(rtrim($frac, '0')) > $scale) {
                $errors[$field] = "{$label} is too large or has too many decimals.";
            }
        }
    } elseif (is_int($size) && $size > 0 && mb_strlen($value) > $size) {
        $errors[$field] = "{$label} can be at most {$size} characters.";
    }
    if ($type === 'email' && empty($errors[$field])) {
        foreach (preg_split('/[,;\s]+/', $value, -1, PREG_SPLIT_NO_EMPTY) as $one) {
            if (!filter_var($one, FILTER_VALIDATE_EMAIL)) {
                $errors[$field] = "\"{$one}\" is not a valid email address.";
                break;
            }
        }
    }
    return $value;
}

/** The value is one of the options (or the record's current value); adds an error otherwise. */
function eppVndInList(array &$errors, string $field, string $label, ?string $value, array $options, ?string $current = null): void
{
    if ($value === null || isset($errors[$field])) {
        return;
    }
    if ($value !== $current && !in_array($value, array_column($options, 'value'), true)) {
        $errors[$field] = "Please select a valid " . strtolower($label) . ".";
    }
}

/** PAN format (checked only when the PAN changes, so old data doesn't block other edits). */
function eppVndPan(array &$errors, string $field, ?string $value, ?string $current): void
{
    if ($value !== null && $value !== $current && !isset($errors[$field]) && !preg_match('/^[A-Z]{5}[0-9]{4}[A-Z]$/', $value)) {
        $errors[$field] = "Please enter a valid PAN (e.g. ABCDE1234F).";
    }
}

/** Stops with the field errors, if any. */
function eppVndStopOnErrors(array $errors): void
{
    if (!empty($errors)) {
        apiResponse(false, "Please correct the highlighted fields.", null, 400, $errors);
    }
}

/** "COL" => bind expression for the values (dates / numbers converted); fills $binds (:p_<col>). */
function eppVndSetList(array $values, array $types, array &$binds): array
{
    $sets = [];
    foreach ($values as $col => $value) {
        $bind = ':p_' . strtolower($col);
        $binds[$bind] = $value;
        $type = $types[$col] ?? 'text';
        $sets[$col] = $type === 'date' ? "TO_DATE({$bind}, 'YYYY-MM-DD')" : ($type === 'number' ? "TO_NUMBER({$bind})" : $bind);
    }
    return $sets;
}

/** "COL = expr, ..." for an UPDATE. */
function eppVndAssign(array $sets): string
{
    return implode(', ', array_map(fn($c, $v) => "{$c} = {$v}", array_keys($sets), $sets));
}

/** The sites the user works in (BCS_USER_SITE, as the old pages), for a Site list. */
function eppVndUserSites(string $empCode): array
{
    return eppVndOpts(multiRec(
        "SELECT S.SITE_CODE AS V, NVL(S.SH_DESCR, S.DESCR) AS D
           FROM BCS_USER_SITE U JOIN BCS_SITE S ON S.SITE_CODE = U.SITE_CODE
          WHERE TRIM(U.USER_ID) = :p_emp_code AND U.STATUS = 'A' AND S.STATUS = 'A'
          ORDER BY S.SITE_CODE",
        [':p_emp_code' => $empCode]
    ));
}

/** ID of the record's open (awaiting authorization) task, or ''. */
function eppVndOpenTask(string $taskGroup, string $code): string
{
    $master = eppTaskMaster($taskGroup);
    if (!$master) {
        return '';
    }
    $rows = multiRec(
        "SELECT MAX(ID) AS ID FROM BCS_USER_TASKS WHERE TASK_ID = :p_tid AND TRAN_CODE = :p_code AND STATUS = 'O'",
        [':p_tid' => $master['ID'], ':p_code' => $code]
    );
    return (string)($rows[0]['ID'] ?? '');
}

/**
 * A change was saved: the record goes pending ('T') and its task is raised (or refreshed),
 * as the old screens did. $table / $keyCol / $statusCol are fixed names from the callers.
 */
function eppVndPending(string $table, string $keyCol, string $taskGroup, string $code, string $name, string $empCode, string $statusCol = 'STATUS'): void
{
    $binds = [':p_code' => $code, ':p_chg_by' => mb_substr($empCode, 0, 10)];
    eppTaskExec("UPDATE {$table} SET {$statusCol} = 'T', CHG_ON = SYSDATE, CHG_BY = :p_chg_by WHERE {$keyCol} = :p_code", $binds);
    eppTaskRaise($taskGroup, $code, "{$code} - {$name}", $empCode);
}

/** The login site with its document prefix and company currency (new records need them). */
function eppVndLoginSite(string $noun): array
{
    $site = eppTaskSite();
    $row = $site === '' ? [] : multiRec(
        "SELECT A.SITE_CODE, A.DOC_PREFIX, B.CURR_CODE FROM BCS_SITE A JOIN BCS_FINENT B ON B.FIN_ENTITY = A.FIN_ENTITY
          WHERE A.SITE_CODE = :p_site",
        [':p_site' => $site]
    );
    if (empty($row)) {
        apiResponse(false, "Please select the EPP site before adding a {$noun}.", null, 400);
    }
    return ['site' => $site, 'prefix' => trim((string)$row[0]['DOC_PREFIX']), 'currency' => trim((string)$row[0]['CURR_CODE'])];
}

/** A new code from UTILITY_PROC.<$function>(site, prefix, name), as before (GET_CUST_CODE, GET_SUPP_CODE). */
function eppVndNewCode(string $function, array $login, string $name): string
{
    if (!in_array($function, ['GET_CUST_CODE', 'GET_SUPP_CODE'], true)) {
        throw new InvalidArgumentException("Unknown code function {$function}");
    }
    $row = multiRec(
        "SELECT UTILITY_PROC.{$function}(:p_site, :p_prefix, :p_name) AS CODE FROM DUAL",
        [':p_site' => $login['site'], ':p_prefix' => $login['prefix'], ':p_name' => $name]
    );
    $code = trim((string)($row[0]['CODE'] ?? ''));
    if ($code === '') {
        throw new RuntimeException("{$function} returned no code");
    }
    return $code;
}

/** One posted row id: digits or ''. */
function eppVndRowId($raw): string
{
    $id = trim((string)($raw ?? ''));
    if ($id !== '' && !ctype_digit($id)) {
        apiResponse(false, "Invalid row.", null, 400);
    }
    return $id;
}
