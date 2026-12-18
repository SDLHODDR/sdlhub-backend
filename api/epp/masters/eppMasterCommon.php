<?php
/*
 * EPP > System > Masters: generic editors for simple lookup tables.
 *
 *   kind "master" - Masters (old master.php): ID + description.
 *                   Tables in BCS_MST_TABLES, access BCS_PROFILE_MASTERS.
 *   kind "code"   - Master Code (old master_code.php): ID + code + description, saved in
 *                   capitals; the code is set when adding and can't be changed.
 *                   Tables in BCS_MST_CODE_TABLES, access BCS_PROFILE_MASTER_CODES.
 *
 * The setup tables hold one row per column (TAB_NAME, TITLE, COL_NAME, COL_SEQ); by COL_SEQ
 * the columns are ID, [code,] description. A user sees the tables their EPP profiles have.
 * Rows are added and changed, never deleted (as before).
 *
 * Table and column names come only from the setup tables (checked against the user's
 * profiles and a strict name pattern) and every value is a bind variable.
 */

require_once __DIR__ . "/../common/eppHead.php";

const EPP_MASTER_NAME = '/^[A-Z][A-Z0-9_$#]{0,127}$/';

const EPP_MASTER_KINDS = [
    'master' => ['setup' => 'BCS_MST_TABLES', 'access' => 'BCS_PROFILE_MASTERS', 'hasCode' => false],
    'code'   => ['setup' => 'BCS_MST_CODE_TABLES', 'access' => 'BCS_PROFILE_MASTER_CODES', 'hasCode' => true],
];

/** The kind the request names ("master" when left out). */
function eppMasterKind($kind): string
{
    $kind = strtolower(trim((string)($kind ?: 'master')));
    if (!isset(EPP_MASTER_KINDS[$kind])) {
        apiResponse(false, "Invalid master type.", null, 400);
    }
    return $kind;
}

/** Tables of a kind the user may edit: [{tab, title}] by title. */
function eppMasterTables(string $kind, string $empCode): array
{
    $cfg = EPP_MASTER_KINDS[$kind];
    $rows = multiRec(
        "SELECT DISTINCT A.TAB_NAME, B.TITLE
           FROM {$cfg['access']} A
           JOIN {$cfg['setup']} B ON B.TAB_NAME = A.TAB_NAME
          WHERE A.PROFILE_ID IN (SELECT PROFILE_ID FROM BCS_USER_RIGHTS
                                  WHERE TRIM(USER_CODE) = :p_emp_code AND NVL(STATUS, 'A') = 'A')
          ORDER BY B.TITLE",
        [':p_emp_code' => $empCode]
    );

    return array_values(array_map(fn($r) => [
        "tab"   => $r['TAB_NAME'],
        "title" => trim((string)$r['TITLE']),
    ], array_filter($rows, fn($r) => preg_match(EPP_MASTER_NAME, (string)$r['TAB_NAME']))));
}

/** Character size of a column, or null when it isn't visible here. */
function eppMasterColumnSize(string $tab, string $col): ?int
{
    $size = multiRec(
        "SELECT CHAR_LENGTH FROM ALL_TAB_COLUMNS
          WHERE OWNER = SYS_CONTEXT('USERENV', 'CURRENT_SCHEMA')
            AND TABLE_NAME = :p_tab AND COLUMN_NAME = :p_col",
        [':p_tab' => $tab, ':p_col' => $col]
    );
    return (int)($size[0]['CHAR_LENGTH'] ?? 0) ?: null;
}

/**
 * The table the request names, if the user may edit it:
 * {kind, hasCode, tab, title, idCol, codeCol, descCol, codeMax, descMax}.
 * Stops with 403 / 400 otherwise.
 */
function eppMasterTable(string $kind, string $empCode, $tab): array
{
    $cfg = EPP_MASTER_KINDS[$kind];
    $tab = strtoupper(trim((string)$tab));
    if (!preg_match(EPP_MASTER_NAME, $tab)) {
        apiResponse(false, "Please select a valid master.", null, 400);
    }

    $allowed = array_column(eppMasterTables($kind, $empCode), 'title', 'tab');
    if (!isset($allowed[$tab])) {
        apiResponse(false, "You don't have access to this master.", null, 403);
    }

    $cols = array_map(
        fn($r) => strtoupper(trim((string)$r['COL_NAME'])),
        multiRec(
            "SELECT COL_NAME FROM {$cfg['setup']} WHERE TAB_NAME = :p_tab ORDER BY COL_SEQ",
            [':p_tab' => $tab]
        )
    );
    $idCol = $cols[0] ?? '';
    $codeCol = $cfg['hasCode'] ? ($cols[1] ?? '') : null;
    $descCol = $cols[$cfg['hasCode'] ? 2 : 1] ?? '';

    foreach ([$idCol, $descCol, $codeCol ?? 'X'] as $col) {
        if (!preg_match(EPP_MASTER_NAME, $col)) {
            apiResponse(false, "This master is not set up correctly.", null, 500);
        }
    }

    return [
        "kind"    => $kind,
        "hasCode" => $cfg['hasCode'],
        "tab"     => $tab,
        "title"   => $allowed[$tab],
        "idCol"   => $idCol,
        "codeCol" => $codeCol,
        "descCol" => $descCol,
        "codeMax" => $codeCol ? eppMasterColumnSize($tab, $codeCol) : null,
        "descMax" => eppMasterColumnSize($tab, $descCol),
    ];
}

/** Rows of a master: [{id, [code,] description}] by code, else by description. */
function eppMasterRows(array $table): array
{
    $codeSelect = $table['hasCode'] ? ", {$table['codeCol']} AS CODE" : "";
    $order = $table['hasCode']
        ? "{$table['codeCol']}"
        : "UPPER({$table['descCol']}), {$table['idCol']}";

    $rows = multiRec(
        "SELECT {$table['idCol']} AS ID, {$table['descCol']} AS DESCR {$codeSelect}
           FROM {$table['tab']}
          ORDER BY {$order}"
    );

    return array_map(function ($r) use ($table) {
        $row = ["id" => (string)$r['ID']];
        if ($table['hasCode']) {
            $row["code"] = (string)($r['CODE'] ?? '');
        }
        $row["description"] = (string)($r['DESCR'] ?? '');
        return $row;
    }, $rows);
}

/** Runs one bound INSERT / UPDATE without committing; returns the rows changed. Throws on failure. */
function eppMasterExec(string $sql, array &$binds, array $out = []): int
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
