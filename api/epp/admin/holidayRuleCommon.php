<?php
/*
 * EPP > Admin > Masters > Holiday Rules (old holiday.php): instructions (HTML) of a holiday
 * group for a year (BCS_HOLIDAYS_INSTR: HOL_YEAR, HOL_GRP, DESCR). ePortal's Holiday Rules show
 * them (by group + year; the "<html>" wrapper stored here, as before, is stripped there).
 *
 * Access: users with the page's screen.
 */

require_once __DIR__ . "/holidayCommon.php";

const EPP_HRL_PROC = 'holiday.php';
const EPP_HRL_TABLE = 'BCS_HOLIDAYS_INSTR';
const EPP_HRL_MAX = 100000; // characters of HTML

/** 'edit' / 'view' (403 otherwise). */
function eppHrlAccess(string $empCode, bool $needEdit = false): string
{
    return eppVndAccess($empCode, EPP_HRL_PROC, EPP_HRL_PROC, 'holiday rules', $needEdit);
}

/** Years offered: this year and the next two, as the old page. */
function eppHrlYears(): array
{
    $y = (int)date('Y');
    return array_map(fn($v) => ['value' => (string)$v, 'label' => (string)$v], [$y, $y + 1, $y + 2]);
}

/** CLOB / text column value as a string. */
function eppHrlText($value): string
{
    if (is_object($value) && method_exists($value, 'load')) {
        $value = $value->load();
    }
    return (string)($value ?? '');
}

/** Stored HTML -> the editor's HTML (without the "<html>" wrapper). */
function eppHrlHtml(string $stored): string
{
    return trim(preg_replace('/<\/?html>/i', '', $stored));
}

/** The editor's HTML, made safe: no scripts / frames / styles, no on* handlers or javascript: links. */
function eppHrlClean(string $html): string
{
    $html = preg_replace('#<(script|style|iframe|object|embed)\b[^>]*>.*?</\1\s*>#is', '', $html);
    $html = preg_replace('#<(script|style|iframe|object|embed|link|meta)\b[^>]*/?>#i', '', $html);
    $html = preg_replace('#\son[a-z]+\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)#i', '', $html);
    $html = preg_replace('#(href|src)\s*=\s*("|\')\s*javascript:[^"\']*\2#i', '$1="#"', $html);
    return trim(preg_replace('/<\/?html>/i', '', $html));
}

/** All the rules (newest year first): [{id, HOL_YEAR, HOL_GRP, groupName, DESCR (HTML), text}]. */
function eppHrlList(): array
{
    return array_map(function ($r) {
        $html = eppHrlHtml(eppHrlText($r['DESCR']));
        $text = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(str_replace(['</p>', '<br>', '</li>'], ' ', $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        return [
            'id'        => trim((string)$r['ID']),
            'HOL_YEAR'  => trim((string)$r['HOL_YEAR']),
            'HOL_GRP'   => trim((string)$r['HOL_GRP']),
            'groupName' => trim((string)($r['GROUP_DESC'] ?? '')),
            'DESCR'     => $html,
            'text'      => $text,
        ];
    }, multiRec(
        "SELECT TO_CHAR(I.ID) AS ID, I.HOL_YEAR, I.HOL_GRP, G.GROUP_DESC, I.DESCR
           FROM " . EPP_HRL_TABLE . " I
           LEFT JOIN BCS_HOLIDAY_GROUP G ON TRIM(G.GROUP_CODE) = TRIM(I.HOL_GRP)
          ORDER BY I.HOL_YEAR DESC, I.HOL_GRP, I.ID"
    ) ?: []);
}

/** A rule's year (or null when it no longer exists). */
function eppHrlYearOf(string $id): ?string
{
    if (!ctype_digit($id)) {
        return null;
    }
    $row = multiRec("SELECT HOL_YEAR FROM " . EPP_HRL_TABLE . " WHERE ID = :p_id", [':p_id' => $id])[0] ?? null;
    return $row ? trim((string)$row['HOL_YEAR']) : null;
}

/** DESCR's length when it's a text column; 0 when it's a CLOB. */
function eppHrlDescrSize(): int
{
    $size = eppVndSizes([EPP_HRL_TABLE])[EPP_HRL_TABLE]['DESCR'] ?? 0;
    return is_int($size) ? $size : 0;
}

/** Runs an INSERT / UPDATE whose :p_descr is the instructions (a temporary CLOB when the column is one). */
function eppHrlExec(string $sql, array $binds, string $descr): void
{
    global $sql___func___con;

    if (eppHrlDescrSize() > 0) {
        $binds[':p_descr'] = $descr;
        eppTaskExec($sql, $binds);
        return;
    }
    $stmt = oci_parse($sql___func___con, $sql);
    if (!$stmt) {
        throw new RuntimeException(oci_error($sql___func___con)['message'] ?? 'Unable to prepare the query.');
    }
    foreach ($binds as $name => $value) {
        oci_bind_by_name($stmt, $name, $binds[$name]);
    }
    $lob = oci_new_descriptor($sql___func___con, OCI_D_LOB);
    $lob->writeTemporary($descr, OCI_TEMP_CLOB);
    oci_bind_by_name($stmt, ':p_descr', $lob, -1, OCI_B_CLOB);
    try {
        if (!oci_execute($stmt, OCI_NO_AUTO_COMMIT)) {
            throw new RuntimeException(oci_error($stmt)['message'] ?? 'Unable to save.');
        }
    } finally {
        $lob->close();
        $lob->free();
    }
}
