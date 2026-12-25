<?php
/*
 * Editable: saves changes to one row of the query's table.
 * Request:  POST { query, key: {KEYCOL: value}, changes: {COL: {old, new}} }
 *           old = the value as the page showed it (from getDataEditableRows).
 * Response: { row: {COL: text} } the row as saved; field errors as errors: {COL: message}.
 *
 * In one transaction: the row must still be in the query's result (checked read only first),
 * still hold the old values (else nothing is saved: "changed meanwhile"), each column is
 * checked against its type and size, the change is logged in BCS_INLINE_LOG per column with
 * the row's key (ROW_KEY when the column exists, else with the column name in FLD_NAME).
 */

require_once __DIR__ . "/dataEditableSave.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

$q = eppDeQueryFromRequest($data);
$keyIn = is_array($data['key'] ?? null) ? $data['key'] : [];
$changes = is_array($data['changes'] ?? null) ? $data['changes'] : [];
eppDeSaveRow($q, $keyIn, $changes);
